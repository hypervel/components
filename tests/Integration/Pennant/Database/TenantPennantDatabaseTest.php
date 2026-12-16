<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Pennant\Database;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Pennant\Feature;
use Hypervel\Pennant\FeatureManager;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;

use function array_column;
use function array_unique;
use function array_values;
use function bin2hex;
use function dirname;
use function implode;
use function random_bytes;
use function sort;
use function str_repeat;
use function touch;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantPennantDatabaseTest extends TestCase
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
            PennantServiceProvider::class,
        ];
    }

    /**
     * Configure isolated caches for database integration tests.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.cache.store' => 'array',
            'pennant.default' => 'database',
            'pennant.stores.database.cache' => ['store' => 'array', 'ttl' => 300],
        ]);
    }

    public function testDefaultPartitionedDatabaseStoreUsesTenantLayout(): void
    {
        $this->assertMigrationLayout(expectTenantLayout: true, storeToExercise: 'database');
    }

    #[DefineEnvironment('useUnpartitionedDefaultStore')]
    public function testUnpartitionedDefaultDatabaseStoreUsesGlobalLayout(): void
    {
        $this->assertMigrationLayout(expectTenantLayout: false, storeToExercise: 'database');
    }

    #[DefineEnvironment('useRenamedDefaultStoreWithCentralFeaturesStore')]
    public function testRenamedDefaultStoreWithCentralStoreOwningFeaturesBuildsGlobalSchema(): void
    {
        $this->assertMigrationLayout(expectTenantLayout: false, storeToExercise: 'central');
        $this->assertTrue($this->app->make(TenantTablePolicyRegistrar::class)->declaresGlobal('features'));
    }

    #[DefineEnvironment('useRenamedDefaultStoreWithExternalGlobalFeaturesStore')]
    public function testRenamedDefaultStoreWithExternalGlobalStoreKeepsLocalMigrationTenantAware(): void
    {
        $this->assertMigrationLayout(expectTenantLayout: true, storeToExercise: null);
    }

    public function testExternalMigrationTargetBuildsGlobalSchemaWithoutTenantsTable(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $config = $this->app->make(ConfigRepository::class);

        $this->withIsolatedTenantSchema(function () use ($database, $config): void {
            $config->set([
                'database.connections.external_pennant_target' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'prefix' => '',
                ],
                'pennant.stores.database' => [
                    'driver' => 'database',
                    'connection' => 'external_pennant_target',
                    'table' => 'external_flags',
                    'partitioned' => false,
                ],
                'pennant.stores.external_features' => [
                    'driver' => 'database',
                    'connection' => 'external_pennant_target',
                    'table' => 'features',
                    'partitioned' => false,
                ],
            ]);

            $this->app->make(FeatureManager::class)->forgetDrivers();

            $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';
            $this->assertSame('external_pennant_target', $migration->getConnection());

            try {
                $database->usingConnection($migration->getConnection(), static fn () => $migration->up());

                $externalSchema = $database->connection('external_pennant_target')->getSchemaBuilder();
                $this->assertTrue($externalSchema->hasTable('features'));
                $this->assertFalse($externalSchema->hasColumn('features', 'tenant_id'));

                Feature::store('external_features')->for('user-1')->activate('external-flag', 'external-value');
                Feature::store('external_features')->flushCache();
                $this->assertSame('external-value', Feature::store('external_features')->for('user-1')->value('external-flag'));
            } finally {
                $database->usingConnection($migration->getConnection(), static fn () => $migration->down());
                $database->purge('external_pennant_target');
            }
        }, 'pn_');
    }

    public function testRenamedDefaultStoreWithGlobalAliasOnMigrationTargetBuildsGlobalSchema(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $config = $this->app->make(ConfigRepository::class);
        $defaultDriver = $database->connection()->getDriverName();
        $tempDir = null;
        $sourceConnection = null;

        if ($defaultDriver === 'sqlite') {
            // Separate SQLite :memory: connection names do not share storage; use a shared file for the alias pair.
            $tempDir = ParallelTesting::tempDir('PennantMigrationAlias-' . Str::uuid7());
            $this->app->make('files')->ensureDirectoryExists($tempDir);
            $sqliteFile = $tempDir . '/shared.sqlite';
            touch($sqliteFile);
            $sourceConnection = 'pennant_alias_file_source';
            $config->set("database.connections.{$sourceConnection}", [
                'driver' => 'sqlite',
                'database' => $sqliteFile,
                'prefix' => '',
            ]);
        }

        try {
            $this->withIsolatedTenantSchema(function (string $runConnection, string $driver) use ($database, $config): void {
                $aliasConnection = "pennant_alias_{$driver}_" . bin2hex(random_bytes(4));
                $config->set([
                    "database.connections.{$aliasConnection}" => $config->array("database.connections.{$runConnection}"),
                    'pennant.stores.database.table' => 'tenant_flags',
                    'pennant.stores.alias_global' => [
                        'driver' => 'database',
                        'connection' => $aliasConnection,
                        'table' => 'features',
                        'partitioned' => false,
                    ],
                ]);

                $registrar = new TenantTablePolicyRegistrar($config);
                $registrar->registerGlobal('test-core', 'tenant_purge_records');
                $this->app->instance(TenantTablePolicyRegistrar::class, $registrar);
                $this->app->make(TenancyIntegration::class)->initialize();
                $this->app->make(FeatureManager::class)->forgetDrivers();

                $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';

                if ($driver !== 'sqlite') {
                    // On MySQL/MariaDB/PostgreSQL, an ambiguous same-endpoint alias fails closed until declared global.
                    try {
                        $migration->up();
                        $this->fail('Expected MisconfigurationException for ambiguous same-endpoint global alias.');
                    } catch (MisconfigurationException $exception) {
                        $this->assertStringContainsString('tenancy.schema.global_tables', $exception->getMessage());
                    }

                    $config->set('tenancy.schema.global_tables', ['features']);
                }

                // Cold pretend resolves the global layout from config without live identity queries.
                $pretendQueries = $database->connection($runConnection)->pretend(static fn () => $migration->up());
                $ddlSql = implode("\n", array_column($pretendQueries, 'query'));
                $this->assertStringContainsString('features', $ddlSql);
                $this->assertStringNotContainsString('tenant_id', $ddlSql);
                $this->assertFalse(Schema::hasTable('features'));

                try {
                    $migration->up();

                    $this->assertTrue(Schema::hasTable('features'));
                    $this->assertFalse(Schema::hasColumn('features', 'tenant_id'));

                    Feature::store('alias_global')->for('user-1')->activate('alias-flag', 'global-alias-value');
                    Feature::store('alias_global')->flushCache();
                    $this->assertSame('global-alias-value', Feature::store('alias_global')->for('user-1')->value('alias-flag'));
                } finally {
                    $config->set('tenancy.schema.global_tables', []);
                    $migration->down();
                    $database->purge($aliasConnection);
                }
            }, 'pn_', $sourceConnection);
        } finally {
            if ($sourceConnection !== null) {
                $database->purge($sourceConnection);
            }
            if ($tempDir !== null) {
                $this->app->make('files')->deleteDirectory($tempDir);
            }
        }
    }

    public function testContradictoryGlobalTableDeclarationIsRejectedForPartitionedStore(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set([
            'pennant.stores.database.table' => 'features',
            'pennant.stores.database.partitioned' => true,
            'tenancy.schema.global_tables' => ['features'],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('cannot also be declared in tenancy.schema.global_tables');

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    protected function useUnpartitionedDefaultStore(Application $app): void
    {
        $app->make('config')->set('pennant.stores.database.partitioned', false);
    }

    protected function useRenamedDefaultStoreWithCentralFeaturesStore(Application $app): void
    {
        $app->make('config')->set([
            'pennant.stores.database.table' => 'tenant_flags',
            'pennant.stores.central' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'features',
                'partitioned' => false,
            ],
        ]);
    }

    protected function useRenamedDefaultStoreWithExternalGlobalFeaturesStore(Application $app): void
    {
        $app->make('config')->set([
            'database.connections.external_pennant_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'pennant.stores.database.table' => 'tenant_flags',
            'pennant.stores.external_global' => [
                'driver' => 'database',
                'connection' => 'external_pennant_sqlite',
                'table' => 'features',
                'partitioned' => false,
            ],
        ]);
    }

    private function assertMigrationLayout(bool $expectTenantLayout, ?string $storeToExercise): void
    {
        $this->withIsolatedTenantSchema(function () use ($expectTenantLayout, $storeToExercise): void {
            $this->app->make(FeatureManager::class)->forgetDrivers();

            $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';

            try {
                $migration->up();

                $this->assertTrue(Schema::hasTable('features'));
                $this->assertSame($expectTenantLayout, Schema::hasColumn('features', 'tenant_id'));

                $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');

                if ($expectTenantLayout) {
                    $this->assertArrayHasKey('features', $nodes);
                } else {
                    $this->assertArrayNotHasKey('features', $nodes);
                }

                if ($storeToExercise !== null) {
                    if ($expectTenantLayout) {
                        $tenant = Tenant::factory()->create(['slug' => 'pennant-' . bin2hex(random_bytes(3))]);
                        $this->app->make(TenancyManager::class)->forTenant($tenant, function () use ($storeToExercise): void {
                            Feature::store($storeToExercise)->for('user-1')->activate('layout-check', 'tenant-value');
                            Feature::store($storeToExercise)->flushCache();
                            $this->assertSame('tenant-value', Feature::store($storeToExercise)->for('user-1')->value('layout-check'));
                        });
                    } else {
                        Feature::store($storeToExercise)->for('user-1')->activate('layout-check', 'global-value');
                        Feature::store($storeToExercise)->flushCache();
                        $this->assertSame('global-value', Feature::store($storeToExercise)->for('user-1')->value('layout-check'));
                    }
                }
            } finally {
                $migration->down();
            }
        }, 'pn_');
    }

    public function testBinaryIdentifiersPreserveCaseAccentsSpacesMaxMultibyteAndRawBytesAcrossTenants(): void
    {
        $this->withIsolatedTenantSchema(function (): void {
            $migration = require dirname(__DIR__, 4) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php';

            try {
                $migration->up();

                $tenancy = $this->app->make(TenancyManager::class);
                $this->app->make(FeatureManager::class)->forgetDrivers();

                $first = Tenant::factory()->create(['slug' => 'alpha-' . bin2hex(random_bytes(3))]);
                $second = Tenant::factory()->create(['slug' => 'beta-' . bin2hex(random_bytes(3))]);

                // Maximal 4-byte UTF-8 string (Builder::$defaultStringLength * 4 bytes) verifies MySQL/MariaDB index width.
                // Vary one identifier at a time for case, accents, spaces, and NUL bytes so the other column cannot hide a collision.
                $maxMultibyte = str_repeat('😀', SchemaBuilder::$defaultStringLength);
                $cases = [
                    ['Flag', 'fixed-scope', 'name-upper'],
                    ['flag', 'fixed-scope', 'name-lower'],
                    ['cafe', 'fixed-scope', 'name-ascii'],
                    ['café', 'fixed-scope', 'name-accented'],
                    ['flag ', 'fixed-scope', 'name-trailing-space'],
                    ["feat\0one", 'fixed-scope', 'name-nul-one'],
                    ["feat\0two", 'fixed-scope', 'name-nul-two'],
                    ['fixed-flag', 'Scope', 'scope-upper'],
                    ['fixed-flag', 'scope', 'scope-lower'],
                    ['fixed-flag', 'resume', 'scope-ascii'],
                    ['fixed-flag', 'résumé', 'scope-accented'],
                    ['fixed-flag', 'scope ', 'scope-trailing-space'],
                    ['fixed-flag', "scope\0one", 'scope-nul-one'],
                    ['fixed-flag', "scope\0two", 'scope-nul-two'],
                    [$maxMultibyte, $maxMultibyte, 'max-multibyte'],
                    ["\x80\xff\x00bin", "\xfe\x00\x81scope", 'raw-non-utf8'],
                ];

                // Write every distinct identifier pair under Tenant A and colliding pairs under Tenant B.
                $tenancy->forTenant($first, function () use ($cases): void {
                    foreach ($cases as [$name, $scope, $expected]) {
                        Feature::for($scope)->activate($name, $expected);
                    }

                    // Exercise setAll() with binary names/scopes, then purge those temporary entries.
                    Feature::for("batch\0scope")->activate(["batch\0one", "batch\0two"], 'batch-val');
                    Feature::flushCache();
                    $this->assertSame(
                        ["batch\0one" => 'batch-val', "batch\0two" => 'batch-val'],
                        Feature::for("batch\0scope")->values(["batch\0one", "batch\0two"]),
                    );
                    Feature::purge(["batch\0one", "batch\0two"]);

                    // Verify setForAllScopes(), stored(), forget(), and purge() against real binary columns.
                    Feature::for("temp\0scope")->activate("temp\0name", 'before');
                    Feature::activateForEveryone("temp\0name", 'updated');
                    Feature::flushCache();

                    $this->assertSame('updated', Feature::for("temp\0scope")->value("temp\0name"));

                    $storedNames = Feature::stored();
                    $this->assertContains("temp\0name", $storedNames);
                    $this->assertContains("\x80\xff\x00bin", $storedNames);

                    Feature::for("temp\0scope")->forget("temp\0name");
                    Feature::flushCache();
                    $this->assertFalse(Feature::for("temp\0scope")->active("temp\0name"));

                    Feature::for("purge\0scope")->activate("purge\0name", 'gone');
                    Feature::purge(["purge\0name"]);
                    Feature::flushCache();
                    $this->assertNotContains("purge\0name", Feature::stored());

                    // Verify every binary case reads back with exact byte identity.
                    foreach ($cases as [$name, $scope, $expected]) {
                        $this->assertSame($expected, Feature::for($scope)->value($name), "Failed reading binary case [{$expected}]");
                    }

                    $expectedStored = array_values(array_unique(array_column($cases, 0)));
                    $actualStored = Feature::stored();
                    sort($expectedStored, SORT_STRING);
                    sort($actualStored, SORT_STRING);
                    $this->assertSame($expectedStored, $actualStored);
                });

                $tenancy->forTenant($second, function (): void {
                    Feature::for('fixed-scope')->activate('flag', 'other-tenant-flag');
                    Feature::for("\xfe\x00\x81scope")->activate("\x80\xff\x00bin", 'other-tenant-binary');
                    Feature::flushCache();

                    $this->assertSame('other-tenant-flag', Feature::for('fixed-scope')->value('flag'));
                    $this->assertSame('other-tenant-binary', Feature::for("\xfe\x00\x81scope")->value("\x80\xff\x00bin"));
                });

                // Tenant B's colliding writes did not affect Tenant A's values.
                $tenancy->forTenant($first, function (): void {
                    Feature::flushCache();
                    $this->assertSame('name-lower', Feature::for('fixed-scope')->value('flag'));
                    $this->assertSame('raw-non-utf8', Feature::for("\xfe\x00\x81scope")->value("\x80\xff\x00bin"));
                });
            } finally {
                $migration->down();
            }
        }, 'pn_');
    }
}
