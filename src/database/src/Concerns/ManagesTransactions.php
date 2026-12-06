<?php

declare(strict_types=1);

namespace Hypervel\Database\Concerns;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\DeadlockException;
use LogicException;
use RuntimeException;
use Throwable;

use function is_null;
use function max;
use function min;

/**
 * @mixin Connection
 */
trait ManagesTransactions
{
    /**
     * @template TReturn of mixed
     *
     * Execute a Closure within a transaction.
     *
     * @param (Closure(static): TReturn) $callback
     * @return TReturn
     *
     * @throws Throwable
     */
    public function transaction(Closure $callback, int $attempts = 1): mixed
    {
        // Only the outermost transaction can replay all enclosing work, even if failed cleanup resets its level.
        if ($this->transactionLevel() > 0) {
            $attempts = min(1, $attempts);
        }

        for ($currentAttempt = 1; $currentAttempt <= $attempts; ++$currentAttempt) {
            $this->beginTransaction();
            $transactionLevel = $this->transactions;

            // We'll simply execute the given callback within a try / catch block and if we
            // catch any exception we can rollback this transaction so that none of this
            // gets actually persisted to a database or stored in a permanent fashion.
            try {
                $callbackResult = $callback($this);

                // A caught nested cleanup failure can destroy the enclosing transaction and its writes.
                if ($this->transactions < $transactionLevel) {
                    throw new RuntimeException('The transaction ended before its callback completed.');
                }

                if ($this->transactions === 1) {
                    $this->fireConnectionEvent('committing');
                }
            }

            // If we catch an exception we'll rollback this transaction and try again if we
            // are not out of attempts. If we are out of attempts we will just throw the
            // exception back out, and let the developer handle an uncaught exception.
            catch (Throwable $e) {
                $this->handleTransactionException(
                    $e,
                    $currentAttempt,
                    $attempts
                );

                continue;
            }

            $levelBeingCommitted = $this->transactions;

            if ($this->transactions === 1) {
                try {
                    $this->performCommit();
                } catch (Throwable $e) {
                    $this->handleCommitTransactionException(
                        $e,
                        $currentAttempt,
                        $attempts
                    );

                    continue;
                }
            }

            $this->transactions = max(0, $this->transactions - 1);
            $completedTransaction = $this->stopTransactionTimer();
            $exception = null;

            try {
                $this->transactionsManager?->commit(
                    $this->getNameWithReadWriteType() ?? '',
                    $levelBeingCommitted,
                    $this->transactions
                );
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $exception = $throwable;
            }

            try {
                $this->fireCompletedTransactionEvent('committed', $completedTransaction);
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $exception ??= $throwable;
            }

            if ($exception !== null) {
                throw $exception;
            }

            return $callbackResult;
        }

        // This should never be reached - exception handlers throw on final attempt
        throw new LogicException('Transaction loop completed without returning or throwing.');
    }

    /**
     * Handle an exception encountered when running a transacted statement.
     *
     * @throws Throwable
     */
    protected function handleTransactionException(Throwable $e, int $currentAttempt, int $maxAttempts): void
    {
        // Cleanup may report a deadlock while carrying cancellation; do not retry or reclassify it.
        $canceled = Coroutine::causedByCancellation($e);

        // Roll back failed nested work before propagating it to the outer retry boundary.
        // If the server already discarded its savepoints, rollback disconnects the unusable session.
        if (! $canceled && $this->causedByConcurrencyError($e)
            && $this->transactions > 1) {
            $e = new DeadlockException(
                $e->getMessage(),
                $e->getCode(),
                $e
            );
        }

        // If there was an exception we will rollback this transaction and then we
        // can check if we have exceeded the maximum attempt count for this and
        // if we haven't we will return and try this query again in our loop.
        $cleanedUp = true;

        try {
            $this->rollBack();
        } catch (Throwable $cleanup) {
            if (! $canceled && Coroutine::causedByCancellation($cleanup)) {
                throw $cleanup;
            }

            $cleanedUp = false;
        }

        // Only retry after all failed work is closed; a callback may leave manual transaction levels open.
        // Nested deadlocks already passed the driver's policy, which may not recognize our wrapper.
        if (! $canceled && $cleanedUp
            && $this->transactions === 0
            && ($e instanceof DeadlockException || $this->causedByConcurrencyError($e))
            && $currentAttempt < $maxAttempts) {
            return;
        }

        throw $e;
    }

    /**
     * Start a new database transaction.
     *
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        foreach ($this->beforeStartingTransaction as $callback) {
            $callback($this);
        }

        $this->createTransaction();

        $previousLevel = $this->transactions;
        ++$this->transactions;

        try {
            $this->transactionsManager?->begin(
                $this->getNameWithReadWriteType() ?? '',
                $this->transactions
            );

            $this->fireConnectionEvent('beganTransaction');
        } catch (Throwable $exception) {
            try {
                $this->rollBack($previousLevel);
            } catch (Throwable $cleanup) {
                if (Coroutine::causedByCancellation($cleanup) && ! Coroutine::causedByCancellation($exception)) {
                    throw $cleanup;
                }

                // Preserve the transaction publication failure.
            }

            throw $exception;
        }
    }

    /**
     * Create a transaction within the database.
     *
     * @throws Throwable
     */
    protected function createTransaction(): void
    {
        if ($this->transactions === 0) {
            $this->reconnectIfMissingConnection();

            try {
                $this->executeBeginTransactionStatement();
            } catch (Throwable $e) {
                $this->handleBeginTransactionException($e);
            }
        } elseif ($this->transactions >= 1 && $this->queryGrammar->supportsSavepoints()) {
            $this->createSavepoint();
        }
    }

    /**
     * Handle an exception from a transaction beginning.
     *
     * @throws Throwable
     */
    protected function handleBeginTransactionException(Throwable $e): void
    {
        if ($this->canReconnect() && $this->causedByLostConnection($e)) {
            $this->reconnect();

            $this->executeBeginTransactionStatement();
        } else {
            throw $e;
        }
    }

    /**
     * Commit the active database transaction.
     *
     * @throws Throwable
     */
    public function commit(): void
    {
        if ($this->transactionLevel() === 1) {
            $this->fireConnectionEvent('committing');
            $this->performCommit();
        }

        [$levelBeingCommitted, $this->transactions] = [
            $this->transactions,
            max(0, $this->transactions - 1),
        ];

        $completedTransaction = $this->stopTransactionTimer();
        $exception = null;

        try {
            $this->transactionsManager?->commit(
                $this->getNameWithReadWriteType() ?? '',
                $levelBeingCommitted,
                $this->transactions
            );
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $exception = $throwable;
        }

        try {
            $this->fireCompletedTransactionEvent('committed', $completedTransaction);
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $exception ??= $throwable;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Handle an exception encountered when committing a transaction.
     *
     * @throws Throwable
     */
    protected function handleCommitTransactionException(Throwable $e, int $currentAttempt, int $maxAttempts): void
    {
        if ($this->causedByLostConnection($e)) {
            try {
                $this->forgetLostConnection();
            } catch (Throwable $cleanup) {
                if (Coroutine::causedByCancellation($cleanup)) {
                    throw $cleanup;
                }

                // Preserve the physical commit failure.
            }

            throw $e;
        }

        $cleanedUp = true;

        try {
            $this->rollBack(0);
        } catch (Throwable $cleanup) {
            if (Coroutine::causedByCancellation($cleanup) && ! Coroutine::causedByCancellation($e)) {
                throw $cleanup;
            }

            $cleanedUp = false;
        }

        if ($cleanedUp
            && ! Coroutine::causedByCancellation($e)
            && $this->causedByConcurrencyError($e)
            && $currentAttempt < $maxAttempts) {
            return;
        }

        throw $e;
    }

    /**
     * Rollback the active database transaction.
     *
     * @throws Throwable
     */
    public function rollBack(?int $toLevel = null): void
    {
        // We allow developers to rollback to a certain transaction level. We will verify
        // that this given transaction level is valid before attempting to rollback to
        // that level. If it's not we will just return out and not attempt anything.
        $toLevel = is_null($toLevel)
            ? $this->transactions - 1
            : $toLevel;

        if ($toLevel < 0 || $toLevel >= $this->transactions) {
            return;
        }

        // Next, we will actually perform this rollback within this database and fire the
        // rollback event. We will also set the current transaction level to the given
        // level that was passed into this method so it will be right from here out.
        try {
            $this->performRollBack($toLevel);
        } catch (Throwable $exception) {
            if ($toLevel > 0 && ! $this->causedByLostConnection($exception)) {
                // A missing or failed savepoint cannot safely preserve the enclosing transaction.
                try {
                    $this->disconnect();
                } catch (Throwable $cleanup) {
                    if (Coroutine::causedByCancellation($cleanup) && ! Coroutine::causedByCancellation($exception)) {
                        throw $cleanup;
                    }

                    // Preserve the rollback failure after detaching the unusable connection.
                }
            }

            $this->handleRollBackException($exception);
        }

        $this->transactions = $toLevel;
        $completedTransaction = $this->stopTransactionTimer();
        $exception = null;

        try {
            $this->transactionsManager?->rollback(
                $this->getNameWithReadWriteType() ?? '',
                $this->transactions
            );
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $exception = $throwable;
        }

        try {
            $this->fireCompletedTransactionEvent('rollingBack', $completedTransaction);
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $exception ??= $throwable;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Handle an exception from a rollback.
     *
     * @throws Throwable
     */
    protected function handleRollBackException(Throwable $e): void
    {
        if ($this->causedByLostConnection($e)) {
            try {
                $this->forgetLostConnection();
            } catch (Throwable $cleanup) {
                if (Coroutine::causedByCancellation($cleanup)) {
                    throw $cleanup;
                }

                // Preserve the physical rollback failure.
            }
        }

        throw $e;
    }

    /**
     * Forget a connection after a lost transaction operation.
     */
    protected function forgetLostConnection(): void
    {
        try {
            $this->forgetDriverResources();
        } finally {
            try {
                $this->notifyResourceReleaser();
            } finally {
                // Rollback callbacks may reconnect; only forget the failed session.
                $this->resetTransactionState();
            }
        }
    }

    /**
     * Get the number of active transactions.
     */
    public function transactionLevel(): int
    {
        return $this->transactions;
    }

    /**
     * Determine whether this connection has a transaction that delays after-commit callbacks.
     *
     * Without a transaction manager, any open transaction counts.
     */
    public function hasApplicableTransaction(): bool
    {
        if ($this->transactionLevel() === 0) {
            return false;
        }

        return $this->transactionsManager?->hasApplicableTransaction($this->getNameWithReadWriteType() ?? '') ?? true;
    }

    /**
     * Execute the callback after a transaction commits.
     *
     * The callback belongs to this connection's open transaction stack.
     *
     * @throws RuntimeException
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->transactionsManager) {
            $this->transactionsManager->addCallback($callback, $this->getNameWithReadWriteType() ?? '');

            return;
        }

        throw new RuntimeException('Transactions Manager has not been set.');
    }

    /**
     * Execute the callback after commit, or immediately when no transaction exists.
     */
    public function afterCommitOrNow(callable $callback): void
    {
        if ($this->transactionsManager === null && $this->transactionLevel() === 0) {
            $callback();

            return;
        }

        $this->afterCommit($callback);
    }

    /**
     * Execute the callback after a transaction rolls back.
     *
     * The callback belongs to this connection's open transaction stack.
     *
     * @throws RuntimeException
     */
    public function afterRollBack(callable $callback): void
    {
        if ($this->transactionsManager) {
            $this->transactionsManager->addCallbackForRollback($callback, $this->getNameWithReadWriteType() ?? '');

            return;
        }

        throw new RuntimeException('Transactions Manager has not been set.');
    }
}
