<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Events\ConnectionEstablished;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use SensitiveParameter;
use UnitEnum;

use function array_intersect;
use function array_keys;
use function count;
use function Hypervel\Support\enum_value;
use function is_null;
use function is_string;
use function sprintf;

/**
 * @mixin Connection
 * @mixin PdoConnection
 */
class DatabaseManager implements ConnectionResolverInterface
{
    use InteractsWithTime;
    use Macroable {
        __call as macroCall;
    }

    /**
     * Context key for query duration handlers that have run in the current coroutine.
     */
    public const string QUERY_DURATION_HANDLERS_CONTEXT_KEY = '__database.query_duration_handlers';

    /**
     * The active connection instances.
     *
     * Note: In Hypervel's pooled connection mode, connections are stored
     * per-coroutine in Context, not in this array. This property exists
     * for Laravel API compatibility but is not populated during normal
     * pooled operation.
     *
     * @var array<array-key, Connection>
     */
    protected array $connections = [];

    /**
     * The callback to be executed to reconnect to a database.
     */
    protected Closure $reconnector;

    /**
     * All registered query duration handlers.
     *
     * @var array<int, array{connection: string, key: string, threshold: float|int, handler: callable}>
     */
    protected array $queryDurationHandlers = [];

    /**
     * Indicates if the manager-level query duration listener has been registered.
     */
    protected bool $queryDurationListenerRegistered = false;

    /**
     * All registered transaction duration handlers.
     *
     * @var array<int, array{connection: string, threshold: float|int, handler: callable}>
     */
    protected array $transactionDurationHandlers = [];

    /**
     * Indicates if the manager-level transaction duration listeners have been registered.
     */
    protected bool $transactionDurationListenersRegistered = false;

    /**
     * Create a new database manager instance.
     */
    public function __construct(
        protected ContainerContract $app,
        protected ConnectionFactory $factory
    ) {
        $this->reconnector = fn (Connection $connection) => $this->refreshConnection($connection);
    }

    /**
     * Get a database connection instance.
     *
     * Delegates to ConnectionResolver for pooled, per-coroutine connection management.
     * Resolves the default connection name here (checking Context for usingConnection override)
     * before passing to the resolver.
     */
    public function connection(UnitEnum|string|null $name = null): Connection
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        return $this->app->make('db.resolver')->connection($name);
    }

    /**
     * Get the connection already held by the current resolver.
     *
     * Resolvers without connection inspection support resolve normally.
     */
    public function getHeldConnection(UnitEnum|string|null $name = null): ?Connection
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        $resolver = $this->app->make('db.resolver');

        return $resolver instanceof ConnectionResolver
            ? $resolver->getHeldConnection($name)
            : $resolver->connection($name);
    }

    /**
     * Determine whether a connection has an applicable transaction without borrowing a pool slot.
     */
    public function hasApplicableTransaction(UnitEnum|string|null $name = null): bool
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        $resolver = $this->app->make('db.resolver');

        if ($resolver instanceof ConnectionResolver) {
            return $resolver->hasApplicableTransaction($name);
        }

        return $resolver->connection($name)->hasApplicableTransaction();
    }

    /**
     * Get the query grammar date format of a connection.
     *
     * The pooled resolver answers without holding a connection once its pool
     * knows the format; other resolvers resolve the connection as usual.
     */
    public function connectionDateFormat(UnitEnum|string|null $name = null): string
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        $resolver = $this->app->make('db.resolver');

        if ($resolver instanceof ConnectionResolver) {
            return $resolver->connectionDateFormat($name);
        }

        return $resolver->connection($name)->getQueryGrammar()->getDateFormat();
    }

    /**
     * Resolve a connection directly without using the connection pool.
     *
     * This method is used by SimpleConnectionResolver for testing and Capsule
     * environments where connection pooling is not needed. It manages connections
     * in the $connections array like Laravel's original DatabaseManager.
     *
     * @internal For use by SimpleConnectionResolver only
     */
    public function resolveConnectionDirectly(string $name): Connection
    {
        if (! isset($this->connections[$name])) {
            $connectionName = ConnectionName::parse($name);

            $connection = $this->configure(
                $this->makeConnection($connectionName)
            );

            if ($connectionName->isWrite()) {
                $connection->useWriteConnectionExclusively();
            }

            $this->connections[$name] = $connection;

            $this->dispatchConnectionEstablishedEvent($connection);
        }

        return $this->connections[$name];
    }

    /**
     * Build a database connection instance from the given configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws RuntimeException Always - dynamic connections not supported in Hypervel
     */
    #[Unsupported('Configure every connection in config/database.php.')]
    public function build(#[SensitiveParameter] array $config): never
    {
        throw new RuntimeException(
            'Dynamic database connections via DB::build() are not supported in Hypervel. '
            . 'Configure all connections in config/database.php instead.'
        );
    }

    /**
     * Get a database connection instance from the given configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws RuntimeException Always - dynamic connections not supported in Hypervel
     */
    #[Unsupported('Configure every connection in config/database.php.')]
    public function connectUsing(string $name, #[SensitiveParameter] array $config, bool $force = false): never
    {
        throw new RuntimeException(
            'Dynamic database connections via DB::connectUsing() are not supported in Hypervel. '
            . 'Configure all connections in config/database.php instead.'
        );
    }

    /**
     * Make the database connection instance.
     */
    protected function makeConnection(ConnectionName|string $name): Connection
    {
        $connectionName = is_string($name) ? ConnectionName::parse($name) : $name;
        $config = $this->configuration($connectionName);

        if ($connectionName->role !== null) {
            $config[Connection::READ_WRITE_TYPE_CONFIG_KEY] = $connectionName->role;
        }

        return $this->factory->make($config, $connectionName->base);
    }

    /**
     * Get the configuration for a connection.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function configuration(ConnectionName|string $name): array
    {
        $connectionName = is_string($name) ? ConnectionName::parse($name) : $name;

        /** @var array<string, array<string, mixed>> $connections */
        $connections = $this->app->make('config')->array('database.connections', []);

        $config = Arr::get($connections, $connectionName->base);

        if (is_null($config)) {
            throw new InvalidArgumentException("Database connection [{$connectionName->base}] not configured.");
        }

        $config = $this->factory->parseConfig($config, $connectionName->base);

        if ($connectionName->isRead()
            && $this->factory->hasReadConfig($config)
            && $this->factory->getExtension($config, $connectionName->base) === null) {
            return $this->factory->configForRead($config);
        }

        return $config;
    }

    /**
     * Prepare the database connection instance.
     */
    protected function configure(Connection $connection): Connection
    {
        // Set the event dispatcher if available.
        if ($this->app->bound('events')) {
            $connection->setEventDispatcher($this->app->make('events'));
        }

        if ($this->app->bound('db.transactions')) {
            $connection->setTransactionManager($this->app->make('db.transactions'));
        }

        // Set a reconnector callback to reconnect from this manager with the name of
        // the connection, which will allow us to reconnect from the connections.
        $connection->setReconnector($this->reconnector);

        return $connection;
    }

    /**
     * Dispatch the ConnectionEstablished event if the event dispatcher is available.
     */
    protected function dispatchConnectionEstablishedEvent(Connection $connection): void
    {
        if (! $this->app->bound('events')) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        if ($events->hasListeners(ConnectionEstablished::class)) {
            $events->dispatch(new ConnectionEstablished($connection));
        }
    }

    /**
     * Disconnect from the given database and flush its pool.
     *
     * In pooled mode, this disconnects the current coroutine's connection,
     * clears its context key (so the next connection() call gets a fresh
     * pooled connection), and flushes the pool. Use this when connection
     * configuration has changed and you need to fully reset.
     *
     * Flushes the shared pool used by every coroutine; concurrent coroutines
     * holding pooled connections will release them back into a discarded
     * pool, and the current coroutine may briefly hold two pooled connections
     * (the old one releases via defer at coroutine end).
     */
    #[BootOrTestsOnly]
    public function purge(UnitEnum|string|null $name = null): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $requestedName = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;
        $connectionName = ConnectionName::parse($requestedName);
        $variants = $this->connectionNameVariants($requestedName);

        foreach ($variants as $variant) {
            $this->disconnectManagerOwnedConnection(ConnectionName::parse($variant));
        }

        $leaseState = CoroutineContext::get(ConnectionLeaseState::CONTEXT_KEY);

        foreach ($variants as $variant) {
            // Deferred release still owns the session, but idle cleanup must not revisit a purged pool.
            CoroutineContext::forget($this->getConnectionContextKey($variant));
            unset($leaseState->leases[$variant], $this->connections[$variant]);
        }

        // Clear resolver-level caching (e.g., DatabaseConnectionResolver's static cache)
        $resolver = $this->app->make('db.resolver');
        if ($resolver instanceof CachedConnectionResolver) {
            foreach ($variants as $variant) {
                $resolver->flush($variant);
            }
        }

        // Purge the pools to honor config changes.
        if ($this->app->has(PoolManager::class)) {
            $this->app->make(PoolManager::class)->purgeForConnection($connectionName->base);
        }
    }

    /**
     * Return the current execution's idle database sessions to their pools.
     */
    public function releaseIdleConnections(): void
    {
        ConnectionResolver::releaseIdleConnections();
    }

    /**
     * Disconnect from the given database.
     *
     * In pooled mode, close the current execution's driver resources and retain
     * its logical connection, which reconnects on next use. Session leases
     * invalidate their physical holder and settle the slot at the next release.
     * Whole-connection pools retain their wrapper until execution ends.
     *
     * In non-pooled mode, disconnects the connection stored in the manager's cache
     * for SimpleConnectionResolver or in a CachedConnectionResolver's cache.
     */
    public function disconnect(UnitEnum|string|null $name = null): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $requestedName = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;
        $connectionName = ConnectionName::parse($requestedName);

        $this->disconnectManagerOwnedConnection($connectionName);

        $resolver = $this->app->make('db.resolver');

        if ($resolver instanceof CachedConnectionResolver
            && ($connection = $resolver->getResolvedConnection($connectionName->requested)) !== null
        ) {
            $connection->disconnect();
        }
    }

    /**
     * Disconnect a connection owned directly by the database manager.
     */
    protected function disconnectManagerOwnedConnection(ConnectionName $connectionName): void
    {
        $connection = CoroutineContext::get($this->getConnectionContextKey($connectionName->requested));

        if ($connection instanceof Connection) {
            $connection->disconnect();
        }

        if (isset($this->connections[$connectionName->requested])) {
            $this->connections[$connectionName->requested]->disconnect();
        }
    }

    /**
     * Reconnect to the given database.
     *
     * In pooled mode, if this coroutine already has a connection, refreshes
     * its driver resources and returns it. In non-pooled mode, refreshes the
     * existing connection in place. Otherwise gets a fresh connection.
     */
    public function reconnect(UnitEnum|string|null $name = null): Connection
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        // Pooled mode: if we already have a connection in this coroutine, reconnect it
        $contextKey = $this->getConnectionContextKey($name);
        $connection = CoroutineContext::get($contextKey);
        if ($connection instanceof Connection) {
            $connection->reconnect();

            return $connection;
        }

        // Non-pooled mode: refresh the existing connection in place.
        if (isset($this->connections[$name])) {
            $this->connections[$name]->reconnect();

            return $this->connections[$name];
        }

        $resolver = $this->app->make('db.resolver');

        if ($resolver instanceof CachedConnectionResolver
            && ($connection = $resolver->getResolvedConnection($name)) !== null
        ) {
            $connection->reconnect();

            return $connection;
        }

        // No existing connection — get a fresh one
        return $this->connection($name);
    }

    /**
     * Set the default database connection for the callback execution.
     *
     * Uses Context for coroutine-safe state management, ensuring concurrent
     * requests don't interfere with each other's default connection.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public function usingConnection(UnitEnum|string $name, callable $callback): mixed
    {
        $previous = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);

        CoroutineContext::set(
            ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY,
            $name instanceof UnitEnum ? (string) enum_value($name) : $name
        );

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
            } else {
                CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $previous);
            }
        }
    }

    /**
     * Refresh the driver resources on the invoking connection.
     */
    protected function refreshConnection(Connection $connection): Connection
    {
        $name = $connection->getNameWithReadWriteType()
            ?? throw new RuntimeException('Cannot reconnect an unnamed database connection.');

        $fresh = $this->configure(
            $this->makeConnection($name)
        );

        $connection->refreshFrom($fresh);
        $this->dispatchConnectionEstablishedEvent($connection);

        return $connection;
    }

    /**
     * Get the default connection name.
     *
     * Checks Context first for per-coroutine override (from usingConnection()),
     * then falls back to the global config default.
     */
    public function getDefaultConnection(): ?string
    {
        /** @var null|string $defaultConnection */
        $defaultConnection = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY)
            ?? $this->app->make('config')->nullableString('database.default', null);

        return $defaultConnection;
    }

    /**
     * Register a callback to be invoked when the current connection queries for longer than a given amount of time.
     *
     * The callback persists on the database manager for the worker lifetime and affects every subsequent request for the same connection.
     */
    #[BootOnly]
    public function whenQueryingForLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $connectionName = $this->getEffectiveConnectionName();
        $key = count($this->queryDurationHandlers);

        $this->queryDurationHandlers[] = [
            'connection' => $connectionName,
            'key' => $this->queryDurationHandlerKey($key, $connectionName),
            'threshold' => $this->thresholdInMilliseconds($threshold),
            'handler' => $handler,
        ];

        $this->registerQueryDurationListener();
    }

    /**
     * Register a callback to be invoked when a transaction on the current connection runs for longer than a given amount of time.
     *
     * The callback persists on the database manager for the worker lifetime and affects every subsequent request for the same connection.
     * Request-time callbacks belong on the connection itself, which discards them when the connection is released.
     *
     * @param (callable(Connection, TransactionCommitted|TransactionRolledBack, float): mixed) $handler
     */
    #[BootOnly]
    public function whenTransactionRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $this->transactionDurationHandlers[] = [
            'connection' => $this->getEffectiveConnectionName(),
            'threshold' => $this->thresholdInMilliseconds($threshold),
            'handler' => $handler,
        ];

        $this->registerTransactionDurationListeners();
    }

    /**
     * Allow all the query duration handlers to run again for the current connection.
     */
    public function allowQueryDurationHandlersToRunAgain(): void
    {
        $connectionName = $this->getEffectiveConnectionName();
        $baseConnectionName = ConnectionName::parse($connectionName)->base;
        /** @var array<string, true> $ranHandlers */
        $ranHandlers = CoroutineContext::get(self::QUERY_DURATION_HANDLERS_CONTEXT_KEY, []);

        foreach ($this->queryDurationHandlers as $config) {
            if ($config['connection'] === $connectionName || $config['connection'] === $baseConnectionName) {
                unset($ranHandlers[$config['key']]);
            }
        }

        CoroutineContext::set(self::QUERY_DURATION_HANDLERS_CONTEXT_KEY, $ranHandlers);

        $connection = $this->connection($connectionName);
        $connection->allowQueryDurationHandlersToRunAgain();
    }

    /**
     * Set the default connection name for the current execution context.
     *
     * Writes to coroutine Context so concurrent requests in the same Swoole
     * worker are not affected. A null value clears the override and
     * getDefaultConnection() falls back to config('database.default').
     */
    public function setDefaultConnection(UnitEnum|string|null $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        if ($name === null) {
            CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
        } else {
            CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $name);
        }
    }

    /**
     * Get the context key for storing a connection.
     *
     * Uses the same format as ConnectionResolver for consistency.
     */
    protected function getConnectionContextKey(string $name): string
    {
        return sprintf('__database.connection.%s', $name);
    }

    /**
     * Get all coroutine/cache variants for a connection name.
     *
     * @return string[]
     */
    protected function connectionNameVariants(UnitEnum|string|null $name): array
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultConnection()
            : $name;

        $base = ConnectionName::parse($name)->base;

        return [$base, $base . '::read', $base . '::write'];
    }

    /**
     * Get the current effective connection name.
     */
    protected function getEffectiveConnectionName(): string
    {
        return $this->getDefaultConnection();
    }

    /**
     * Register the manager-level query duration listener.
     */
    protected function registerQueryDurationListener(): void
    {
        if ($this->queryDurationListenerRegistered || ! $this->app->bound('events')) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        $events->listen(QueryExecuted::class, function (QueryExecuted $event) {
            $matchingHandlers = [];
            $connectionNameWithReadWriteType = $event->connection->getNameWithReadWriteType();

            foreach ($this->queryDurationHandlers as $config) {
                if ($this->monitorsConnection($config['connection'], $event->connectionName, $connectionNameWithReadWriteType)) {
                    $matchingHandlers[] = $config;
                }
            }

            if ($matchingHandlers === []) {
                return;
            }

            /** @var array<string, true> $ranHandlers */
            $ranHandlers = CoroutineContext::get(self::QUERY_DURATION_HANDLERS_CONTEXT_KEY, []);
            $handlers = [];

            foreach ($matchingHandlers as $config) {
                if (! isset($ranHandlers[$config['key']]) && $event->connection->totalQueryDuration() > $config['threshold']) {
                    $ranHandlers[$config['key']] = true;
                    $handlers[] = $config['handler'];
                }
            }

            if ($handlers === []) {
                return;
            }

            CoroutineContext::set(self::QUERY_DURATION_HANDLERS_CONTEXT_KEY, $ranHandlers);

            foreach ($handlers as $handler) {
                $handler($event->connection, $event);
            }
        });

        $this->queryDurationListenerRegistered = true;
    }

    /**
     * Register the manager-level transaction duration listeners.
     */
    protected function registerTransactionDurationListeners(): void
    {
        if ($this->transactionDurationListenersRegistered || ! $this->app->bound('events')) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        // Like Laravel's listeners, these monitors only see transactions whose begin and completion events are delivered.
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $event) {
            if ($event->transactionLevel !== 1) {
                return;
            }

            $timing = $event->connection->transactionTiming($event);

            if ($timing !== null) {
                $timing->beginDelivered = true;
            }
        });

        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], function (TransactionCommitted|TransactionRolledBack $event) {
            if ($event->transactionLevel !== 0) {
                return;
            }

            $timing = $event->connection->transactionTiming($event);

            if (! $timing?->beginDelivered) {
                return;
            }

            // A deferred event can arrive after the pool has reset the connection's role.
            foreach ($this->transactionDurationHandlers as $config) {
                if ($timing->duration > $config['threshold'] && $this->monitorsConnection($config['connection'], $event->connectionName, $timing->connectionName)) {
                    $config['handler']($event->connection, $event, $timing->duration);
                }
            }
        });

        $this->transactionDurationListenersRegistered = true;
    }

    /**
     * Determine if a duration handler registered for a connection name monitors the given connection.
     *
     * A base connection name also monitors its read and write aliases.
     */
    protected function monitorsConnection(string $registeredName, ?string $connectionName, ?string $connectionNameWithReadWriteType): bool
    {
        return $registeredName === $connectionName
            || $registeredName === $connectionNameWithReadWriteType;
    }

    /**
     * Convert a duration threshold to milliseconds.
     */
    protected function thresholdInMilliseconds(DateTimeInterface|CarbonInterval|float|int $threshold): float|int
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        return $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;
    }

    /**
     * Get the coroutine-local key for a query duration handler registration.
     */
    protected function queryDurationHandlerKey(int $key, string $connectionName): string
    {
        return $connectionName . ':' . $key;
    }

    /**
     * Get all of the supported drivers.
     *
     * @return string[]
     */
    public function supportedDrivers(): array
    {
        return ['mysql', 'mariadb', 'pgsql', 'sqlite'];
    }

    /**
     * Get all of the drivers that are actually available.
     *
     * @return string[]
     */
    public function availableDrivers(): array
    {
        return array_intersect(
            $this->supportedDrivers(),
            PDO::getAvailableDrivers()
        );
    }

    /**
     * Register an extension connection resolver.
     *
     * Extensions are stored on the ConnectionFactory so they are consulted
     * by both the pooled path (PooledConnection → factory) and the non-pooled
     * path (DatabaseManager → factory).
     *
     * The resolver persists on the singleton ConnectionFactory for the worker
     * lifetime and applies to every subsequent connection.
     */
    #[BootOnly]
    public function extend(string $name, callable $resolver): void
    {
        $this->factory->extend($name, $resolver);
    }

    /**
     * Remove an extension connection resolver.
     *
     * Mutates the singleton ConnectionFactory's extension registry;
     * concurrent coroutines establishing connections may see the resolver
     * removed mid-resolution.
     */
    #[BootOrTestsOnly]
    public function forgetExtension(string $name): void
    {
        $this->factory->forgetExtension($name);
    }

    /**
     * Return all of the created connections.
     *
     * Note: In Hypervel's pooled connection mode, connections are stored
     * per-coroutine in Context rather than in this array. This method
     * returns an empty array in normal pooled operation. Use the pool
     * infrastructure to inspect active connections if needed.
     *
     * @return array<array-key, Connection>
     */
    public function getConnections(): array
    {
        return $this->connections;
    }

    /**
     * Purge all connections on the current manager instance.
     *
     * Resolves the DatabaseManager from the container and disconnects
     * every active connection. Safe to call when no container or no
     * database manager exists (e.g., unit tests).
     *
     * Uses bound() - not has() - because Application::has() falls through to
     * class_exists(), so any string that case-insensitively matches a loaded
     * PHP class name would falsely report bound. bound() only checks
     * bindings/instances/aliases.
     *
     * Calls purge() on every connection (flushes the shared pools);
     * concurrent coroutines lose their cached connection references
     * mid-request.
     */
    #[BootOrTestsOnly]
    public static function purgeConnections(): void
    {
        $container = Container::getInstance();

        if (! $container->bound('db')) {
            return;
        }

        /** @var static $db */
        $db = $container->make('db');

        foreach (array_keys($db->getConnections()) as $name) {
            $db->purge((string) $name);
        }
    }

    /**
     * Set the database reconnector callback.
     *
     * The reconnector persists on the singleton DatabaseManager for the worker
     * lifetime and is invoked for every disconnected connection across all
     * coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function setReconnector(callable $reconnector): void
    {
        $this->reconnector = $reconnector(...);
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's application reference; per-request use races
     * across coroutines and breaks every concurrent database operation.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Application $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically pass methods to the default connection.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->connection()->{$method}(...$parameters);
    }
}
