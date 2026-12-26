<?php

declare(strict_types=1);

namespace Hypervel\Database\Pool;

use Closure;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\LeasableConnection;
use Hypervel\Database\PdoConnection;
use LogicException;
use PDO;
use Throwable;
use WeakReference;

/**
 * Keep a caller's logical connection stable while its physical sessions are pooled.
 *
 * PDO connections receive the borrowed handles directly. Drivers implementing
 * LeasableConnection build their own logical connection and ask the lease for
 * the physical connection whenever an operation needs it.
 */
class ConnectionLease implements NonCopyableContext
{
    protected const string UNAVAILABLE_MESSAGE = 'This database connection is no longer available because the coroutine or task that resolved it has finished or failed to set it up. Resolve the connection where you use it.';

    public readonly Connection $connection;

    protected ?PooledConnection $pooledConnection;

    protected bool $ended = false;

    protected bool $hasReadPdo = false;

    /** @var null|Closure(): PDO */
    protected ?Closure $pdoResolver = null;

    /** @var null|Closure(): PDO */
    protected ?Closure $readPdoResolver = null;

    /**
     * Create a logical connection from its initially borrowed physical session.
     */
    public function __construct(
        protected readonly DatabasePool $pool,
        PooledConnection $pooledConnection,
        ConnectionFactory $factory,
        Connection $physicalConnection,
    ) {
        $this->pooledConnection = $pooledConnection;

        if ($physicalConnection instanceof LeasableConnection) {
            // The driver keeps this closure for the life of its connection, so it must not
            // hold the lease: the two would then only be freed by the cycle collector.
            $lease = WeakReference::create($this);
            $this->connection = $physicalConnection->newLeasedConnection(
                static fn (): Connection&LeasableConnection => ($lease->get() ?? throw new LogicException(self::UNAVAILABLE_MESSAGE))->resolvePhysicalConnection()
            );
        } else {
            /** @var PdoConnection $physicalConnection */
            $pdo = $physicalConnection->getRawPdo();
            $readPdo = $physicalConnection->getRawReadPdo();
            $this->hasReadPdo = $readPdo !== null;

            // A connected slot's handles go straight to the factory, so the resolvers are
            // only built when the connection has to borrow a session again.
            $connection = $factory->makeWithPdo(
                $physicalConnection->getConfig(),
                $pdo instanceof PDO ? $pdo : $this->pdoResolver(),
                $readPdo instanceof PDO ? $readPdo : $this->readPdoResolver(),
            );
            $connection->attachPdoResources($physicalConnection);
            $this->connection = $connection;
        }

        $this->connection->setReconnector($this->reconnect(...));
        $pooledConnection->attachLease($this);
    }

    /**
     * Get the resolver that borrows a session for the write handle.
     *
     * @return Closure(): PDO
     */
    protected function pdoResolver(): Closure
    {
        return $this->pdoResolver ??= fn (): PDO => $this->resolvePdo();
    }

    /**
     * Get the resolver that borrows a session for the read handle, when the connection has one.
     *
     * @return null|Closure(): PDO
     */
    protected function readPdoResolver(): ?Closure
    {
        return $this->hasReadPdo
            ? $this->readPdoResolver ??= fn (): PDO => $this->resolvePdo(read: true)
            : null;
    }

    /**
     * Get the held pooled connection, borrowing one when the session was returned early.
     */
    protected function heldPooledConnection(): PooledConnection
    {
        $pooledConnection = $this->pooledConnection;

        if ($pooledConnection === null) {
            if ($this->ended) {
                throw new LogicException(self::UNAVAILABLE_MESSAGE);
            }

            /** @var PooledConnection $pooledConnection */
            $pooledConnection = $this->pool->borrow();
            $this->pooledConnection = $pooledConnection;
            $pooledConnection->attachLease($this);
        }

        return $pooledConnection;
    }

    /**
     * Resolve a physical handle and publish its generation to the logical owner.
     */
    protected function resolvePdo(bool $read = false): PDO
    {
        $pooledConnection = $this->heldPooledConnection();

        try {
            /** @var PdoConnection $physicalConnection */
            $physicalConnection = $pooledConnection->getDriverConnection();
            $pdo = $physicalConnection->resolveRawPdo($read);

            // A PDO-first extension may resolve its constructor argument eagerly.
            if (isset($this->connection)) { // @phpstan-ignore property.uninitializedReadonly (@TODO: Remove once the minimum PHPStan version includes the fix for https://github.com/phpstan/phpstan/issues/15961.)
                /** @var PdoConnection $connection */
                $connection = $this->connection; // @phpstan-ignore property.uninitializedReadonly (@TODO: Remove once the minimum PHPStan version includes the fix for https://github.com/phpstan/phpstan/issues/15961.)
                $connection->attachPdoResources($physicalConnection);
                $pooledConnection->dispatchConnectionEstablishedEvent();

                // A listener may have reconnected and replaced the published handle.
                $pdo = $connection->resolveRawPdo($read);
            }

            return $pdo;
        } catch (Throwable $exception) {
            if (isset($this->connection)) { // @phpstan-ignore property.uninitializedReadonly (@TODO: Remove once the minimum PHPStan version includes the fix for https://github.com/phpstan/phpstan/issues/15961.)
                $this->discardAfterFailure($exception);
            }

            throw $exception;
        }
    }

    /**
     * Resolve a driver's physical connection and publish its generation to the logical owner.
     */
    protected function resolvePhysicalConnection(): Connection&LeasableConnection
    {
        $pooledConnection = $this->heldPooledConnection();

        try {
            $pooledConnection->getDriverConnection();
            $pooledConnection->dispatchConnectionEstablishedEvent();

            // A listener may have reconnected and replaced the held connection.
            /** @var Connection&LeasableConnection $physicalConnection */
            $physicalConnection = $pooledConnection->getDriverConnection();

            return $physicalConnection;
        } catch (Throwable $exception) {
            $this->discardAfterFailure($exception);

            throw $exception;
        }
    }

    /**
     * Replace the held physical session and reconnect the logical owner.
     */
    public function reconnect(): Connection
    {
        $this->connection->disconnect();
        $this->pooledConnection?->reconnect();

        if ($this->connection instanceof LeasableConnection) {
            // Announce the replacement while failed listener queries are still guarded against another reconnect.
            $this->resolvePhysicalConnection();
        } else {
            /** @var PdoConnection $connection */
            $connection = $this->connection;
            $connection->setPdo($this->pdoResolver())->setReadPdo($this->readPdoResolver());
            $connection->getPdo();
        }

        return $this->connection;
    }

    /**
     * Release the held session when no operation requires it.
     */
    public function releaseIfIdle(): void
    {
        if ($this->pooledConnection === null
            || $this->connection->hasPinnedSession()
            || ($this->connection->hasWritesForSessionRetention() && $this->pool->retainsSessionsAfterWrites())
        ) {
            return;
        }

        $this->pooledConnection->release();
    }

    /**
     * End logical ownership and release the currently held physical session.
     */
    public function release(): void
    {
        $this->ended = true;

        if ($this->pooledConnection === null) {
            $this->endConnection();
        } else {
            $this->pooledConnection->release();
        }
    }

    /**
     * End logical ownership and discard the currently held physical session.
     */
    public function discard(): void
    {
        $this->ended = true;

        if ($this->pooledConnection === null) {
            $this->endConnection();
        } else {
            $this->pooledConnection->discard();
        }
    }

    /**
     * Determine whether logical ownership has ended.
     */
    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * Remove references to a session before its slot becomes available again.
     */
    public function detach(): void
    {
        $this->pooledConnection = null;
        $this->connection->detachLeasedResources();

        if ($this->ended) {
            $this->endConnection();
        } elseif (! $this->connection instanceof LeasableConnection) {
            /** @var PdoConnection $connection */
            $connection = $this->connection;
            $connection->detachPdoResources($this->pdoResolver(), $this->readPdoResolver());
        }
    }

    /**
     * Leave nothing on the ended connection that reaches this lease.
     *
     * The two are then freed as soon as their coroutine drops them. A reference cycle
     * would wait for PHP's cycle collector, whose every run walks the whole container.
     */
    protected function endConnection(): void
    {
        // It captures nothing, so one closure serves every ended connection.
        static $unavailable = static fn (): never => throw new LogicException(self::UNAVAILABLE_MESSAGE);

        $this->pdoResolver = null;
        $this->readPdoResolver = null;
        $this->connection->endLease($unavailable);
    }

    /**
     * Discard a failed acquisition without replacing its exception.
     */
    protected function discardAfterFailure(Throwable $exception): void
    {
        try {
            $this->pooledConnection?->discard();
        } catch (Throwable $cleanupException) {
            if (Coroutine::causedByCancellation($cleanupException) && ! Coroutine::causedByCancellation($exception)) {
                throw $cleanupException;
            }

            // Preserve the acquisition or connection-listener failure.
        }
    }
}
