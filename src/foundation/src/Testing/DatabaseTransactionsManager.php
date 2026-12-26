<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\DatabaseTransactionRecord;
use Hypervel\Database\DatabaseTransactionsManager as BaseManager;
use Hypervel\Support\Collection;
use Throwable;

use function array_reverse;
use function in_array;

/**
 * Testing-aware transaction manager that properly handles RefreshDatabase's wrapper transaction.
 *
 * When RefreshDatabase wraps tests in a transaction, this manager ensures that afterCommit
 * callbacks execute at the appropriate time (when returning to the wrapper level) rather
 * than waiting for level 0 which never happens during wrapped tests.
 */
class DatabaseTransactionsManager extends BaseManager
{
    /**
     * The names of the connections transacting during tests.
     *
     * @var array<int, null|string>
     */
    protected array $connectionsTransacting;

    /**
     * The transaction records owned by the test wrappers.
     *
     * @var array<int, DatabaseTransactionRecord>
     */
    protected array $wrappingTransactions = [];

    /**
     * Create a new database transaction manager instance.
     *
     * @param array<int, null|string> $connectionsTransacting
     */
    public function __construct(array $connectionsTransacting)
    {
        $this->connectionsTransacting = $connectionsTransacting;
    }

    /**
     * Begin the test wrappers and remember their transaction records.
     */
    public function beginTransactions(DatabaseManager $database): void
    {
        $started = [];

        try {
            foreach ($this->connectionsTransacting as $name) {
                $connection = $database->connection($name);
                $connection->setTransactionManager($this);
                $dispatcher = $connection->getEventDispatcher();
                $connection->unsetEventDispatcher();

                try {
                    $connection->beginTransaction();
                    $started[] = $connection;
                    // @phpstan-ignore assign.propertyType (the connection has just begun a transaction)
                    $this->wrappingTransactions[] = $this->getCurrentTransactionForConnection($connection->getNameWithReadWriteType() ?? '');
                } finally {
                    if ($dispatcher !== null) {
                        $connection->setEventDispatcher($dispatcher);
                    }
                }
            }
        } catch (Throwable $failure) {
            foreach (array_reverse($started) as $connection) {
                try {
                    $this->rollbackStartedTransaction($connection);
                } catch (Throwable $cleanup) {
                    $failure = Coroutine::preferCancellation($failure, $cleanup);
                }
            }

            throw $failure;
        }
    }

    /**
     * Undo only the level we opened before another connection failed.
     */
    private function rollbackStartedTransaction(Connection $connection): void
    {
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            $connection->rollBack();
        } finally {
            if ($dispatcher !== null) {
                $connection->setEventDispatcher($dispatcher);
            }
        }
    }

    /**
     * Get the test wrapper enclosing the current transaction on a connection.
     */
    public function wrappingTransactionFor(string $connection): ?DatabaseTransactionRecord
    {
        return $this->getPendingTransactions()->first(
            fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection
                && in_array($transaction, $this->wrappingTransactions, true)
        );
    }

    /**
     * Get the transactions that are applicable to callbacks.
     *
     * Only actual wrapper records are excluded: pooled child sessions can have
     * level-one application transactions on the same connection name.
     *
     * @return Collection<int, DatabaseTransactionRecord>
     */
    public function callbackApplicableTransactions(): Collection
    {
        return $this->getPendingTransactions()->reject(
            fn (DatabaseTransactionRecord $transaction): bool => in_array($transaction, $this->wrappingTransactions, true)
        )->values();
    }

    /**
     * Determine if after commit callbacks should be executed for the given transaction level.
     *
     * Returns true at level 1 (the RefreshDatabase wrapper level) instead of level 0,
     * since the wrapper transaction is never committed during tests.
     */
    public function afterCommitCallbacksShouldBeExecuted(int $level): bool
    {
        return $level === 1;
    }
}
