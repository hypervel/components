<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Config\Repository as ConfigContract;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Support\Env;
use InvalidArgumentException;

use function array_key_exists;
use function array_replace;
use function in_array;
use function is_array;
use function is_string;
use function sort;
use function str_ends_with;
use function strlen;
use function substr;

/**
 * Provides per-worker database isolation for parallel testing.
 *
 * Two-phase approach:
 * 1. Config rewrite (early, in CreatesApplication): rewrites the default
 *    connection's database name to {database}_test_{token} before
 *    defineEnvironment() runs, so custom connections derived from the
 *    default connection inherit the correct database name.
 * 2. Database creation: Testbench and the database testing traits create
 *    the worker database when a test needs it.
 *
 * In-memory SQLite databases are skipped — each worker process gets its
 * own memory space naturally.
 */
trait InteractsWithParallelDatabase
{
    /**
     * Rewrite the default connection's database name for parallel testing.
     *
     * Config-only — does not create connections or purge pools. Called early
     * in CreatesApplication (after config is loaded, before defineEnvironment)
     * so that custom connections derived from the default connection inherit
     * the per-worker database name.
     *
     * No-op when not running in parallel or when using in-memory SQLite.
     * @param mixed $app
     */
    protected function configureParallelDatabaseName($app): void
    {
        if (! empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])) {
            return;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parallel test runner sets each process's token in its environment)
        $token = Env::get('TEST_TOKEN');

        if ($token === null) {
            return;
        }

        /** @var ConfigContract $config */
        $config = $app->make('config');
        // @phpstan-ignore hypervel.untypedConfigRead (Skip parallel database setup when a test supplies a placeholder connection.)
        $connection = $config->get('database.default');

        if (! is_string($connection)) {
            return;
        }

        $configurationPath = "database.connections.{$connection}";
        // @phpstan-ignore hypervel.untypedConfigRead (Skip parallel database setup when a test supplies a placeholder connection.)
        $declaredConfiguration = $config->get($configurationPath);

        // Skip if no real connection is configured (e.g., mocked test apps)
        if (! is_array($declaredConfiguration)) {
            return;
        }

        $configuration = $this->normalizeParallelDatabaseConfiguration($declaredConfiguration);
        $driver = $configuration['driver'] ?? null;
        $database = $configuration['database'] ?? null;

        if (! is_string($database) || ! $this->shouldManageParallelDatabase($driver, $database)) {
            return;
        }

        $configuration['database'] = $this->parallelTestDatabase($database, (string) $token);

        if ($configuration !== $declaredConfiguration) {
            $config->set($configurationPath, $configuration);
        }
    }

    /**
     * Determine whether a test connection targets the default worker database.
     */
    protected function usesParallelDatabase(ConnectionInterface $connection): bool
    {
        /** @var ConfigContract $config */
        $config = $this->app->make('config');
        $default = $config->nullableString('database.default', null);

        if ($default === null) {
            return false;
        }

        if ($connection->getName() === $default) {
            return true;
        }

        $configuration = $config->nullableArray("database.connections.{$default}", null);

        if (($configuration['driver'] ?? null) !== $connection->getDriverName()
            || ($configuration['database'] ?? null) !== $connection->getDatabaseName()) {
            return false;
        }

        if ($connection->getDriverName() === 'sqlite') {
            return true;
        }

        $role = $connection->getConfig(Connection::READ_WRITE_TYPE_CONFIG_KEY) ?? ConnectionName::WRITE;
        $endpoints = $configuration[$role] ?? [];
        $address = $this->parallelDatabaseAddress($connection->getConfig());

        foreach (isset($endpoints[0]) ? $endpoints : [$endpoints] as $endpoint) {
            if ($this->parallelDatabaseAddress(array_replace($configuration, $endpoint)) === $address) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the configured server address without opening a database connection.
     *
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    protected function parallelDatabaseAddress(array $configuration): array
    {
        $mysql = in_array($configuration['driver'], ['mysql', 'mariadb'], true);
        if ($mysql && ! empty($configuration['unix_socket'])) {
            return ['socket' => $configuration['unix_socket']];
        }

        // The connection factory shuffles hosts. PDO MySQL defaults to port 3306,
        // while libpq can take its port from the environment.
        $hosts = (array) ($configuration['host'] ?? []);
        sort($hosts, SORT_STRING);

        $port = $configuration['port'] ?? ($mysql ? 3306 : null);
        $database = $configuration['database'];
        if ($configuration['driver'] === 'pgsql') {
            $port = $configuration['connect_via_port'] ?? $port;
            $database = $configuration['connect_via_database'] ?? $database;
        }

        return [
            'host' => $hosts,
            'port' => (string) $port,
            'database' => $database,
        ];
    }

    /**
     * Ensure the per-worker database exists, creating it if needed.
     *
     * Testbench calls this after a requirement matches the driver of a connection
     * that uses the worker database, before it checks the server version. Database
     * testing traits also call it after the app boots.
     *
     * No-op when not running in parallel or when using in-memory SQLite.
     */
    protected function ensureParallelDatabaseExists(): void
    {
        if (! empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])) {
            return;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parallel test runner sets each process's token in its environment)
        $token = Env::get('TEST_TOKEN');

        if ($token === null) {
            return;
        }

        /** @var ConfigContract $config */
        $config = $this->app->make('config');
        // @phpstan-ignore hypervel.untypedConfigRead (Skip parallel database setup when a test supplies a placeholder connection.)
        $connection = $config->get('database.default');

        if (! is_string($connection)) {
            return;
        }

        $configurationPath = "database.connections.{$connection}";
        // @phpstan-ignore hypervel.untypedConfigRead (Skip parallel database setup when a test supplies a placeholder connection.)
        $declaredConfiguration = $config->get($configurationPath);

        if (! is_array($declaredConfiguration)) {
            return;
        }

        $configuration = $this->normalizeParallelDatabaseConfiguration($declaredConfiguration);
        $driver = $configuration['driver'] ?? null;
        $database = $configuration['database'] ?? null;

        if (! is_string($database) || ! $this->shouldManageParallelDatabase($driver, $database)) {
            return;
        }

        if ($configuration !== $declaredConfiguration) {
            $config->set($configurationPath, $configuration);
        }

        $this->ensureParallelDatabaseExistsFor($this->app, $connection, $configuration, (string) $token);
    }

    /**
     * Ensure the given normalized worker database exists, creating it from its base database if missing.
     *
     * @param array<string, mixed> $configuration
     */
    protected function ensureParallelDatabaseExistsFor(
        mixed $app,
        string $connection,
        array $configuration,
        string $token
    ): void {
        /** @var string $database */
        $database = $configuration['database'];
        $configurationPath = "database.connections.{$connection}";
        /** @var ConfigContract $config */
        $config = $app->make('config');
        $databaseManager = $app->make('db');

        // Try to connect — if it fails, create the database from the base connection.
        try {
            $databaseManager->connection($connection)->getSchemaBuilder()->hasTable('__parallel_check');
        } catch (QueryException) {
            $baseConfiguration = $configuration;
            $baseConfiguration['database'] = $this->parallelDatabaseBaseName($database, $token);

            // Switch to the original database to run CREATE DATABASE.
            $config->set($configurationPath, $baseConfiguration);
            $databaseManager->purge($connection);

            $databaseManager->connection($connection)->getSchemaBuilder()->createDatabase($database);

            // Switch back to the per-worker database.
            $config->set($configurationPath, $configuration);
            $databaseManager->purge($connection);
        }
    }

    /**
     * Determine if the database should be managed for parallel testing.
     */
    protected function shouldManageParallelDatabase(mixed $driver, string $database): bool
    {
        if ($database === '') {
            return false;
        }

        if ($driver !== 'sqlite') {
            return true;
        }

        if (SQLiteDatabase::isInMemory($database)) {
            return false;
        }

        if (SQLiteDatabase::isUri($database)) {
            throw new InvalidArgumentException(
                'SQLite URI databases cannot be automatically managed during parallel testing. '
                . 'Configure a plain filesystem path or run with --without-databases.'
            );
        }

        return true;
    }

    /**
     * Get the per-worker test database name.
     */
    protected function parallelTestDatabase(string $database, string $token): string
    {
        $database = $this->parallelDatabaseBaseName($database, $token);

        return "{$database}_test_{$token}";
    }

    /**
     * Get the database name before any parallel-testing suffix.
     */
    protected function parallelDatabaseBaseName(string $database, string $token): string
    {
        $suffix = "_test_{$token}";

        return str_ends_with($database, $suffix)
            ? substr($database, 0, -strlen($suffix))
            : $database;
    }

    /**
     * Normalize and validate a parallel database configuration.
     *
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    protected function normalizeParallelDatabaseConfiguration(array $configuration): array
    {
        $configuration = (new ConfigurationUrlParser)->parseConfiguration($configuration);

        foreach (['read', 'write'] as $role) {
            $endpoints = $configuration[$role] ?? null;

            if (! is_array($endpoints)) {
                continue;
            }

            $hasEndpointIdentity = array_key_exists('database', $endpoints)
                || array_key_exists('url', $endpoints);

            if (isset($endpoints[0])) {
                foreach ($endpoints as $endpoint) {
                    if (is_array($endpoint)
                        && (array_key_exists('database', $endpoint) || array_key_exists('url', $endpoint))) {
                        $hasEndpointIdentity = true;

                        break;
                    }
                }
            }

            if ($hasEndpointIdentity) {
                throw new InvalidArgumentException(
                    'Read/write connections with endpoint-specific databases or URLs cannot be automatically managed during parallel testing. '
                    . 'Configure a single database identity or run with --without-databases.'
                );
            }
        }

        return $configuration;
    }
}
