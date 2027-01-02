<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\ConnectionPool\Connection as PoolConnection;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\CachedConnectionResolver;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Pool\DatabasePool;
use Hypervel\Database\Pool\PooledConnection;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;
use UnitEnum;

use function array_key_exists;
use function is_bool;
use function spl_object_id;

/**
 * Database connection resolver for the testing environment.
 *
 * Testbench needs stable bare connections across its setup, transaction, and
 * assertion helpers. The resolver therefore retains each borrowed wrapper
 * alongside its bare connection and explicitly discards both at teardown.
 * Concurrent database tests enable pool.testing_enabled to use coroutine-owned connections.
 */
class DatabaseConnectionResolver extends ConnectionResolver implements CachedConnectionResolver
{
    /**
     * Connections for testing environment.
     *
     * @var array<string, Connection>
     */
    protected static array $connections = [];

    /**
     * Borrowed pooled wrappers that own the cached bare connections.
     *
     * @var array<string, PoolConnection>
     */
    protected static array $pooledConnections = [];

    /**
     * The object ID of the container when connections were cached.
     * Used to detect when a new test's container differs from previous.
     */
    protected static ?int $containerId = null;

    /**
     * Whether the dispatcher rebinding hook has been registered.
     */
    protected static bool $rebindingRegistered = false;

    /**
     * Reset all cached connections to clean state for another setup phase.
     *
     * Called after Application is created to prevent test pollution (query logs,
     * event listeners, transaction state, etc.) from leaking between tests.
     *
     * When the container changes (new test with fresh Application), cached
     * connections are flushed since they hold references to the old container's
     * services. A rebinding hook is registered so Event::fake() automatically
     * updates cached connections with the new dispatcher.
     *
     * The cached connections are process-global, so runtime use can reset or
     * discard a connection borrowed by another coroutine.
     */
    #[TestsOnly]
    public static function resetCachedConnections(): void
    {
        $container = Container::getInstance();
        $currentContainerId = spl_object_id($container);

        if (static::$containerId !== $currentContainerId) {
            static::discardCachedConnections();
            static::$containerId = $currentContainerId;
            static::$rebindingRegistered = false;
        }

        $exception = null;

        foreach (static::$connections as $cacheKey => $connection) {
            $connection->resetForPool();

            if (! $connection->isReusable()) {
                try {
                    static::discardCachedConnection($cacheKey);
                } catch (Throwable $throwable) {
                    $exception = Coroutine::preferCancellation($exception, $throwable);
                }
            }
        }

        static::registerDispatcherRebinding($container);

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Discard all cached connections and clear resolver lifecycle state.
     *
     * The cached connections are process-global, so runtime use can discard a
     * connection borrowed by another coroutine.
     */
    #[TestsOnly]
    public static function flushCachedConnections(): void
    {
        static::discardCachedConnections();
        static::$containerId = null;
        static::$rebindingRegistered = false;
    }

    /**
     * Register a rebinding hook for the event dispatcher.
     *
     * When Event::fake() swaps the dispatcher, this callback updates all
     * cached connections to use the new (fake) dispatcher.
     */
    protected static function registerDispatcherRebinding(ContainerContract $container): void
    {
        if (static::$rebindingRegistered) {
            return;
        }

        // Must use the canonical binding key. rebinding() resolves aliases when
        // storing callbacks, but instance() doesn't when firing them. Using the
        // canonical key avoids the mismatch.
        $container->rebinding(Dispatcher::class, function ($app, $dispatcher) {
            foreach (static::$connections as $connection) {
                if ($dispatcher instanceof Dispatcher) {
                    $connection->setEventDispatcher($dispatcher);
                }
            }
        });

        static::$rebindingRegistered = true;
    }

    /**
     * Get an already resolved connection from the cache.
     */
    public function getResolvedConnection(string $name): ?Connection
    {
        if ($connection = static::$connections[$name] ?? null) {
            return $connection;
        }

        return static::$connections[$this->connectionCacheKey($name)] ?? null;
    }

    /**
     * Get the connection owned by the active testing mode without borrowing one.
     */
    public function getHeldConnection(UnitEnum|string|null $name = null): ?Connection
    {
        $name = $this->connectionName($name);

        return $this->poolEnabled(ConnectionName::parse($name))
            ? parent::getHeldConnection($name)
            : $this->getResolvedConnection($name);
    }

    /**
     * Get the connections shared across the test's setup, requests and assertions.
     *
     * @return array<string, Connection>
     */
    public function getRetainedConnections(): array
    {
        return static::$connections;
    }

    /**
     * Check the retained testing connection before coroutine-owned connections.
     */
    public function hasApplicableTransaction(UnitEnum|string|null $name = null): bool
    {
        $name = $this->connectionName($name);

        if ($this->poolEnabled(ConnectionName::parse($name))) {
            return parent::hasApplicableTransaction($name);
        }

        $connection = $this->getResolvedConnection($name);

        return $connection !== null
            ? $connection->hasApplicableTransaction()
            : parent::hasApplicableTransaction($name);
    }

    /**
     * Resolve the cache key that owns the pooled wrapper.
     */
    protected function connectionCacheKey(string $name, ?DatabasePool $pool = null): string
    {
        if ($pool === null) {
            if (! $this->poolManager->has($name)) {
                return $name;
            }

            $pool = $this->poolManager->pool($name);
        }

        return $pool->getSharedInMemorySqlitePdo() !== null
            ? $pool->getName()
            : $name;
    }

    /**
     * Flush a cached connection.
     *
     * Discard the owning pooled wrapper before clearing the bare connection.
     */
    public function flush(string $name): void
    {
        $cacheKey = $this->connectionCacheKey($name);

        static::discardCachedConnection($cacheKey);
    }

    /**
     * Discard one cached connection and its owning pooled wrapper.
     */
    protected static function discardCachedConnection(string $cacheKey): void
    {
        try {
            if (isset(static::$pooledConnections[$cacheKey])) {
                static::$pooledConnections[$cacheKey]->discard();
            }
        } finally {
            unset(static::$pooledConnections[$cacheKey], static::$connections[$cacheKey]);
        }
    }

    /**
     * Get a database connection instance.
     *
     * Borrows connections through the pool manager and retains their owning
     * wrappers until terminal test teardown.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        $connectionName = ConnectionName::parse($this->connectionName($name));

        // If the pool is enabled, we should use the default connection resolver.
        if ($this->poolEnabled($connectionName)) {
            return parent::connection($connectionName->requested);
        }

        if ($connection = static::$connections[$connectionName->requested] ?? null) {
            if ($connectionName->role !== null) {
                $connection->setReadWriteType($connectionName->role);
            }

            if ($connectionName->isWrite()) {
                // resetCachedConnections() runs resetForPool() between tests and clears this flag.
                $connection->useWriteConnectionExclusively();
            }

            return $connection;
        }

        $pool = $this->poolManager->pool($connectionName->requested);
        $cacheKey = $this->connectionCacheKey($connectionName->requested, $pool);

        if ($cacheKey !== $connectionName->requested
            && $connection = static::$connections[$cacheKey] ?? null
        ) {
            if ($connectionName->isWrite()) {
                $connection->useWriteConnectionWhenReading();
            }

            return $connection;
        }

        /** @var PooledConnection $pooled */
        $pooled = $pool->borrow();

        try {
            $connection = $pooled->getConnection();

            if ($connectionName->isWrite() && $cacheKey === $connectionName->requested) {
                $connection->useWriteConnectionExclusively();
            } elseif ($connectionName->isWrite()) {
                $connection->useWriteConnectionWhenReading();
            }

            if ($connectionName->role !== null && $cacheKey === $connectionName->requested) {
                $connection->setReadWriteType($connectionName->role);
            }

            static::$pooledConnections[$cacheKey] = $pooled;
            static::$connections[$cacheKey] = $connection;

            $pooled->dispatchConnectionEstablishedEvent();
        } catch (Throwable $exception) {
            unset(static::$pooledConnections[$cacheKey], static::$connections[$cacheKey]);

            $this->discardFailedConnection($pooled, $exception);

            throw $exception;
        }

        return $connection;
    }

    /**
     * Restore a pooled in-memory database, returning false when pooling is disabled.
     *
     * Replaces the database shared by this application's pool borrowers.
     */
    #[TestsOnly]
    public function restoreInMemoryPdoIfPooled(UnitEnum|string|null $name, PDO $pdo): bool
    {
        $connectionName = ConnectionName::parse($this->connectionName($name));

        if (! $this->poolEnabled($connectionName)) {
            return false;
        }

        $pool = $this->poolManager->pool($connectionName->requested);

        if ($pool->getSharedInMemorySqlitePdo() === $pdo) {
            return true;
        }

        static::releaseIdleConnections();
        $pool->restoreSharedInMemorySqlitePdo($pdo);

        return true;
    }

    /**
     * Ensure a transaction started during setup can reach the non-coroutine test.
     *
     * @internal
     * @param array<int, null|string|UnitEnum> $connections
     */
    public function ensureSharedConnections(array $connections): void
    {
        foreach ($connections as $connection) {
            $name = ConnectionName::parse($this->connectionName($connection));

            if ($this->poolEnabled($name)) {
                throw new LogicException(
                    "A test transaction on [{$name->requested}] cannot outlive its setup coroutine. "
                    . "Enable test coroutines, disable pool.testing_enabled on [{$name->base}], or use DatabaseTruncation or DatabaseMigrations."
                );
            }
        }
    }

    /**
     * Determine whether this test uses coroutine-owned pooled connections.
     */
    protected function poolEnabled(ConnectionName $name): bool
    {
        /** @var ConfigRepository $config */
        $config = $this->container->make('config');

        $pool = $config->array('database.connections', [])[$name->base]['pool'] ?? [];
        if (! array_key_exists('testing_enabled', $pool)) {
            return false;
        }

        if (! is_bool($pool['testing_enabled'])) {
            throw new InvalidArgumentException("database.connections.{$name->base}.pool.testing_enabled must be a boolean.");
        }

        return $pool['testing_enabled'];
    }

    /**
     * Discard every cached pooled wrapper.
     */
    protected static function discardCachedConnections(): void
    {
        $exception = null;

        foreach (static::$pooledConnections as $pooled) {
            try {
                $pooled->discard();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        static::$pooledConnections = [];
        static::$connections = [];

        if ($exception !== null) {
            throw $exception;
        }
    }
}
