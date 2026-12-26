<?php

declare(strict_types=1);

namespace Hypervel\Database\Pool;

use Hypervel\ConnectionPool\BorrowRateTracker;
use Hypervel\ConnectionPool\ConnectionPool;
use Hypervel\ConnectionPool\PoolOptions;
use Hypervel\Contracts\ConnectionPool\Connection as PoolConnection;
use Hypervel\Contracts\ConnectionPool\UsageTracker;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coordinator\Timer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use LogicException;
use PDO;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_key_exists;
use function array_map;
use function array_replace;
use function array_values;
use function count;
use function hrtime;
use function in_array;
use function is_int;
use function json_encode;
use function min;
use function sprintf;

/**
 * Database connection pool.
 *
 * For in-memory SQLite, manages a shared PDO behind a single pooled owner.
 * Non-pooled paths (Capsule, SimpleConnectionResolver) bypass this entirely
 * and get isolated connections as expected.
 */
class DatabasePool extends ConnectionPool
{
    /**
     * The database pool configuration.
     *
     * @var array<string, mixed>
     */
    protected array $config;

    protected bool $usesSessionLeases;

    protected ?bool $supportsDriverSessionLeases = null;

    protected ?bool $retainsSessionsAfterWrites = null;

    protected ?Timer $heartbeatTimer = null;

    protected ?int $heartbeatTimerId = null;

    protected bool $heartbeatStarted = false;

    /**
     * Shared PDO for in-memory SQLite.
     */
    protected ?PDO $sharedInMemorySqlitePdo = null;

    /**
     * The query grammar date format new borrowers start from, recorded from the pool's physical connections.
     *
     * Date casts in coroutines that hold no connection read it instead of borrowing one.
     */
    protected ?string $dateFormat = null;

    /**
     * Create a database connection pool.
     */
    public function __construct(Container $container, string $name)
    {
        $connectionName = ConnectionName::parse($name);
        $configService = $container->make('config');
        $key = sprintf('database.connections.%s', $connectionName->base);

        if (! $configService->has($key)) {
            throw new InvalidArgumentException(sprintf('Database connection [%s] not configured.', $connectionName->base));
        }

        /** @var array<string, mixed> $config */
        $config = $configService->array($key);

        /** @var ConnectionFactory $factory */
        $factory = $container->make('db.factory');
        $config = $factory->parseConfig($config, $connectionName->base);
        $poolConfig = $config;

        if ($connectionName->isRead() && $factory->hasReadConfig($config)) {
            $poolConfig = $this->readPoolConfig($factory, $connectionName, $config);
            $config[Connection::READ_WRITE_TYPE_CONFIG_KEY] = ConnectionName::READ;
        }

        $this->config = $config;
        $this->usesSessionLeases = $this->supportsSessionLeases($factory, $connectionName, $config);

        $poolOptions = Arr::except(
            Arr::get($poolConfig, 'pool', []),
            ['testing_enabled'],
        );

        $minimum = array_key_exists('min_retained_connections', $poolOptions) ? $poolOptions['min_retained_connections'] : 1;
        $maximum = array_key_exists('max_connections', $poolOptions) ? $poolOptions['max_connections'] : 10;

        if ($this->isInMemorySqlite($poolConfig)
            && is_int($minimum)
            && is_int($maximum)
            && $minimum >= 0
            && $maximum >= 1
            && $minimum <= $maximum
        ) {
            $poolOptions['min_retained_connections'] = min($minimum, 1);
            $poolOptions['max_connections'] = 1;
        }

        parent::__construct($container, $name, $poolOptions);
        $this->configureConnectTimeout();

        $this->heartbeatTimer = new Timer($this->getLogger());

        // The sole managed wrapper must retain one PDO for the database lifetime.
        if ($this->isInMemorySqlite($poolConfig)) {
            $this->sharedInMemorySqlitePdo = $this->createSharedInMemorySqlitePdo();
        }
    }

    /**
     * Start the idle monitor and heartbeat when configured.
     */
    protected function startMaintenance(): void
    {
        parent::startMaintenance();
        $this->startHeartbeat();
    }

    /**
     * Get the shared PDO for in-memory SQLite, or null for other drivers/configurations.
     */
    public function getSharedInMemorySqlitePdo(): ?PDO
    {
        return $this->sharedInMemorySqlitePdo;
    }

    /**
     * Restore the shared in-memory database retained between tests.
     *
     * Replaces the database used by every subsequent pool borrower.
     */
    #[TestsOnly(whenShared: true)]
    public function restoreSharedInMemorySqlitePdo(PDO $pdo): void
    {
        if ($this->getBorrowedCount() > 0) {
            throw new LogicException('Cannot restore the in-memory SQLite database while connections are borrowed.');
        }

        while ($connection = $this->popIdleConnection()) {
            $this->destroyConnection($connection);
        }

        $this->sharedInMemorySqlitePdo = $pdo;
    }

    /**
     * Record the query grammar date format of one of the pool's connections.
     *
     * @internal
     */
    public function recordDateFormat(Connection $connection): void
    {
        $this->dateFormat = $connection->getQueryGrammar()->getDateFormat();
    }

    /**
     * Forget the recorded date format, once a connection of the pool has been closed or replaced.
     *
     * @internal
     */
    public function forgetDateFormat(): void
    {
        $this->dateFormat = null;
    }

    /**
     * Get the recorded query grammar date format, if a connection recorded one since the last was closed.
     *
     * @internal
     */
    public function recordedDateFormat(): ?string
    {
        return $this->dateFormat;
    }

    /**
     * Determine whether callers can return the pool's PDO sessions before execution ends.
     *
     * Opted-in extension drivers are checked separately by supportsDriverSessionLeases().
     */
    public function usesSessionLeases(): bool
    {
        return $this->usesSessionLeases;
    }

    /**
     * Determine whether an opted-in driver's endpoints can share a logical connection.
     */
    public function supportsDriverSessionLeases(): bool
    {
        // Drivers that retain whole connections may use their own configuration shapes.
        return $this->supportsDriverSessionLeases ??= $this->supportsSessionLeases(
            $this->container->make('db.factory'),
            ConnectionName::parse($this->name),
            $this->config,
            allowExtensions: true,
        );
    }

    /**
     * Determine whether a connection that modified records keeps its session.
     *
     * Sticky and write-routed reads must reach the server that took the
     * connection's writes, which a later borrow may not when writes can reach
     * different servers.
     */
    public function retainsSessionsAfterWrites(): bool
    {
        return $this->retainsSessionsAfterWrites ??= $this->writesReachDifferentServers(
            $this->container->make('db.factory'),
            ConnectionName::parse($this->name),
            $this->config,
        );
    }

    /**
     * Determine whether endpoints can share a logical connection without bypassing extensions.
     *
     * @param array<string, mixed> $config
     */
    protected function supportsSessionLeases(ConnectionFactory $factory, ConnectionName $name, #[SensitiveParameter] array $config, bool $allowExtensions = false): bool
    {
        if (! $allowExtensions && $factory->getExtension($config, $name->base) !== null) {
            return false;
        }

        $role = $this->connectionRole($factory, $name, $config);

        if (! isset($config[$role])) {
            return true;
        }

        $identity = null;

        foreach ($this->roleEndpoints($factory, $role, $config) as $endpoint) {
            if (! $allowExtensions && $role === 'read' && $factory->getExtension($endpoint, $name->base) !== null) {
                return false;
            }

            $candidateIdentity = [$endpoint['driver'] ?? null, $endpoint['database'] ?? null, $endpoint['prefix']];

            if ($identity !== null && $identity !== $candidateIdentity) {
                return false;
            }

            $identity = $candidateIdentity;
        }

        return true;
    }

    /**
     * Determine whether the role receiving this pool's writes can select different servers.
     *
     * @param array<string, mixed> $config
     */
    protected function writesReachDifferentServers(ConnectionFactory $factory, ConnectionName $name, #[SensitiveParameter] array $config): bool
    {
        $role = $this->connectionRole($factory, $name, $config);
        $servers = [];

        foreach (isset($config[$role]) ? $this->roleEndpoints($factory, $role, $config) : [$config] as $endpoint) {
            $driver = $endpoint['driver'] ?? null;

            // A MySQL socket identifies the server on its own, with or without a host, which it then ignores.
            if (in_array($driver, ['mysql', 'mariadb'], true) && ! empty($endpoint['unix_socket'])) {
                $servers[json_encode([(string) $endpoint['unix_socket']])] = true;

                continue;
            }

            $port = $driver === 'pgsql'
                ? ($endpoint['connect_via_port'] ?? $endpoint['port'] ?? '')
                : ($endpoint['port'] ?? '');
            $database = $driver === 'pgsql'
                ? ($endpoint['connect_via_database'] ?? $endpoint['database'])
                : '';

            foreach (Arr::wrap($endpoint['host'] ?? null) ?: [null] as $host) {
                $servers[json_encode([(string) $host, (string) $port, (string) $database])] = true;
            }
        }

        return count($servers) > 1;
    }

    /**
     * Get the role used by every operation on this pool's connections.
     *
     * @param array<string, mixed> $config
     * @return 'read'|'write'
     */
    protected function connectionRole(ConnectionFactory $factory, ConnectionName $name, #[SensitiveParameter] array $config): string
    {
        return $name->isRead() && $factory->hasReadConfig($config) ? 'read' : 'write';
    }

    /**
     * Get the merged endpoint configuration of each record a role may select.
     *
     * @param 'read'|'write' $role
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    protected function roleEndpoints(ConnectionFactory $factory, string $role, #[SensitiveParameter] array $config): array
    {
        $records = isset($config[$role][0]) ? $config[$role] : [$config[$role]];

        return array_map(
            static fn (array $record): array => $role === 'read'
                ? $factory->configForRead(array_replace($config, [$role => $record]))
                : $factory->configForWrite(array_replace($config, [$role => $record])),
            array_values($records),
        );
    }

    /**
     * Create a new pooled connection.
     */
    protected function createConnection(): PoolConnection
    {
        return new PooledConnection($this->container, $this, $this->config);
    }

    /**
     * Expose the pool connection deadline to the database driver.
     */
    private function configureConnectTimeout(): void
    {
        $this->config['connect_timeout'] ??= $this->options->connectTimeout;
    }

    /**
     * Create the shared PDO for in-memory SQLite via the factory.
     *
     * Uses the normal PDO resolver pipeline so initial construction and
     * refresh produce the same connection subclass.
     */
    protected function createSharedInMemorySqlitePdo(): PDO
    {
        $factory = $this->container->make('db.factory');
        $connection = $factory->makeSharedInMemorySqliteConnection($this->config, $this->name);

        try {
            return $connection->resolveRawPdo();
        } finally {
            // Only the pool should retain this PDO after its bootstrap holder is discarded.
            $connection->setPdo(null)->setReadPdo(null);
        }
    }

    /**
     * Create a usage policy for this database pool.
     */
    protected function createUsageTracker(): ?UsageTracker
    {
        return new BorrowRateTracker;
    }

    /**
     * Check if this pool is for an in-memory SQLite database.
     *
     * @param array<string, mixed> $config
     */
    protected function isInMemorySqlite(#[SensitiveParameter] array $config): bool
    {
        if (($config['driver'] ?? '') !== 'sqlite') {
            return false;
        }

        $database = $config['database'] ?? '';

        return SQLiteDatabase::isInMemory($database);
    }

    /**
     * Resolve consistent pool settings without choosing a physical read endpoint.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function readPoolConfig(ConnectionFactory $factory, ConnectionName $name, #[SensitiveParameter] array $config): array
    {
        $records = isset($config['read'][0]) ? $config['read'] : [$config['read']];
        $poolConfig = null;
        $poolOptions = null;

        foreach ($records as $record) {
            $readConfig = $factory->configForRead(array_replace($config, ['read' => $record]));
            $this->ensureNotDerivedInMemorySqlitePool($name, $readConfig);
            $options = PoolOptions::fromArray(Arr::except($readConfig['pool'] ?? [], ['testing_enabled']));

            if ($poolOptions !== null && $poolOptions != $options) {
                throw new InvalidArgumentException(
                    "Read records for database connection [{$name->requested}] must use the same effective pool options."
                );
            }

            $poolConfig ??= $readConfig;
            $poolOptions ??= $options;
        }

        // @phpstan-ignore return.type (a read configuration always has at least one record)
        return $poolConfig;
    }

    /**
     * Ensure a derived read pool does not point at an in-memory SQLite database.
     *
     * @param array<string, mixed> $config
     */
    protected function ensureNotDerivedInMemorySqlitePool(ConnectionName $name, #[SensitiveParameter] array $config): void
    {
        if (($config['driver'] ?? null) !== 'sqlite') {
            return;
        }

        $database = $config['database'] ?? '';

        if (SQLiteDatabase::isInMemory($database)) {
            throw new InvalidArgumentException(
                "Database connection [{$name->requested}] cannot use a derived read pool for in-memory SQLite."
            );
        }
    }

    /**
     * Close the database pool and clear its shared resources.
     */
    public function close(): void
    {
        if ($this->isClosed()) {
            return;
        }

        $this->clearHeartbeat();

        try {
            parent::close();
        } finally {
            $this->sharedInMemorySqlitePdo = null;
        }
    }

    /**
     * Start the heartbeat timer if configured.
     */
    protected function startHeartbeat(): void
    {
        $timer = $this->heartbeatTimer;

        if ($this->heartbeatStarted || $this->isClosed() || $timer === null
            || $this->options->heartbeatInterval === null || $this->sharedInMemorySqlitePdo !== null
        ) {
            return;
        }

        $identifier = $this->maintenanceIdentifier();
        if ($identifier === null) {
            return;
        }

        // Timer creation can reenter pool lifecycle methods through startup hooks.
        $this->heartbeatStarted = true;

        try {
            $timerId = $timer->tick(
                $this->options->heartbeatInterval,
                function (bool $isClosing): ?string {
                    if ($isClosing || $this->isClosed()) {
                        $this->heartbeatStarted = false;
                        $this->heartbeatTimerId = null;

                        return Timer::STOP;
                    }

                    $this->heartbeat();

                    return null;
                },
                $identifier,
            );
        } catch (Throwable $exception) {
            $this->heartbeatStarted = false;

            throw $exception;
        }

        if (! $this->heartbeatStarted || $this->isClosed()) {
            $this->heartbeatStarted = false;
            $timer->clear($timerId);

            return;
        }

        $this->heartbeatTimerId = $timerId;
    }

    /**
     * Clear the heartbeat timer.
     */
    protected function clearHeartbeat(): void
    {
        $timerId = $this->heartbeatTimerId;
        $this->heartbeatTimerId = null;
        $this->heartbeatStarted = false;

        if ($timerId !== null) {
            $this->heartbeatTimer?->clear($timerId);
        }
    }

    /**
     * Run one heartbeat sweep over currently idle connections.
     */
    protected function heartbeat(): void
    {
        $connectionsToInspect = $this->getIdleCount();

        for ($index = 0; $index < $connectionsToInspect; ++$index) {
            /** @var false|PooledConnection $connection */
            $connection = $this->popIdleConnection();

            if ($connection === false) {
                break;
            }

            $this->heartbeatConnection($connection);
        }
    }

    /**
     * Heartbeat one idle connection.
     */
    protected function heartbeatConnection(PooledConnection $connection): void
    {
        try {
            $now = hrtime(true) / 1e9;

            $expired = $connection->isLifetimeExpired($now)
                || ($connection->isIdleExpired($now)
                    && $this->getManagedCount() > $this->options->minRetainedConnections);
            $healthy = ! $expired && $connection->ping($this->options->heartbeatTimeout);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                try {
                    $this->discardHeartbeatConnection($connection);
                } catch (CanceledException) {
                } catch (Throwable $cleanupException) {
                    $this->report($cleanupException);
                }

                throw $exception;
            }

            $this->report('Database heartbeat failed: ' . $exception);
            $healthy = false;
        }

        if ($healthy && ! $this->isClosed()) {
            $this->requeueConnection($connection);
        } else {
            $this->discardHeartbeatConnection($connection);
        }
    }

    /**
     * Discard an idle connection from the pool.
     */
    protected function discardHeartbeatConnection(PooledConnection $connection): void
    {
        try {
            if ($connection->hasOpenTransaction()) {
                $this->report('Database heartbeat found an idle connection with an open transaction.');
            }
        } catch (Throwable $exception) {
            $this->report('Database heartbeat transaction check failed: ' . $exception);
        }

        $this->destroyConnection($connection);
    }
}
