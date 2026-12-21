<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Throwable;

use function array_reverse;
use function bin2hex;
use function dirname;
use function random_bytes;
use function strtolower;

trait InteractsWithTenancyDatabases
{
    /**
     * Assert that a connection reached its declared database engine.
     */
    protected function assertTenancyDatabaseEngine(
        ConnectionInterface $connection,
        string $driver,
    ): void {
        $this->assertSame($driver, $connection->getDriverName());

        $version = (string) $connection->scalar(
            $driver === 'sqlite'
                ? 'select sqlite_version()'
                : 'select version()',
        );

        match ($driver) {
            'mysql' => $this->assertStringNotContainsString(
                'mariadb',
                strtolower($version),
            ),
            'mariadb' => $this->assertStringContainsString(
                'mariadb',
                strtolower($version),
            ),
            'pgsql' => $this->assertStringContainsString(
                'postgresql',
                strtolower($version),
            ),
            'sqlite' => $this->assertMatchesRegularExpression(
                '/^\d+\.\d+/',
                $version,
            ),
        };
    }

    /**
     * Run a callback against an isolated prefixed connection with the Tenancy core tables migrated.
     *
     * @param callable(string, string): void $callback
     */
    protected function withIsolatedTenantSchema(
        callable $callback,
        string $prefix = 't_',
        ?string $connectionName = null,
    ): void {
        $database = $this->app->make(DatabaseManager::class);
        $config = $this->app->make(ConfigRepository::class);
        $originalConfigDefault = $config->string('database.default');
        $sourceConnection = $connectionName ?? $database->getDefaultConnection();
        $driver = $database->connection($sourceConnection)->getDriverName();
        $runConnection = "{$prefix}schema_{$driver}_" . bin2hex(random_bytes(4));
        $configuration = (new ConfigurationUrlParser)->parseConfiguration(
            $config->array("database.connections.{$sourceConnection}"),
        );
        $configuration['prefix'] = $prefix . bin2hex(random_bytes(3)) . '_';
        $configuration['prefix_indexes'] = true;
        $config->set("database.connections.{$runConnection}", $configuration);
        $database->purge($runConnection);

        try {
            $config->set('database.default', $runConnection);

            $database->usingConnection($runConnection, function () use ($database, $runConnection, $driver, $callback): void {
                $connection = $database->connection($runConnection);
                $this->assertTenancyDatabaseEngine($connection, $driver);

                if ($driver === 'sqlite') {
                    $connection->getSchemaBuilder()->enableForeignKeyConstraints();
                }

                $tenancyRoot = dirname(__DIR__, 4) . '/src/tenancy/database/migrations';
                $tenancyMigrations = [
                    require "{$tenancyRoot}/0000_00_00_000000_create_tenants_table.php",
                    require "{$tenancyRoot}/2026_07_23_000100_create_tenant_domains_table.php",
                    require "{$tenancyRoot}/2026_07_23_000200_create_session_handoff_tokens_table.php",
                    require "{$tenancyRoot}/2026_07_23_000300_create_impersonation_tokens_table.php",
                    require "{$tenancyRoot}/2026_07_23_000400_create_tenant_purge_records_table.php",
                    require "{$tenancyRoot}/2026_07_23_000500_create_tenant_access_grants_table.php",
                ];

                $startedMigrations = [];
                $primaryFailure = null;

                try {
                    foreach ($tenancyMigrations as $migration) {
                        $startedMigrations[] = $migration;
                        $migration->up();
                    }

                    $callback($runConnection, $driver);
                } catch (Throwable $throwable) {
                    $primaryFailure = $throwable;

                    throw $throwable;
                } finally {
                    $cleanupFailure = null;

                    foreach (array_reverse($startedMigrations) as $migration) {
                        try {
                            $migration->down();
                        } catch (Throwable $throwable) {
                            $cleanupFailure ??= $throwable;
                        }
                    }

                    if ($primaryFailure === null && $cleanupFailure !== null) {
                        throw $cleanupFailure;
                    }
                }
            });
        } finally {
            $config->set('database.default', $originalConfigDefault);
            $database->purge($runConnection);
        }
    }
}
