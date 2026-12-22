<?php

declare(strict_types=1);

namespace Hypervel\Database;

use ArrayObject;
use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\Pool\PooledConnection;
use Hypervel\Database\Pool\PoolManager;
use Swoole\Coroutine as SwooleCoroutine;
use Throwable;
use UnitEnum;

use function Hypervel\Support\enum_value;

/**
 * Resolves database connections from a connection pool.
 *
 * Retain logical connections while allowing idle physical sessions to be returned early.
 */
class ConnectionResolver implements ConnectionResolverInterface
{
    /**
     * Context key for per-coroutine default connection override.
     *
     * Shared with DatabaseManager::usingConnection() to ensure all access
     * paths respect the override.
     */
    public const string DEFAULT_CONNECTION_CONTEXT_KEY = '__database.default_connection';

    /**
     * The config-derived default connection name, captured at construction.
     *
     * Serves as the fallback for getDefaultConnection() when no coroutine
     * Context override is active. Readonly because runtime overrides go
     * through CoroutineContext, not through this property.
     */
    protected readonly ?string $default;

    protected PoolManager $poolManager;

    /**
     * Pooled wrappers retained by non-coroutine task execution.
     *
     * @var array<array-key, ConnectionLease|PooledConnection>
     */
    protected array $nonCoroutineConnections = [];

    /**
     * Create a new connection resolver instance.
     */
    public function __construct(
        protected Container $container
    ) {
        $this->poolManager = $container->make(PoolManager::class);
        $this->default = $container->make('config')->string('database.default');
    }

    /**
     * Get a database connection instance.
     *
     * Store a stable logical connection in the current coroutine's context.
     * The current physical lease is settled when the coroutine ends.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        $connectionOwnerName = $this->connectionName($name);
        $contextKey = $this->getContextKey($connectionOwnerName);

        // Read the coroutine context container once so initial lookup, storage, and deferred cleanup avoid repeated lookups.
        $context = CoroutineContext::getContainer();
        $connection = $context !== null ? ($context[$contextKey] ?? null) : null;

        if ($connection instanceof Connection) {
            return $connection;
        }

        $connectionName = ConnectionName::parse($connectionOwnerName);
        $pool = $this->poolManager->pool($connectionName->requested);

        // Role aliases of one shared in-memory PDO must share its sole wrapper owner.
        $sharedInMemorySqlite = $pool->getSharedInMemorySqlitePdo() !== null;

        if ($sharedInMemorySqlite) {
            $connectionOwnerName = $pool->getName();
            $contextKey = $this->getContextKey($connectionOwnerName);

            $connection = $context instanceof ArrayObject
                ? ($context[$contextKey] ?? null)
                : CoroutineContext::get($contextKey);

            if ($connection instanceof Connection) {
                if ($connectionName->isWrite()) {
                    $connection->useWriteConnectionWhenReading();
                }

                return $connection;
            }
        }

        if (isset($this->nonCoroutineConnections[$connectionOwnerName]) && ! $context instanceof ArrayObject) {
            // A purge can remove the context entry before the task ends.
            $previous = $this->nonCoroutineConnections[$connectionOwnerName];
            unset($this->nonCoroutineConnections[$connectionOwnerName]);
            $this->forgetLease($connectionOwnerName, $previous);
            $previous->discard();
        }

        /** @var PooledConnection $pooledConnection */
        $pooledConnection = $pool->borrow();
        $leaseState = null;

        try {
            $owner = $pooledConnection->usesSessionLeases() ? $pooledConnection->newLease() : $pooledConnection;
            $connection = $owner instanceof ConnectionLease
                ? $owner->connection
                : $pooledConnection->getConnection();

            // Keep the borrowed alias so migrations and error rendering reuse this connection.
            if ($connectionName->role !== null && ! $sharedInMemorySqlite) {
                $connection->setReadWriteType($connectionName->role);
            }

            if ($connectionName->isWrite() && ! $sharedInMemorySqlite) {
                $connection->useWriteConnectionExclusively();
            } elseif ($connectionName->isWrite()) {
                $connection->useWriteConnectionWhenReading();
            }

            if ($context instanceof ArrayObject) {
                $context[$contextKey] = $connection;

                if ($owner instanceof ConnectionLease) {
                    $leaseState = $context[ConnectionLeaseState::CONTEXT_KEY] ?? null;

                    if (! $leaseState instanceof ConnectionLeaseState) {
                        $leaseState = new ConnectionLeaseState;
                        $context[ConnectionLeaseState::CONTEXT_KEY] = $leaseState;
                    }

                    $leaseState->leases[$connectionOwnerName] = $owner;
                }
            } else {
                CoroutineContext::set($contextKey, $connection);

                if ($owner instanceof ConnectionLease) {
                    $leaseState = CoroutineContext::get(ConnectionLeaseState::CONTEXT_KEY);

                    if (! $leaseState instanceof ConnectionLeaseState) {
                        $leaseState = new ConnectionLeaseState;
                        CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);
                    }

                    $leaseState->leases[$connectionOwnerName] = $owner;
                }
            }

            // Listeners can resolve this connection. Notify before registering a
            // deferred release, since a listener failure discards the wrapper.
            $pooledConnection->dispatchConnectionEstablishedEvent();

            // Recorded after the listeners, which may have customized a shared connection's grammar.
            $pooledConnection->recordDateFormat();

            if ($context instanceof ArrayObject) {
                Coroutine::defer(static function () use ($owner, $context, $contextKey, $leaseState, $connectionOwnerName): void {
                    try {
                        $owner->release();
                    } finally {
                        unset($context[$contextKey]);

                        if ($leaseState !== null) {
                            unset($leaseState->leases[$connectionOwnerName]);
                        }
                    }
                });
            } else {
                $this->nonCoroutineConnections[$connectionOwnerName] = $owner;
            }
        } catch (Throwable $exception) {
            if ($connection instanceof Connection && CoroutineContext::get($contextKey) === $connection) {
                CoroutineContext::forget($contextKey);
            }

            $failedOwner = $owner ?? $pooledConnection;
            $this->forgetLease($connectionOwnerName, $failedOwner);
            $this->discardFailedConnection($failedOwner, $exception);

            throw $exception;
        }

        return $connection;
    }

    /**
     * Get the current execution's connection without borrowing a pool slot.
     */
    public function getHeldConnection(UnitEnum|string|null $name = null): ?Connection
    {
        return $this->getContextConnection($this->connectionName($name));
    }

    /**
     * Find the context-owned connection, including shared in-memory aliases.
     */
    private function getContextConnection(string $name): ?Connection
    {
        $held = CoroutineContext::get($this->getContextKey($name));

        if ($held instanceof Connection) {
            return $held;
        }

        $connectionName = ConnectionName::parse($name);
        $pool = $this->poolManager->existing($connectionName->requested);

        // In-memory SQLite role aliases share the pool's sole logical owner.
        if ($pool?->getSharedInMemorySqlitePdo() !== null) {
            $held = CoroutineContext::get($this->getContextKey($pool->getName()));

            if ($held instanceof Connection) {
                return $held;
            }
        }

        return null;
    }

    /**
     * Check the current connection's transaction state without borrowing a pool slot.
     */
    public function hasApplicableTransaction(UnitEnum|string|null $name = null): bool
    {
        $held = $this->getContextConnection($this->connectionName($name));

        return $held !== null && $held->hasApplicableTransaction();
    }

    /**
     * Get the query grammar date format of a connection without holding one.
     *
     * A connection the current coroutine holds answers for itself. Otherwise
     * the pool's recorded driver format is used. A cold lookup resolves the
     * connection as usual, then returns only its idle physical session;
     * connections without session leases retain their normal ownership.
     */
    public function connectionDateFormat(UnitEnum|string|null $name = null): string
    {
        $name = $this->connectionName($name);
        $held = CoroutineContext::get($this->getContextKey($name));

        if ($held instanceof Connection) {
            return $held->getQueryGrammar()->getDateFormat();
        }

        $pool = $this->poolManager->existing($name);

        if ($pool !== null) {
            // Role aliases of a shared in-memory PDO are held under the pool's own name.
            $held = $pool->getSharedInMemorySqlitePdo() === null ? null : CoroutineContext::get($this->getContextKey($pool->getName()));

            if ($held instanceof Connection) {
                return $held->getQueryGrammar()->getDateFormat();
            }

            if (($format = $pool->recordedDateFormat()) !== null) {
                return $format;
            }
        }

        $connection = $this->connection($name);

        try {
            return $connection->getQueryGrammar()->getDateFormat();
        } finally {
            $pool = $this->poolManager->existing($name);
            $owner = $pool?->getSharedInMemorySqlitePdo() !== null ? $pool->getName() : $name;
            $leaseState = CoroutineContext::get(ConnectionLeaseState::CONTEXT_KEY);
            $lease = $leaseState instanceof ConnectionLeaseState ? ($leaseState->leases[$owner] ?? null) : null;

            $lease?->releaseIfIdle();
        }
    }

    /**
     * Return idle physical sessions owned by the current execution.
     */
    public static function releaseIdleConnections(): void
    {
        $context = SwooleCoroutine::getContext();
        $leaseState = $context !== null
            ? ($context[ConnectionLeaseState::CONTEXT_KEY] ?? null)
            : CoroutineContext::getFromNonCoroutine(ConnectionLeaseState::CONTEXT_KEY);

        if (! $leaseState instanceof ConnectionLeaseState || $leaseState->leases === []) {
            return;
        }

        $failure = null;

        foreach ($leaseState->leases as $lease) {
            try {
                $lease->releaseIfIdle();
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Release connections retained by non-coroutine task execution.
     *
     * @internal
     */
    public function releaseConnections(): void
    {
        if (Coroutine::inCoroutine()) {
            return;
        }

        $this->terminateConnections(
            static function (ConnectionLease|PooledConnection $connection): void {
                $connection->release();
            },
        );
    }

    /**
     * Discard connections retained by non-coroutine task execution.
     *
     * @internal
     */
    public function discardConnections(): void
    {
        $this->terminateConnections(
            static function (ConnectionLease|PooledConnection $connection): void {
                $connection->discard();
            },
        );
    }

    /**
     * Get the default connection name.
     *
     * Checks Context first for per-coroutine override (from setDefaultConnection()
     * or DatabaseManager::usingConnection()), then falls back to the
     * config-derived default captured at construction.
     */
    public function getDefaultConnection(): ?string
    {
        return CoroutineContext::get(self::DEFAULT_CONNECTION_CONTEXT_KEY) ?? $this->default;
    }

    /**
     * Set the default connection name for the current execution context.
     *
     * Writes to coroutine Context so concurrent requests in the same Swoole
     * worker are not affected. A null value clears the override and
     * getDefaultConnection() falls back to the config-derived default.
     */
    public function setDefaultConnection(UnitEnum|string|null $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        if ($name === null) {
            CoroutineContext::forget(self::DEFAULT_CONNECTION_CONTEXT_KEY);
        } else {
            CoroutineContext::set(self::DEFAULT_CONNECTION_CONTEXT_KEY, $name);
        }
    }

    /**
     * Get the connection name a request resolves to: the given name, or the current default.
     */
    protected function connectionName(UnitEnum|string|null $name): string
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        return $name === null || $name === '' ? $this->getDefaultConnection() : $name;
    }

    /**
     * Get the context key for storing a connection.
     */
    protected function getContextKey(string $name): string
    {
        return '__database.connection.' . $name;
    }

    /**
     * Discard a failed connection owner while preserving cancellation precedence.
     */
    protected function discardFailedConnection(ConnectionLease|PooledConnection $owner, Throwable $exception): void
    {
        try {
            $owner->discard();
        } catch (Throwable $cleanupException) {
            if (Coroutine::causedByCancellation($cleanupException) && ! Coroutine::causedByCancellation($exception)) {
                throw $cleanupException;
            }

            // Preserve the connection setup failure.
        }
    }

    /**
     * Remove a lease from the current execution's lease state when it still matches the given owner.
     */
    private function forgetLease(string $name, ConnectionLease|PooledConnection $owner): void
    {
        if (! $owner instanceof ConnectionLease) {
            return;
        }

        $leaseState = CoroutineContext::get(ConnectionLeaseState::CONTEXT_KEY);

        if ($leaseState instanceof ConnectionLeaseState && ($leaseState->leases[$name] ?? null) === $owner) {
            unset($leaseState->leases[$name]);

            if ($leaseState->leases === []) {
                CoroutineContext::forget(ConnectionLeaseState::CONTEXT_KEY);
            }
        }
    }

    /**
     * Detach and terminate retained non-coroutine connections.
     */
    protected function terminateConnections(Closure $terminate): void
    {
        $connections = $this->nonCoroutineConnections;
        $this->nonCoroutineConnections = [];

        $exception = null;

        try {
            foreach ($connections as $name => $connection) {
                $name = (string) $name;

                try {
                    $terminate($connection);
                } catch (Throwable $throwable) {
                    $exception = Coroutine::preferCancellation($exception, $throwable);
                } finally {
                    if (! isset($this->nonCoroutineConnections[$name])) {
                        CoroutineContext::forget($this->getContextKey($name));
                    }

                    $this->forgetLease($name, $connection);
                }
            }
        } finally {
            CoroutineContext::forget(self::DEFAULT_CONNECTION_CONTEXT_KEY);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }
}
