<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Notifications\Database;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\QueryException;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;

use function array_any;
use function array_column;
use function array_diff;
use function array_filter;
use function array_values;
use function glob;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantNotificationMigrationDatabaseTest extends TestCase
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

    public function testGeneratedNotificationMigrationBuildsTenantSchemaIndexesAndForeignKey(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection, string $driver): void {
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
            $schema = $connection->getSchemaBuilder();
            $generated = $this->generateNotificationsMigration();
            /** @var Migration $migration */
            $migration = require $generated;

            try {
                $migration->up();

                $this->assertTrue($schema->hasColumn('notifications', 'tenant_id'));
                $this->assertTrue($schema->hasColumn('notifications', 'notifiable_type'));
                $this->assertTrue($schema->hasColumn('notifications', 'notifiable_id'));

                $nonPrimaryIndexes = array_values(array_filter(
                    $schema->getIndexes('notifications'),
                    static fn (array $index): bool => ! $index['primary'],
                ));
                $this->assertCount(1, $nonPrimaryIndexes);
                $this->assertSame(
                    ['tenant_id', 'notifiable_type', 'notifiable_id', 'created_at'],
                    $nonPrimaryIndexes[0]['columns'],
                );
                $this->assertStringEndsWith('notifications_tenant_notifiable_index', $nonPrimaryIndexes[0]['name']);

                $prefix = $connection->getTablePrefix();
                $foreignKeys = $schema->getForeignKeys('notifications');
                $this->assertTrue(array_any(
                    $foreignKeys,
                    static fn (array $foreignKey): bool => $foreignKey['foreign_table'] === $prefix . 'tenants'
                        && $foreignKey['columns'] === ['tenant_id']
                        && $foreignKey['foreign_columns'] === ['id'],
                ));

                $archiveTables = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), 'table');
                $this->assertContains('notifications', $archiveTables);

                try {
                    $connection->table('notifications')->insert([
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => (string) Str::uuid7(),
                        'type' => 'App\Notifications\TestNotification',
                        'notifiable_type' => 'App\Models\User',
                        'notifiable_id' => 1,
                        'data' => '{}',
                        'read_at' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $this->fail("Expected missing tenant FK rejection on [{$driver}].");
                } catch (QueryException) {
                    $this->assertSame(0, $connection->table('notifications')->count());
                }
            } finally {
                $migration->down();
                (new Filesystem)->delete($generated);
            }

            $this->assertFalse($schema->hasTable('notifications'));
        });
    }

    public function testGeneratedNotificationMigrationHonorsGlobalTableOptOut(): void
    {
        $this->withIsolatedTenantSchema(function (string $runConnection): void {
            $connection = $this->app->make(DatabaseManager::class)->connection($runConnection);
            $schema = $connection->getSchemaBuilder();
            $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal('test-global', 'notifications');

            $generated = $this->generateNotificationsMigration();
            /** @var Migration $migration */
            $migration = require $generated;

            try {
                $migration->up();

                $this->assertFalse($schema->hasColumn('notifications', 'tenant_id'));
                $this->assertSame([], $schema->getForeignKeys('notifications'));

                $nonPrimaryIndexes = array_values(array_filter(
                    $schema->getIndexes('notifications'),
                    static fn (array $index): bool => ! $index['primary'],
                ));
                $this->assertCount(1, $nonPrimaryIndexes);
                $this->assertSame(['notifiable_type', 'notifiable_id'], $nonPrimaryIndexes[0]['columns']);
            } finally {
                $migration->down();
                (new Filesystem)->delete($generated);
            }

            $this->assertFalse($schema->hasTable('notifications'));
        });
    }

    /**
     * Generate the notifications migration file and return its path.
     */
    protected function generateNotificationsMigration(): string
    {
        $before = glob(database_path('migrations/*_create_notifications_table.php')) ?: [];
        $this->artisan('make:notifications-table')->assertSuccessful();
        $after = glob(database_path('migrations/*_create_notifications_table.php')) ?: [];
        $created = array_values(array_diff($after, $before));

        $this->assertCount(1, $created);

        return $created[0];
    }
}
