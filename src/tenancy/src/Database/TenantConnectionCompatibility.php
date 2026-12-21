<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\DatabaseManager;
use Hypervel\Tenancy\Models\Tenant;
use Throwable;
use UnexpectedValueException;

use function array_any;
use function array_filter;
use function array_merge;
use function array_values;
use function in_array;
use function is_array;
use function realpath;
use function str_contains;
use function str_starts_with;
use function strtolower;

class TenantConnectionCompatibility
{
    /**
     * Create the tenant connection check.
     */
    public function __construct(
        protected DatabaseManager $database,
        protected Repository $config,
    ) {
    }

    /**
     * Determine whether the given connection shares the tenant connection's physical database, schema, and prefix.
     */
    public function sharesDatabase(string $connection): bool
    {
        $base = ConnectionName::parse($connection)->base;
        $tenantConnection = $this->tenantConnectionName();

        if ($base === $tenantConnection) {
            return true;
        }

        [$driver, $mismatch] = $this->compareConfiguredLocations(
            $base,
            $tenantConnection,
        );

        if ($mismatch !== null) {
            return false;
        }

        return $this->liveIdentityErrors(
            $base,
            $base,
            $tenantConnection,
            $driver,
        ) === [];
    }

    /**
     * Return every error that keeps an engine connection from sharing the tenant connection's database.
     *
     * @param string $label The engine name used in the messages
     * @return list<string>
     */
    public function errors(string $label, string $connection): array
    {
        $connection = ConnectionName::withoutWriteType($connection) ?? $connection;
        $tenantConnection = $this->tenantConnectionName();

        if ($connection === $tenantConnection) {
            return [];
        }

        [$driver, $mismatch] = $this->compareConfiguredLocations(
            $connection,
            $tenantConnection,
        );

        if ($mismatch !== null) {
            return [
                "{$label} database connection [{$connection}] and tenant connection [{$tenantConnection}] differ in [{$mismatch}].",
            ];
        }

        try {
            return $this->liveIdentityErrors(
                $label,
                $connection,
                $tenantConnection,
                $driver,
            );
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $reason = $exception->getMessage();

            return [
                $reason !== ''
                    ? "{$label} database connection [{$connection}] and tenant connection [{$tenantConnection}] could not be inspected through their authoritative write sessions: {$reason}"
                    : "{$label} database connection [{$connection}] and tenant connection [{$tenantConnection}] could not be inspected through their authoritative write sessions.",
            ];
        }
    }

    /**
     * Compare configured write locations for a connection against the tenant connection.
     *
     * @return array{0: string, 1: ?string}
     */
    protected function compareConfiguredLocations(
        string $connection,
        string $tenantConnection,
    ): array {
        $candidates = $this->writeCandidates($connection);
        $tenantCandidates = $this->writeCandidates($tenantConnection);
        $locations = $this->locationIdentities(
            $connection,
            $candidates,
        );
        $tenantLocations = $this->locationIdentities(
            $tenantConnection,
            $tenantCandidates,
        );

        return [
            (string) ($candidates[0]['driver'] ?? ''),
            $this->locationMismatchProperty($locations, $tenantLocations),
        ];
    }

    /**
     * Return the tenant model's authoritative connection name.
     */
    protected function tenantConnectionName(): string
    {
        $tenantClass = $this->config->string('tenancy.tenant_model');
        /** @var Tenant $tenant */
        $tenant = new $tenantClass;

        return $tenant->getConnectionName()
            ?? $this->config->string('database.default');
    }

    /**
     * Return every effective write candidate for one database connection.
     *
     * @return list<array<string, mixed>>
     */
    protected function writeCandidates(string $connection): array
    {
        $parser = new ConfigurationUrlParser;
        $configured = $parser->parseConfiguration(
            $this->config->array("database.connections.{$connection}"),
        );

        if (! isset($configured['read'])) {
            return [$configured];
        }

        $write = $configured['write'];
        $writes = isset($write[0]) ? array_values($write) : [$write];
        $candidates = [];

        foreach ($writes as $candidate) {
            $merged = array_merge($configured, $candidate);
            unset($merged['read'], $merged['write']);
            $candidates[] = $parser->parseConfiguration($merged);
        }

        return $candidates;
    }

    /**
     * Return normalized authoritative locations grouped per writer for one connection.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<non-empty-list<array{driver: string, endpoint: string, database: string, prefix: string}>>
     */
    protected function locationIdentities(
        string $connection,
        array $candidates,
    ): array {
        $groups = [];

        foreach ($candidates as $candidate) {
            $driver = $candidate['driver'] ?? null;
            $prefix = (string) ($candidate['prefix'] ?? '');

            if ($driver === 'sqlite') {
                $group = [[
                    'driver' => 'sqlite',
                    'endpoint' => $this->sqliteDatabaseIdentity(
                        $connection,
                        (string) ($candidate['database'] ?? ''),
                    ),
                    'database' => '',
                    'prefix' => $prefix,
                ]];

                if (! in_array($group, $groups, true)) {
                    $groups[] = $group;
                }

                continue;
            }

            $family = in_array($driver, ['mysql', 'mariadb'], true)
                ? 'mysql'
                : $driver;
            $logicalDatabase = (string) ($candidate['database'] ?? '');
            $logicalPort = (string) ($candidate['port'] ?? match ($family) {
                'mysql' => 3306,
                'pgsql' => 5432,
                default => '',
            });
            $socket = (string) ($candidate['unix_socket'] ?? '');

            if ($family === 'mysql' && $socket !== '') {
                $group = [[
                    'driver' => 'mysql',
                    'endpoint' => 'socket:' . $socket,
                    'database' => $logicalDatabase,
                    'prefix' => $prefix,
                ]];

                if (! in_array($group, $groups, true)) {
                    $groups[] = $group;
                }

                continue;
            }

            $effectiveDatabase = $family === 'pgsql'
                ? (string) ($candidate['connect_via_database'] ?? $candidate['database'] ?? '')
                : $logicalDatabase;
            $effectivePort = $family === 'pgsql'
                ? (string) ($candidate['connect_via_port'] ?? $candidate['port'] ?? 5432)
                : $logicalPort;

            $hosts = $candidate['host'] ?? '';
            $hosts = is_array($hosts) ? $hosts : [$hosts];

            foreach ($hosts as $host) {
                $normalizedHost = strtolower((string) $host);
                $group = [[
                    'driver' => (string) $family,
                    'endpoint' => $normalizedHost . ':' . $effectivePort,
                    'database' => $effectiveDatabase,
                    'prefix' => $prefix,
                ]];

                // Preserve logical pool-to-direct PostgreSQL matches alongside the effective DSN route.
                if ($family === 'pgsql' && ($effectivePort !== $logicalPort || $effectiveDatabase !== $logicalDatabase)) {
                    $group[] = [
                        'driver' => 'pgsql',
                        'endpoint' => $normalizedHost . ':' . $logicalPort,
                        'database' => $logicalDatabase,
                        'prefix' => $prefix,
                    ];
                }

                if (! in_array($group, $groups, true)) {
                    $groups[] = $group;
                }
            }
        }

        return $groups;
    }

    /**
     * Return the first configured location property that differs.
     *
     * @param list<non-empty-list<array{driver: string, endpoint: string, database: string, prefix: string}>> $locations
     * @param list<non-empty-list<array{driver: string, endpoint: string, database: string, prefix: string}>> $tenantLocations
     */
    protected function locationMismatchProperty(
        array $locations,
        array $tenantLocations,
    ): ?string {
        $referenceLocations = array_merge(...$tenantLocations);

        foreach ($locations as $group) {
            if (array_any($group, static fn (array $location): bool => in_array($location, $referenceLocations, true))) {
                continue;
            }

            $matchingDriver = array_filter(
                $referenceLocations,
                static fn (array $tenantLocation): bool => $tenantLocation['driver'] === $group[0]['driver'],
            );

            if ($matchingDriver === []) {
                return 'database driver';
            }

            $matchingEndpoint = array_filter(
                $matchingDriver,
                static fn (array $tenantLocation): bool => array_any(
                    $group,
                    static fn (array $location): bool => $tenantLocation['endpoint'] === $location['endpoint'],
                ),
            );

            if ($matchingEndpoint === []) {
                return 'write endpoint';
            }

            $matchingDatabase = array_filter(
                $matchingEndpoint,
                static fn (array $tenantLocation): bool => array_any(
                    $group,
                    static fn (array $location): bool => $tenantLocation['endpoint'] === $location['endpoint']
                        && $tenantLocation['database'] === $location['database'],
                ),
            );

            return $matchingDatabase === [] ? 'database' : 'table prefix';
        }

        return null;
    }

    /**
     * Return one portable SQLite database identity.
     */
    protected function sqliteDatabaseIdentity(
        string $connection,
        string $database,
    ): string {
        if ($database === ':memory:') {
            return "private-memory:{$connection}";
        }

        if (str_starts_with($database, 'file:')
            && str_contains($database, 'mode=memory')
            && str_contains($database, 'cache=shared')) {
            return 'shared-memory:' . $database;
        }

        return 'file:' . (realpath($database) ?: $database);
    }

    /**
     * Compare live server-owned database identities.
     *
     * @return list<string>
     */
    protected function liveIdentityErrors(
        string $label,
        string $connection,
        string $tenantConnection,
        string $driver,
    ): array {
        if ($driver === 'sqlite') {
            return [];
        }

        $engine = $this->database->connection($connection);
        $tenant = $this->database->connection($tenantConnection);

        if ($driver === 'pgsql') {
            return $this->postgresIdentityErrors($label, $engine, $tenant);
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $this->mysqlIdentityErrors($label, $engine, $tenant);
        }

        return [
            "{$label} database connection [{$connection}] uses unsupported driver [{$driver}] for tenant co-location checks.",
        ];
    }

    /**
     * Compare live PostgreSQL database lineage, schema, and prefix.
     *
     * @return list<string>
     */
    protected function postgresIdentityErrors(
        string $label,
        Connection $engine,
        Connection $tenant,
    ): array {
        $engineIdentity = $this->postgresIdentity($engine);
        $tenantIdentity = $this->postgresIdentity($tenant);
        $errors = [];

        if ($engineIdentity['system_identifier'] !== $tenantIdentity['system_identifier']) {
            $errors[] = "The {$label} and tenant connections belong to different PostgreSQL cluster lineages.";
        }

        if ($engineIdentity['database'] !== $tenantIdentity['database']) {
            $errors[] = "The {$label} and tenant connections use different PostgreSQL databases.";
        }

        if ($engineIdentity['schema'] !== $tenantIdentity['schema']) {
            $errors[] = "The {$label} and tenant connections use different PostgreSQL schemas.";
        }

        if ($engine->getTablePrefix() !== $tenant->getTablePrefix()) {
            $errors[] = "The {$label} and tenant connections use different table prefixes.";
        }

        return $errors;
    }

    /**
     * Return one live PostgreSQL database identity.
     *
     * @return array{database: string, schema: string, system_identifier: string}
     */
    protected function postgresIdentity(
        Connection $connection,
    ): array {
        $row = $this->selectIdentityRow(
            $connection,
            <<<'SQL'
                select
                    current_database() as database_name,
                    current_schema() as schema_name,
                    (pg_control_system()).system_identifier::text as system_identifier
                SQL,
        );

        if (($row['database_name'] ?? '') === ''
            || ($row['schema_name'] ?? '') === ''
            || ($row['system_identifier'] ?? '') === '') {
            throw new UnexpectedValueException('The PostgreSQL identity query returned an incomplete result.');
        }

        return [
            'database' => (string) $row['database_name'],
            'schema' => (string) $row['schema_name'],
            'system_identifier' => (string) $row['system_identifier'],
        ];
    }

    /**
     * Compare live MySQL or MariaDB database selection and prefix.
     *
     * @return list<string>
     */
    protected function mysqlIdentityErrors(
        string $label,
        Connection $engine,
        Connection $tenant,
    ): array {
        $engineDatabase = $this->currentMysqlDatabase($engine);
        $tenantDatabase = $this->currentMysqlDatabase($tenant);
        $errors = [];

        if ($engineDatabase !== $tenantDatabase) {
            $errors[] = "The {$label} and tenant connections use different MySQL or MariaDB databases.";
        }

        if ($engine->getTablePrefix() !== $tenant->getTablePrefix()) {
            $errors[] = "The {$label} and tenant connections use different table prefixes.";
        }

        return $errors;
    }

    /**
     * Return one live MySQL or MariaDB database selection.
     */
    protected function currentMysqlDatabase(
        Connection $connection,
    ): string {
        $row = $this->selectIdentityRow(
            $connection,
            'select database() as database_name',
        );

        if (($row['database_name'] ?? '') === '') {
            throw new UnexpectedValueException('The MySQL identity query returned an incomplete result.');
        }

        return (string) $row['database_name'];
    }

    /**
     * Run a read-only identity query on the writer even when the connection is pretending.
     *
     * @return array<string, mixed>
     */
    protected function selectIdentityRow(
        Connection $connection,
        string $query,
    ): array {
        return $connection->withoutPretending(
            static fn (): array => (array) $connection->selectOne($query, useReadPdo: false),
        );
    }
}
