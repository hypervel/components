<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ActivityLog\Database;

use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\QueryException;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;

use function array_any;
use function array_column;
use function array_keys;
use function dirname;
use function str_ends_with;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantActivityLogMigrationDatabaseTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
            ActivityLogServiceProvider::class,
        ];
    }

    /**
     * Define the integration test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
        ]);
    }

    public function testTenantActivityLogMigrationBuildsUuidSchemaIndexesAndForeignKey(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver): void {
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
            $schema = $connection->getSchemaBuilder();
            $migration = $this->migration();

            try {
                $migration->up();

                $columns = [];
                foreach ($schema->getColumns('activity_log') as $column) {
                    $columns[$column['name']] = $column;
                }

                $this->assertArrayHasKey('id', $columns);
                $this->assertArrayHasKey('tenant_id', $columns);
                $this->assertFalse($columns['id']['auto_increment']);

                $expectedIdType = match ($driver) {
                    'pgsql' => 'uuid',
                    'mysql', 'mariadb' => 'char',
                    default => 'varchar',
                };
                $this->assertSame($expectedIdType, $columns['id']['type_name']);

                $indexes = [];
                foreach ($schema->getIndexes('activity_log') as $index) {
                    if (! $index['primary']) {
                        $indexes[$index['name']] = $index['columns'];
                    }
                }

                $this->assertCount(5, $indexes);
                $this->assertContains(['causer_type', 'causer_id'], $indexes);
                $this->assertContains(['created_at', 'id'], $indexes);
                $this->assertContains(['log_name', 'created_at', 'id'], $indexes);
                $this->assertContains(['subject_type', 'subject_id'], $indexes);
                $this->assertContains(['tenant_id', 'created_at', 'id'], $indexes);
                $this->assertNotContains(['tenant_id'], $indexes);
                $this->assertTrue(array_any(
                    array_keys($indexes),
                    static fn (string $name): bool => str_ends_with($name, 'activity_log_tenant_created_at_id_index'),
                ));

                $prefix = $connection->getTablePrefix();
                $foreignKeys = $schema->getForeignKeys('activity_log');
                $this->assertTrue(array_any(
                    $foreignKeys,
                    static fn (array $foreignKey): bool => $foreignKey['foreign_table'] === $prefix . 'tenants'
                        && $foreignKey['columns'] === ['tenant_id']
                        && $foreignKey['foreign_columns'] === ['id'],
                ));

                $archiveTables = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), 'table');
                $this->assertContains('activity_log', $archiveTables);

                try {
                    $connection->table('activity_log')->insert([
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => (string) Str::uuid7(),
                        'log_name' => 'default',
                        'description' => 'foreign',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $this->fail("Expected missing tenant FK rejection on [{$driver}].");
                } catch (QueryException) {
                    $this->assertSame(0, $connection->table('activity_log')->count());
                }
            } finally {
                $migration->down();
            }

            $this->assertFalse($schema->hasTable('activity_log'));
        });
    }

    public function testTenantActivityLogMigrationHonorsGlobalTableOptOut(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection): void {
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
            $schema = $connection->getSchemaBuilder();
            $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal('test-global', 'activity_log');
            $migration = $this->migration();

            try {
                $migration->up();

                $columns = [];
                foreach ($schema->getColumns('activity_log') as $column) {
                    $columns[$column['name']] = $column;
                }

                $this->assertTrue($columns['id']['auto_increment']);
                $this->assertArrayNotHasKey('tenant_id', $columns);
                $this->assertSame([], $schema->getForeignKeys('activity_log'));

                $indexes = [];
                foreach ($schema->getIndexes('activity_log') as $index) {
                    if (! $index['primary']) {
                        $indexes[$index['name']] = $index['columns'];
                    }
                }

                $this->assertCount(4, $indexes);
                $this->assertContains(['causer_type', 'causer_id'], $indexes);
                $this->assertContains(['created_at', 'id'], $indexes);
                $this->assertContains(['log_name', 'created_at', 'id'], $indexes);
                $this->assertContains(['subject_type', 'subject_id'], $indexes);
                $this->assertNotContains(['tenant_id', 'created_at', 'id'], $indexes);
            } finally {
                $migration->down();
            }

            $this->assertFalse($schema->hasTable('activity_log'));
        });
    }

    /**
     * Load the publish-only activity log migration.
     */
    protected function migration(): Migration
    {
        return require dirname(__DIR__, 4)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
    }
}
