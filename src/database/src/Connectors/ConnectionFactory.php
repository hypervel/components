<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

use Closure;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\MariaDbConnection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\ConfigurationUrlParser;
use Hypervel\Support\Number;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use SensitiveParameter;

use function array_all;
use function array_key_exists;
use function array_merge;
use function call_user_func;
use function in_array;
use function is_string;
use function trim;

class ConnectionFactory
{
    /**
     * The custom connection resolvers.
     *
     * @var array<string, callable>
     */
    protected array $extensions = [];

    /**
     * Create a new connection factory instance.
     */
    public function __construct(
        protected Container $container
    ) {
    }

    /**
     * Establish a database connection based on the configuration.
     *
     * @param array<string, mixed> $config
     */
    public function make(#[SensitiveParameter] array $config, ?string $name = null): Connection
    {
        $config = $this->parseConfig($config, $name);

        // First we will check by the connection name to see if an extension has been
        // registered specifically for that connection. If it has we will call the
        // Closure and pass it the config allowing it to resolve the connection.
        // Next we will check to see if an extension has been registered for a driver
        // and will call the Closure if so, which allows us to have a more generic
        // resolver for the drivers themselves which applies to all connections.
        $resolver = $this->getExtension($config, $name);

        if ($resolver !== null) {
            $connection = call_user_func($resolver, $config, $name);

            if (! $connection instanceof Connection) {
                throw new InvalidArgumentException('Database connection extensions must return a Connection instance.');
            }

            return $connection;
        }

        return $this->createPdoConnectionFromConfig($config);
    }

    /**
     * Create a logical connection from selected endpoint configuration and its PDO handles or resolvers.
     *
     * @param array<string, mixed> $config
     * @param (Closure(): PDO)|PDO $pdo
     * @param null|(Closure(): PDO)|PDO $readPdo
     *
     * @internal
     */
    public function makeWithPdo(#[SensitiveParameter] array $config, PDO|Closure $pdo, PDO|Closure|null $readPdo = null): PdoConnection
    {
        return $this->createConnection(
            $config['driver'],
            $pdo,
            $config['database'],
            $config['prefix'],
            $config,
        )->setReadPdo($readPdo);
    }

    /**
     * Get the extension resolver for a connection configuration.
     *
     * @param array<string, mixed> $config
     */
    public function getExtension(#[SensitiveParameter] array $config, ?string $name): ?callable
    {
        $driver = $config['driver'] ?? null;

        return $name !== null && isset($this->extensions[$name])
            ? $this->extensions[$name]
            : ($driver !== null ? $this->extensions[$driver] ?? null : null);
    }

    /**
     * Register an extension connection resolver.
     *
     * The resolver persists in the singleton factory's extensions array for the
     * worker lifetime and applies to every subsequent connection.
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $name, callable $resolver): void
    {
        $this->extensions[$name] = $resolver;
    }

    /**
     * Remove an extension connection resolver.
     *
     * Mutates the singleton factory's extensions array; concurrent
     * coroutines establishing connections may see the resolver removed
     * mid-resolution.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetExtension(string $name): void
    {
        unset($this->extensions[$name]);
    }

    /**
     * Create an in-memory SQLite connection using a shared PDO.
     *
     * Used by connection pooling for in-memory SQLite where all pool slots
     * must share the same PDO instance to see the same data. Without this,
     * each pooled connection would get its own empty in-memory database.
     *
     * @param array<string, mixed> $config
     */
    public function makeSqliteFromSharedPdo(PDO $pdo, #[SensitiveParameter] array $config, ?string $name = null): PdoConnection
    {
        $connectionConfig = $this->sharedSqliteConfig($config, $name);

        // Use createConnection() so a custom SQLite resolver still applies to the shared PDO.
        return $this->createConnection(
            'sqlite',
            $pdo,
            $connectionConfig['database'],
            $connectionConfig['prefix'],
            $connectionConfig
        );
    }

    /**
     * Create the initial pooled in-memory SQLite connection.
     *
     * @param array<string, mixed> $config
     */
    public function makeSharedInMemorySqliteConnection(#[SensitiveParameter] array $config, ?string $name = null): PdoConnection
    {
        return $this->createSingleConnection($this->sharedSqliteConfig($config, $name));
    }

    /**
     * Shared in-memory SQLite uses the writer's PDO for both roles.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function sharedSqliteConfig(#[SensitiveParameter] array $config, ?string $name): array
    {
        $config = $this->parseConfig($config, $name);
        $this->ensureNoSharedInMemorySqliteExtension($config);

        return isset($config['read']) || isset($config['write'])
            ? $this->selectEndpoint($this->endpoints($config), 'write')
            : $config;
    }

    /**
     * Parse and prepare the database configuration.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function parseConfig(#[SensitiveParameter] array $config, ?string $name): array
    {
        if (array_key_exists('url', $config)) {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        }

        $config['prefix'] ??= '';
        $config['name'] ??= $name;

        return $config;
    }

    /**
     * @internal
     * @param array<string, mixed> $config
     */
    public static function validateEndpoint(#[SensitiveParameter] array $config, ?string $name, ?Container $container = null): void
    {
        $driver = $config['driver'] ?? null;

        // Schema tools and missing-file creation read this name without opening the connection.
        if ($driver === 'sqlite' && is_string($config['database'] ?? null)) {
            SQLiteDatabase::ensureAbsoluteFilename($config['database'], $name);

            return;
        }

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        if ($driver !== 'pgsql' && MySqlConnector::socketPath($config, $name) !== null) {
            return;
        }

        $portKey = $driver === 'pgsql' && isset($config['connect_via_port']) ? 'connect_via_port' : 'port';
        if (array_key_exists($portKey, $config)) {
            $port = Number::tryParseNonNegativeInteger($config[$portKey]);
            if ($port === null || $port < 1 || $port > 65535) {
                $target = $name === null ? '' : " [{$name}]";
                throw new InvalidArgumentException("Database connection{$target} requires a valid [{$portKey}] from 1 to 65535.");
            }
        }

        if ($driver === 'pgsql') {
            foreach (['connect_via_database', ...PostgresConnector::SSL_OPTIONS] as $key) {
                if (isset($config[$key]) && (! is_string($config[$key]) || trim($config[$key]) === '')) {
                    $target = $name === null ? '' : " [{$name}]";
                    throw new InvalidArgumentException("Database connection{$target} requires a valid [{$key}]. Supply a nonblank string or omit it.");
                }
            }
            if (! array_key_exists('host', $config)) {
                return;
            }
        }

        $hosts = Arr::wrap($config['host'] ?? null);
        if ($hosts !== [] && array_all($hosts, static fn ($host) => is_string($host) && trim($host) !== '')) {
            return;
        }

        // A custom PDO connector can supply the host. Schema tools still read the
        // driver's port and TLS settings, and the built-in CLI needs its own host.
        if ($container?->bound("db.connector.{$driver}")) {
            return;
        }

        $target = $name === null ? '' : " [{$name}]";
        throw new InvalidArgumentException("Database connection{$target} requires a host. Set a nonempty host or supply a URL with a host.");
    }

    /**
     * Determine if the configuration has a read side.
     *
     * @param array<string, mixed> $config
     */
    public function hasReadConfig(#[SensitiveParameter] array $config): bool
    {
        return isset($config[ConnectionName::READ]);
    }

    /**
     * Get the single-role read configuration for a read / write connection.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function configForRead(#[SensitiveParameter] array $config): array
    {
        $readConfig = $this->selectEndpoint($this->endpoints($config), 'read');

        $readConfig[Connection::READ_WRITE_TYPE_CONFIG_KEY] ??= ConnectionName::READ;

        return $readConfig;
    }

    /**
     * Get the write configuration for a read / write connection.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     *
     * @internal
     */
    public function configForWrite(#[SensitiveParameter] array $config): array
    {
        return $this->selectEndpoint($this->endpoints($config), 'write');
    }

    /**
     * Create a PDO-backed connection from its configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function createPdoConnectionFromConfig(#[SensitiveParameter] array $config): PdoConnection
    {
        if (isset($config['read']) || isset($config['write'])) {
            return $this->createReadWriteConnection($config);
        }

        self::validateEndpoint($config, $config['name'], $this->container);

        return $this->createSingleConnection($config);
    }

    /**
     * Create a single PDO-backed connection instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createSingleConnection(#[SensitiveParameter] array $config): PdoConnection
    {
        return $this->createConnection(
            self::requiredDriver($config),
            $this->createPdoResolver($config),
            $config['database'],
            $config['prefix'],
            $config
        );
    }

    /**
     * Create a read / write database connection instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createReadWriteConnection(#[SensitiveParameter] array $config): PdoConnection
    {
        $endpoints = $this->endpoints($config);
        $connection = $this->createSingleConnection($this->selectEndpoint($endpoints, 'write'));
        $read = $this->selectEndpoint($endpoints, 'read');

        return $connection
            ->setReadPdo($this->createPdoResolver($read))
            ->setReadPdoConfig($read);
    }

    /**
     * Resolve all candidates before selecting a server. An unsplit connection serves both roles.
     *
     * @param array<string, mixed> $config
     * @return array{read: list<array<string, mixed>>, write: list<array<string, mixed>>}
     */
    public function endpoints(#[SensitiveParameter] array $config, ?string $name = null): array
    {
        return $this->resolveEndpoints($this->parseConfig($config, $name), validate: true);
    }

    /**
     * Resolve roles for offline analysis and custom clients that own their transport.
     *
     * @internal
     * @param array<string, mixed> $config parsed connection configuration
     * @return array{read: list<array<string, mixed>>, write: list<array<string, mixed>>}
     */
    public function configuredEndpoints(#[SensitiveParameter] array $config): array
    {
        return $this->resolveEndpoints($config, validate: false);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{read: list<array<string, mixed>>, write: list<array<string, mixed>>}
     */
    private function resolveEndpoints(#[SensitiveParameter] array $config, bool $validate): array
    {
        $name = $config['name'];
        $extension = $this->getExtension($config, $name) !== null;

        if (! isset($config['read']) && ! isset($config['write'])) {
            if ($validate && ! $extension) {
                self::validateEndpoint($config, $name, $this->container);
            }

            return ['read' => [$config], 'write' => [$config]];
        }

        $driver = $extension ? ($config['driver'] ?? null) : self::requiredDriver($config);

        if (! $extension && ! isset($config['read'], $config['write'])) {
            $target = $name === null ? '' : " on database connection [{$name}]";

            throw new InvalidArgumentException("Configure both [read] and [write] or neither{$target}. Use [] to inherit the connection settings.");
        }

        $base = $config;
        unset($base['read'], $base['write']);
        $endpoints = ['read' => [], 'write' => []];

        foreach (['write', 'read'] as $role) {
            if ($extension && ($config[$role] ?? []) === []) {
                $endpoints[$role] = $role === 'read' ? $endpoints['write'] : [$base];

                continue;
            }

            $records = isset($config[$role][0]) ? $config[$role] : [$config[$role]];

            foreach ($records as $record) {
                $endpoint = $this->parseConfig(array_merge($base, $record), $name);

                if ($driver !== null && $endpoint['driver'] !== $driver) {
                    $actual = $endpoint['driver'] ?? 'null';
                    $target = $name === null ? '' : " for [{$name}]";

                    throw new InvalidArgumentException(
                        "The [{$role}] driver [{$actual}] must match the connection driver [{$driver}]{$target}. Use a separate named connection for a different driver."
                    );
                }

                if ($validate && ! $extension) {
                    self::validateEndpoint($endpoint, $name, $this->container);
                }

                $endpoints[$role][] = $endpoint;
            }
        }

        return $endpoints;
    }

    /**
     * Select one endpoint when creating a physical connection.
     *
     * @param array<'read'|'write', list<array<string, mixed>>> $endpoints
     * @param 'read'|'write' $role
     * @return array<string, mixed>
     */
    protected function selectEndpoint(#[SensitiveParameter] array $endpoints, string $role): array
    {
        $records = $endpoints[$role];

        return isset($records[1]) ? Arr::random($records) : $records[0];
    }

    /**
     * Create a new Closure that resolves to a PDO instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createPdoResolver(#[SensitiveParameter] array $config): Closure
    {
        if (in_array($config['driver'], ['mysql', 'mariadb'], true) && MySqlConnector::socketPath($config) !== null) {
            return $this->createPdoResolverWithoutHosts($config);
        }

        return array_key_exists('host', $config)
            ? $this->createPdoResolverWithHosts($config)
            : $this->createPdoResolverWithoutHosts($config);
    }

    /**
     * Create a new Closure that resolves to a PDO instance with a specific host or an array of hosts.
     *
     * @param array<string, mixed> $config
     *
     * @throws PDOException
     */
    protected function createPdoResolverWithHosts(#[SensitiveParameter] array $config): Closure
    {
        return function () use ($config) {
            $exception = null;

            foreach (Arr::shuffle($this->parseHosts($config)) as $host) {
                $config['host'] = $host;

                try {
                    return $this->createConnector($config)->connect($config);
                } catch (PDOException $e) {
                    $exception = $e;
                }
            }

            if ($exception !== null) {
                throw $exception;
            }
        };
    }

    /**
     * Parse the hosts configuration item into an array.
     *
     * @param array<string, mixed> $config
     * @return array<array-key, string>
     *
     * @throws InvalidArgumentException
     */
    protected function parseHosts(#[SensitiveParameter] array $config): array
    {
        $hosts = Arr::wrap($config['host']);

        if ($hosts === []) {
            $name = isset($config['name']) ? " [{$config['name']}]" : '';
            throw new InvalidArgumentException("Database connection{$name} requires a host. Set its host or supply a URL with a host.");
        }

        return $hosts;
    }

    /**
     * Create a new Closure that resolves to a PDO instance where there is no configured host.
     *
     * @param array<string, mixed> $config
     */
    protected function createPdoResolverWithoutHosts(#[SensitiveParameter] array $config): Closure
    {
        return fn () => $this->createConnector($config)->connect($config);
    }

    /**
     * @internal
     * @param array<string, mixed> $config
     */
    public static function requiredDriver(#[SensitiveParameter] array $config, ?string $name = null): string
    {
        if (! is_string($config['driver'] ?? null) || $config['driver'] === '') {
            $name ??= $config['name'] ?? null;
            $target = $name === null ? '' : " [{$name}]";

            throw new InvalidArgumentException("Specify a driver or URL on the database connection{$target}.");
        }

        return $config['driver'];
    }

    /**
     * Create a connector instance based on the configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    public function createConnector(#[SensitiveParameter] array $config): ConnectorInterface
    {
        $driver = self::requiredDriver($config);

        if ($this->container->bound($key = "db.connector.{$driver}")) {
            return $this->container->make($key);
        }

        return match ($driver) {
            'mysql' => new MySqlConnector,
            'mariadb' => new MariaDbConnector,
            'pgsql' => new PostgresConnector,
            'sqlite' => new SQLiteConnector,
            default => throw new InvalidArgumentException("Unsupported driver [{$driver}]."),
        };
    }

    /**
     * Create a new connection instance.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function createConnection(string $driver, PDO|Closure $connection, string $database, string $prefix = '', #[SensitiveParameter] array $config = []): PdoConnection
    {
        if ($resolver = Connection::getResolver($driver)) {
            $resolvedConnection = $resolver($connection, $database, $prefix, $config);

            if (! $resolvedConnection instanceof PdoConnection) {
                throw new InvalidArgumentException('PDO connection resolvers must return a PdoConnection instance.');
            }

            return $resolvedConnection;
        }

        return match ($driver) {
            'mysql' => new MySqlConnection($connection, $database, $prefix, $config),
            'mariadb' => new MariaDbConnection($connection, $database, $prefix, $config),
            'pgsql' => new PostgresConnection($connection, $database, $prefix, $config),
            'sqlite' => new SQLiteConnection($connection, $database, $prefix, $config),
            default => throw new InvalidArgumentException("Unsupported driver [{$driver}]."),
        };
    }

    /**
     * Ensure pooled in-memory SQLite uses a PDO connection resolver.
     *
     * @param array<string, mixed> $config
     */
    private function ensureNoSharedInMemorySqliteExtension(#[SensitiveParameter] array $config): void
    {
        $name = $config['name'] ?? null;

        if (($name !== null && isset($this->extensions[$name]))
            || isset($this->extensions['sqlite'])) {
            throw new LogicException(
                "Pooled in-memory SQLite connections cannot use config-first extensions. Use Connection::resolverFor('sqlite', ...) to register a PDO connection subclass."
            );
        }
    }
}
