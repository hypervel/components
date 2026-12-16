<?php

declare(strict_types=1);

namespace Hypervel\Tests\Pennant\Tenancy;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Pennant\Contracts\CanListStoredFeatures;
use Hypervel\Pennant\Contracts\Driver;
use Hypervel\Pennant\Drivers\DatabaseDriver;
use Hypervel\Pennant\Drivers\StoredValueCache;
use Hypervel\Pennant\Exceptions\FeaturePartitionNotResolved;
use Hypervel\Pennant\Feature;
use Hypervel\Pennant\FeatureManager;
use Hypervel\Pennant\FeaturePartition;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Pennant\PennantState;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use Hypervel\Tests\Tenancy\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function dirname;
use function json_encode;
use function str_repeat;
use function touch;

#[WithConfig('database.default', 'testing')]
class PennantIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use RunsTenantDataOperations;
    use VerifiesDoubles;

    /**
     * Register Pennant before an intermediate write-guard provider and Tenancy by default,
     * or Tenancy before Pennant when requested by the data provider.
     */
    protected function getPackageProviders(Application $app): array
    {
        $pennantFirst = (bool) ($this->providedData()[0] ?? true);

        return $pennantFirst
            ? [
                DomainParserServiceProvider::class,
                PennantServiceProvider::class,
                IntermediatePennantGuardProvider::class,
                TenancyServiceProvider::class,
                LateRegisterPennantConsumerProvider::class,
            ]
            : [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                PennantServiceProvider::class,
                IntermediatePennantGuardProvider::class,
                LateRegisterPennantConsumerProvider::class,
            ];
    }

    /**
     * Configure tenant, alias, external, and global Pennant stores.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'cache.stores.pennant-primary' => ['driver' => 'array'],
            'cache.stores.pennant-alias' => ['driver' => 'array'],
            'database.connections.other_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'pennant.default' => 'database',
            'pennant.stores' => [
                'array' => [
                    'driver' => 'array',
                ],
                'database' => [
                    'driver' => 'database',
                    'connection' => null,
                    'table' => 'features',
                    'cache' => ['store' => 'pennant-primary', 'ttl' => 300],
                ],
                'database_secondary' => [
                    'driver' => 'database',
                    'connection' => null,
                    'table' => 'features',
                ],
                'global' => [
                    'driver' => 'database',
                    'connection' => null,
                    'table' => 'global_features',
                    'partitioned' => false,
                ],
                'external_global' => [
                    'driver' => 'database',
                    'connection' => 'other_sqlite',
                    'table' => 'features',
                    'partitioned' => false,
                ],
            ],
        ]);
    }

    /**
     * Prepare the stock conditional tenant features table and the separate global features table.
     */
    protected function setUpInCoroutine(): void
    {
        IntermediatePennantGuardProvider::$blockStore = null;

        (require dirname(__DIR__, 3) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php')->up();

        Schema::create('global_features', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('scope');
            $table->text('value');
            $table->timestamps();
            $table->unique(['name', 'scope']);
        });
    }

    #[DataProvider('providerOrderProvider')]
    public function testProviderOrderPreservesEarlyWriteGuardAndScopesTenantVsGlobalStores(bool $pennantFirst): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);

        Feature::define('billing-v2', static fn (mixed $scope): bool => $scope === 'user-1');
        Feature::store('global')->define('maintenance-banner', static fn (): string => 'global-default');

        // Central reads on a partitioned store fail closed (including stored()), while defined() works.
        $this->assertSame(['billing-v2'], Feature::defined());

        try {
            Feature::for('user-1')->active('billing-v2');
            $this->fail('Expected FeaturePartitionNotResolved on central partitioned read.');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        try {
            Feature::stored();
            $this->fail('Expected FeaturePartitionNotResolved on central stored() call.');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            Feature::store('database'),
            $this->app->make('late.register.pennant.consumer.store'),
        );

        // App write guard independently blocks writes in both provider registration orders.
        IntermediatePennantGuardProvider::$blockStore = 'database';
        try {
            $tenancy->forTenant($first, function (): void {
                try {
                    Feature::for('user-order-check')->value('billing-v2');
                    $this->fail('Expected app write guard to block first-time resolution in both provider orders.');
                } catch (AppPennantGuardBlockedException $exception) {
                    $this->assertSame('App write guard blocked store [database].', $exception->getMessage());
                }
            });
        } finally {
            IntermediatePennantGuardProvider::$blockStore = null;
        }

        // Tenant A and Tenant B store independent UUID-keyed rows for the same subject scope.
        $tenancy->forTenant($first, function (): void {
            $this->assertTrue(Feature::for('user-1')->active('billing-v2'));
            Feature::for('user-1')->deactivate('billing-v2');
            $this->assertFalse(Feature::for('user-1')->active('billing-v2'));
            $this->assertSame(['billing-v2'], Feature::stored());
        });

        $tenancy->forTenant($second, function (): void {
            $this->assertTrue(Feature::for('user-1')->active('billing-v2'));
            $this->assertSame(['billing-v2'], Feature::stored());
        });

        $rows = DB::table('features')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertTrue(Str::isUuid((string) $row->id));
        }

        // Explicitly unpartitioned store works centrally without a tenant and keeps incrementing integer IDs.
        $this->assertSame('global-default', Feature::store('global')->for('user-1')->value('maintenance-banner'));
        $globalRow = DB::table('global_features')->first();
        $this->assertIsInt($globalRow->id);

        // Built-in array store isolates tenants from each other and fails closed centrally.
        $tenancy->forTenant($first, static fn () => Feature::store('array')->for('user-1')->activate('in-memory', 'first-value'));
        $tenancy->forTenant($second, static fn () => Feature::store('array')->for('user-1')->activate('in-memory', 'second-value'));
        $tenancy->forTenant($first, fn () => $this->assertSame('first-value', Feature::store('array')->for('user-1')->value('in-memory')));
        $tenancy->forTenant($second, fn () => $this->assertSame('second-value', Feature::store('array')->for('user-1')->value('in-memory')));

        try {
            Feature::store('array')->for('user-1')->active('in-memory');
            $this->fail('Expected FeaturePartitionNotResolved on central built-in array store read.');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        try {
            Feature::store('array')->stored();
            $this->fail('Expected FeaturePartitionNotResolved on central built-in array store stored().');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        // TenantTablePolicyRegistrar deduplicates partitioned stores on 'features' and registers 'global_features' as global.
        $policies = $this->app->make(TenantTablePolicyRegistrar::class);
        $this->assertArrayHasKey('features', $policies->policies());
        $this->assertTrue($policies->declaresGlobal('global_features'));
        $this->assertFalse($policies->declaresGlobal('features'));
        $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');
        $this->assertArrayHasKey('features', $nodes);
        $this->assertArrayNotHasKey('global_features', $nodes);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providerOrderProvider(): iterable
    {
        yield 'pennant before intermediate guard and tenancy' => [true];
        yield 'tenancy before pennant and intermediate guard' => [false];
    }

    public function testComposedWriteGuardsIndependentlyBlockWritesIncludingFirstTimeResolution(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);

        Feature::define('existing-flag', static fn (): string => 'stored-before-freeze');
        Feature::define('lazy-flag', static fn (): string => 'never-written');

        $tenancy->forTenant($tenant, function (): void {
            $this->assertSame('stored-before-freeze', Feature::for('user-1')->value('existing-flag'));
        });

        // App write guard independently refuses writes while the tenant is active.
        IntermediatePennantGuardProvider::$blockStore = 'database';
        $tenancy->forTenant($tenant, function (): void {
            try {
                Feature::for('user-2')->value('lazy-flag');
                $this->fail('Expected app write guard to block first-time resolution.');
            } catch (AppPennantGuardBlockedException $exception) {
                $this->assertSame('App write guard blocked store [database].', $exception->getMessage());
            }
        });
        IntermediatePennantGuardProvider::$blockStore = null;

        // Archived tenant blocks every write (including first-time resolution of a known feature)
        // while allowing cached/stored read hits and unknown feature reads.
        DB::table('tenants')->where('id', $tenant->id)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => now(),
        ]);
        $archived = Tenant::query()->findOrFail($tenant->id);

        $tenancy->forTenant($archived, function (): void {
            Feature::flushCache();
            $this->assertSame('stored-before-freeze', Feature::for('user-1')->value('existing-flag'));
            $this->assertFalse(Feature::for('user-1')->active('unknown-flag'));

            $writes = [
                'first-time resolution' => static fn () => Feature::for('user-1')->value('lazy-flag'),
                'activate' => static fn () => Feature::for('user-1')->activate('existing-flag'),
                'activateMany' => static fn () => Feature::for('user-1')->activate(['existing-flag' => 'x']),
                'activateForEveryone' => static fn () => Feature::activateForEveryone('existing-flag'),
                'forget' => static fn () => Feature::for('user-1')->forget('existing-flag'),
                'purge' => static fn () => Feature::purge(['existing-flag']),
            ];

            foreach ($writes as $label => $write) {
                try {
                    $write();
                    $this->fail("Expected TenantArchivedException for [{$label}].");
                } catch (TenantArchivedException) {
                    $this->addToAssertionCount(1);
                }
            }
        });

        // Provisioning import shell also blocks writes.
        $shell = Tenant::factory()->create(['slug' => 'shell', 'status' => TenantStatus::Provisioning]);
        DB::table('tenants')->where('id', $shell->id)->update([
            'imported_manifest_hash' => str_repeat('b', 64),
        ]);
        $shell = Tenant::query()->findOrFail($shell->id);

        $tenancy->forTenant($shell, function (): void {
            $this->expectException(TenantLifecycleException::class);
            Feature::for('user-1')->value('lazy-flag');
        });
    }

    public function testCustomDriversRequireExplicitBooleanPartitioningFlag(): void
    {
        $manager = $this->app->make(FeatureManager::class);
        $receivedArgs = [];

        $manager->extend('custom-driver', function (Application $app, array $config) use (&$receivedArgs): Driver {
            $receivedArgs = [$app, $config];

            return new CustomMemoryPennantDriver;
        });

        config([
            'pennant.stores.custom_missing' => ['driver' => 'custom-driver'],
            'pennant.stores.custom_non_bool' => ['driver' => 'custom-driver', 'partitioned' => 'yes'],
            'pennant.stores.custom_partitioned' => ['driver' => 'custom-driver', 'partitioned' => true],
            'pennant.stores.custom_global' => ['driver' => 'custom-driver', 'partitioned' => false],
        ]);

        // Both booted initialize() and lazy resolve() reject omitted or non-boolean 'partitioned'.
        try {
            $manager->store('custom_missing');
            $this->fail('Expected MisconfigurationException for custom store missing partitioned flag.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('must explicitly set [partitioned]', $exception->getMessage());
        }

        try {
            $manager->store('custom_non_bool');
            $this->fail('Expected MisconfigurationException for custom store with non-bool partitioned flag.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('must explicitly set [partitioned]', $exception->getMessage());
        }

        try {
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->fail('Expected initialize() to reject custom store missing partitioned flag.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('custom_missing', $exception->getMessage());
        }

        // Explicit boolean flags succeed and preserve Laravel's ($app, $config) creator signature.
        $partitioned = $manager->store('custom_partitioned');
        $this->assertSame($this->app, $receivedArgs[0]);
        $this->assertTrue($receivedArgs[1]['partitioned']);

        // Partitioned custom store's Decorator::stored() fails closed centrally without a tenant.
        try {
            $partitioned->stored();
            $this->fail('Expected FeaturePartitionNotResolved for partitioned custom store stored().');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        // Unpartitioned custom store works centrally without a tenant.
        $this->assertSame(['custom-stored'], $manager->store('custom_global')->stored());

        // Overriding built-in 'database' driver via extend('database', ...) also requires explicit boolean partitioned.
        $manager->extend('database', fn (): Driver => new CustomMemoryPennantDriver);
        $manager->forgetDriver('database');
        config(['pennant.stores.database_override' => ['driver' => 'database']]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must explicitly set [partitioned]');
        $manager->store('database_override');
    }

    #[DataProvider('tenantCacheDriverConfigProvider')]
    public function testRejectsTenantCacheDriverForBothPartitionedAndGlobalDatabaseStores(
        bool $partitioned,
        array $cacheConfig,
        string $pennantCacheStore,
    ): void {
        config([
            'cache.default' => $cacheConfig['default'],
            'cache.stores' => $cacheConfig['stores'],
            'pennant.stores' => [
                'checked' => [
                    'driver' => 'database',
                    'table' => $partitioned ? 'features' : 'global_features',
                    'partitioned' => $partitioned,
                    'cache' => ['store' => $pennantCacheStore, 'ttl' => 60],
                ],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[tenant] cache driver');

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * @return iterable<string, array{bool, array{default: string, stores: array<string, mixed>}, string}>
     */
    public static function tenantCacheDriverConfigProvider(): iterable
    {
        $stores = [
            'array' => ['driver' => 'array'],
            'tenant' => ['driver' => 'tenant', 'store' => 'array'],
            'failover_tenant' => ['driver' => 'failover', 'stores' => ['tenant', 'array']],
            'stack_tenant' => ['driver' => 'stack', 'stores' => ['array', 'tenant']],
        ];

        yield 'partitioned direct tenant store' => [true, ['default' => 'array', 'stores' => $stores], 'tenant'];
        yield 'global direct tenant store' => [false, ['default' => 'array', 'stores' => $stores], 'tenant'];
        yield 'partitioned failover wrapping tenant' => [true, ['default' => 'array', 'stores' => $stores], 'failover_tenant'];
        yield 'global stack wrapping tenant' => [false, ['default' => 'array', 'stores' => $stores], 'stack_tenant'];
    }

    public function testRejectsConflictingTableLayoutsInvalidPartitionFlagExternalPartitionedStoreAndReadConnections(): void
    {
        // Conflicting partitioned and unpartitioned stores on the same table fail.
        config([
            'pennant.stores' => [
                'part' => ['driver' => 'database', 'table' => 'conflict_features', 'partitioned' => true],
                'glob' => ['driver' => 'database', 'table' => 'conflict_features', 'partitioned' => false],
            ],
        ]);
        try {
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->fail('Expected MisconfigurationException for conflicting partitioned/unpartitioned table.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
        }

        // Non-boolean partitioned flag on a database store fails consistently in both initialize() and store().
        config([
            'pennant.stores' => [
                'bad_flag' => ['driver' => 'database', 'table' => 'features', 'partitioned' => 'yes'],
            ],
        ]);
        try {
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->fail('Expected InvalidArgumentException for non-boolean partitioned flag in initialize().');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('must be a boolean', $exception->getMessage());
        }

        try {
            Feature::store('bad_flag');
            $this->fail('Expected InvalidArgumentException for non-boolean partitioned flag in store().');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('must be a boolean', $exception->getMessage());
        }

        // Partitioned store pointing to a separate database connection fails fast at initialize().
        config([
            'pennant.stores' => [
                'remote' => ['driver' => 'database', 'connection' => 'other_sqlite', 'table' => 'features', 'partitioned' => true],
            ],
        ]);
        try {
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->fail('Expected MisconfigurationException for external partitioned store.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('does not share the tenant database', $exception->getMessage());
        }

        // Read replica connection suffix is rejected.
        config([
            'pennant.stores' => [
                'replica' => ['driver' => 'database', 'connection' => 'testing::read', 'table' => 'features'],
            ],
        ]);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('cannot use read connection');
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    public function testPooledTenantConnectionRoutesMigrationLayoutToConfiguredDirectTarget(): void
    {
        config([
            'database.default' => 'pgsql-pooled',
            'database.connections.pgsql-pooled' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 6432,
                'database' => 'app',
                'prefix' => '',
                'migrations_connection' => 'pgsql',
            ],
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'app',
                'prefix' => '',
            ],
            'database.connections.other_pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'analytics',
                'prefix' => '',
            ],
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => null, 'table' => 'features'],
            ],
        ]);

        $integration = $this->app->make(TenancyIntegration::class);

        // Migrator routes pgsql-pooled (port 6432) migrations to direct pgsql (port 5432),
        // so migration layout and unpartitioned ownership recognize both while partitioned runtime stores stay strict.
        $this->assertTrue($integration->usesTenantTableLayout('features', 'pgsql'));
        $this->assertTrue($integration->resolveStaticTableLayout('features', 'pgsql'));
        $this->assertFalse($integration->usesTenantTableLayout('features', 'other_pgsql'));
        $this->assertFalse($integration->resolveStaticTableLayout('features', 'other_pgsql'));

        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => null, 'table' => 'tenant_flags'],
                'central' => ['driver' => 'database', 'connection' => null, 'table' => 'features', 'partitioned' => false],
            ],
        ]);
        $this->assertFalse($integration->usesTenantTableLayout('features', 'pgsql'));
        $this->assertFalse($integration->resolveStaticTableLayout('features', 'pgsql'));

        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => 'pgsql', 'table' => 'features', 'partitioned' => false],
            ],
        ]);
        $directRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $directRegistrar);
        $integration->initialize();
        $this->assertTrue($directRegistrar->declaresGlobal('features'));
        $this->assertFalse($integration->usesTenantTableLayout('features', 'pgsql'));
        $this->assertFalse($integration->resolveStaticTableLayout('features', 'pgsql'));

        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => null, 'table' => 'features', 'partitioned' => true],
                'direct_global' => ['driver' => 'database', 'connection' => 'pgsql', 'table' => 'features', 'partitioned' => false],
            ],
        ]);
        $mixedRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $mixedRegistrar);

        try {
            $integration->initialize();
            $this->fail('Expected MisconfigurationException for mixed partitioned pooled and global direct stores.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
        }

        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => 'pgsql', 'table' => 'features', 'partitioned' => true],
            ],
        ]);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('does not share the tenant database');
        $integration->initialize();
    }

    public function testFeatureManagerSubclassOverridesAreHonoredByPolicyDiscoveryAndTenantInvalidation(): void
    {
        $tenant = $this->tenant('override-tenant');
        $tenancy = $this->app->make(TenancyManager::class);
        $manager = new OverriddenHookFeatureManager($this->app);
        $integration = $this->app->make(TenancyIntegration::class);

        $this->app->instance(FeatureManager::class, $manager);
        $this->app->instance('pennant', $manager);
        $integration->register($manager);

        Schema::create('overridden_features', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->binary('name', length: 255);
            $table->binary('scope', length: 255);
            $table->text('value');
            $table->timestamps();
            $table->tenantUnique(['name', 'scope']);
        });

        config([
            'pennant.stores' => [
                'overridden' => [
                    'driver' => 'database',
                    'connection' => null,
                    'table' => 'ignored_config_table',
                    'cache' => ['store' => 'pennant-primary', 'ttl' => 300],
                ],
            ],
        ]);

        $freshRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $freshRegistrar);
        $integration->initialize();

        $this->assertArrayHasKey('overridden_features', $freshRegistrar->policies());
        $this->assertArrayNotHasKey('ignored_config_table', $freshRegistrar->policies());

        $tenancy->forTenant($tenant, function () use ($manager): void {
            $manager->store('overridden')->for('user-1')->activate('hook-flag', 'initial');
            $manager->store('overridden')->flushCache();
            $this->assertSame('initial', $manager->store('overridden')->for('user-1')->value('hook-flag'));
        });

        // Mutate the overridden table directly, invalidate via TenancyIntegration, and verify the overridden cache store rotated.
        DB::table('overridden_features')
            ->where('tenant_id', $tenant->id)
            ->update(['value' => json_encode('mutated', JSON_THROW_ON_ERROR)]);

        $integration->invalidateTenantCache($tenant->id);

        $tenancy->forTenant($tenant, function () use ($manager): void {
            $this->assertSame('mutated', $manager->store('overridden')->for('user-1')->value('hook-flag'));
        });

        // When getConfig() flips a raw partitioned => false database store to true, both initialize() and migration layout follow getConfig().
        config([
            'pennant.stores.overridden.partitioned' => false,
        ]);
        $manager->configOverrides['overridden'] = [
            'driver' => 'database',
            'connection' => null,
            'table' => 'ignored_config_table',
            'partitioned' => true,
            'cache' => ['store' => 'pennant-primary', 'ttl' => 300],
        ];
        $this->assertTrue($integration->usesTenantTableLayout('overridden_features', 'testing'));

        // Custom-driver validation in initialize() also honors getConfig() without instantiating the custom creator.
        $customCreatorInvoked = false;
        $manager->extend('hooked-custom', function () use (&$customCreatorInvoked): Driver {
            $customCreatorInvoked = true;

            return new CustomMemoryPennantDriver;
        });
        config([
            'pennant.stores.hooked_custom' => ['driver' => 'hooked-custom'],
        ]);
        $manager->configOverrides['hooked_custom'] = ['driver' => 'hooked-custom', 'partitioned' => false];
        $customRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $customRegistrar);
        $integration->initialize();
        $this->assertFalse($customCreatorInvoked);
        $this->assertArrayHasKey('overridden_features', $customRegistrar->policies());

        // When cacheProfile() overrides the store to a tenant cache driver, initialize() validates the effective profile.
        config([
            'cache.stores.tenant-pennant' => ['driver' => 'tenant', 'store' => 'array'],
        ]);
        $manager->overrideCacheStore = 'tenant-pennant';
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[tenant] cache driver');
        $integration->initialize();
    }

    public function testDatabaseDriverSubclassOverridesConnectionAndZeroArgNewQueryForReadsAndWrites(): void
    {
        $tenant = $this->tenant('driver-subclass');
        $tenancy = $this->app->make(TenancyManager::class);
        $integration = $this->app->make(TenancyIntegration::class);

        $driver = new ForwardingDatabaseDriver(
            $this->app->make('db'),
            null,
            'features',
            static fn (): FeaturePartition => new FeaturePartition('tenant_id', $tenancy->tenantKey() ?? ''),
            null,
            [],
            null,
            $integration,
        );

        $tenancy->forTenant($tenant, function () use ($driver): void {
            $driver->set('forwarded', 'user-1', 'written');
            $this->assertGreaterThan(0, $driver->connectionCalls);
            $this->assertGreaterThan(0, $driver->newQueryCalls);

            $driver->connectionCalls = 0;
            $driver->newQueryCalls = 0;

            $this->assertSame('written', $driver->get('forwarded', 'user-1'));
            $this->assertGreaterThan(0, $driver->connectionCalls);
            $this->assertGreaterThan(0, $driver->newQueryCalls);

            $driver->connectionCalls = 0;
            $driver->newQueryCalls = 0;

            $this->assertSame(['forwarded'], $driver->stored());
            $this->assertGreaterThan(0, $driver->connectionCalls);
            $this->assertGreaterThan(0, $driver->newQueryCalls);

            $driver->connectionCalls = 0;
            $driver->newQueryCalls = 0;

            $driver->delete('forwarded', 'user-1');
            $this->assertGreaterThan(0, $driver->connectionCalls);
            $this->assertGreaterThan(0, $driver->newQueryCalls);
        });
    }

    public function testDeferredAliasConflictsAreBlockedBeforeBootedBeforeInspectionAndAcrossDbUsingConnection(): void
    {
        $tempDir = ParallelTesting::tempDir('PennantLiveResolver-' . Str::uuid7());
        $this->app->make('files')->ensureDirectoryExists($tempDir);
        $sqliteFile = $tempDir . '/shared.sqlite';
        touch($sqliteFile);

        config([
            'database.connections.live_a' => ['driver' => 'sqlite', 'database' => $sqliteFile, 'prefix' => ''],
            'database.connections.live_b' => ['driver' => 'sqlite', 'database' => $sqliteFile, 'prefix' => ''],
            'database.default' => 'live_a',
            'pennant.stores' => [
                'primary' => ['driver' => 'database', 'connection' => 'live_a', 'table' => 'features', 'partitioned' => true],
                'external_global' => ['driver' => 'database', 'connection' => 'other_sqlite', 'table' => 'features', 'partitioned' => false],
            ],
        ]);
        DB::setDefaultConnection('live_a');

        try {
            (require dirname(__DIR__, 3) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php')->up();
            (require dirname(__DIR__, 3) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php')->up();

            config([
                'pennant.stores.alias_global' => [
                    'driver' => 'database',
                    'connection' => 'live_b',
                    'table' => 'features',
                    'partitioned' => false,
                ],
            ]);

            // Contradictory partitioned + global alias layout on 'features' is also rejected by the migration layout check.
            try {
                $this->app->make(TenancyIntegration::class)->usesTenantTableLayout('features', 'live_a');
                $this->fail('Expected MisconfigurationException for contradictory partitioned and global alias stores on features.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
            }

            DB::connection('other_sqlite')->getSchemaBuilder()->create('features', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('scope');
                $table->text('value');
                $table->timestamps();
                $table->unique(['name', 'scope']);
            });

            $tenancy = $this->app->make(TenancyManager::class);
            $first = Tenant::factory()->create(['slug' => 'alias-a']);
            $second = Tenant::factory()->create(['slug' => 'alias-b']);

            // Simulate a provider calling stores during boot() before app->booted() has ever called initialize().
            $uninitializedIntegration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
            $earlyManager = new FeatureManager($this->app);
            $uninitializedIntegration->register($earlyManager);

            $tenancy->forTenant($first, static fn () => $earlyManager->store('primary')->for('user-1')->activate('flag', 'first-row'));
            $tenancy->forTenant($second, static fn () => $earlyManager->store('primary')->for('user-1')->activate('flag', 'second-row'));

            try {
                $earlyManager->store('alias_global')->stored();
                $this->fail('Expected MisconfigurationException when reading partitioned table through an unpartitioned alias before booted().');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
            }

            try {
                $earlyManager->store('alias_global')->purge(null);
                $this->fail('Expected MisconfigurationException when purging partitioned table through an unpartitioned alias before booted().');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
            }

            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $first->id)->count());
            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $second->id)->count());

            // Now run booted initialize(): zero DB queries at boot, deferring alias inspection to first use or resolveForInspection().
            $freshRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
            $this->app->instance(TenantTablePolicyRegistrar::class, $freshRegistrar);
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->app->make(FeatureManager::class)->forgetDrivers();
            $this->assertArrayHasKey('features', $freshRegistrar->policies());

            // Using the conflicting alias after initialize() but before resolveForInspection() also fails closed.
            try {
                Feature::store('alias_global')->purge(null);
                $this->fail('Expected MisconfigurationException when purging partitioned table through an unpartitioned alias.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
            }

            // A null-connection unpartitioned store on another table works, while routing a colliding null-connection
            // unpartitioned store onto live_b via DB::usingConnection() fails closed and preserves both tenants' rows.
            config([
                'pennant.stores.primary.connection' => 'live_b',
                'pennant.stores.null_global' => [
                    'driver' => 'database',
                    'connection' => null,
                    'table' => 'features',
                    'partitioned' => false,
                ],
            ]);
            $this->app->make(FeatureManager::class)->forgetDrivers();

            DB::usingConnection('other_sqlite', function (): void {
                Feature::store('null_global')->for('user-1')->activate('routed-external', 'ok');
                $this->assertSame('ok', Feature::store('null_global')->for('user-1')->value('routed-external'));
            });

            try {
                DB::usingConnection('live_b', static fn () => Feature::store('null_global')->purge(null));
                $this->fail('Expected MisconfigurationException when routing null_global onto live_b alias of partitioned table.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('both partitioned and unpartitioned', $exception->getMessage());
            }

            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $first->id)->count());
            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $second->id)->count());

            // Qualified, aliased, and SQLite case-variant unpartitioned stores also fail closed before reading or purging.
            foreach ([
                'qualified_global' => ['connection' => 'live_a', 'table' => 'main.features', 'message' => 'unqualified table name'],
                'sql_alias_global' => ['connection' => 'live_a', 'table' => 'features as f', 'message' => 'unqualified table name'],
                'case_alias_global' => ['connection' => 'live_b', 'table' => 'FEATURES', 'message' => 'both partitioned and unpartitioned'],
            ] as $badStore => $spec) {
                $guardConfig = [
                    'primary' => ['driver' => 'database', 'connection' => 'live_a', 'table' => 'features', 'partitioned' => true],
                    $badStore => ['driver' => 'database', 'connection' => $spec['connection'], 'table' => $spec['table'], 'partitioned' => false],
                ];
                config(['pennant.stores' => $guardConfig]);
                $isolatedIntegration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
                $isolatedManager = new FeatureManager($this->app);
                $isolatedIntegration->register($isolatedManager);

                foreach (['stored', 'purge'] as $operation) {
                    $caught = null;

                    try {
                        if ($operation === 'stored') {
                            $isolatedManager->store($badStore)->stored();
                        } else {
                            $isolatedManager->store($badStore)->purge(null);
                        }
                    } catch (MisconfigurationException $exception) {
                        $caught = $exception;
                    }

                    $this->assertInstanceOf(MisconfigurationException::class, $caught);
                    $this->assertStringContainsString($spec['message'], $caught->getMessage());
                }
            }

            config([
                'pennant.stores' => [
                    'primary' => ['driver' => 'database', 'connection' => 'live_a', 'table' => 'features', 'partitioned' => true],
                    'external_global' => ['driver' => 'database', 'connection' => 'other_sqlite', 'table' => 'features', 'partitioned' => false],
                    'alias_global' => ['driver' => 'database', 'connection' => 'live_b', 'table' => 'features', 'partitioned' => false],
                ],
            ]);
            $this->app->make(FeatureManager::class)->forgetDrivers();

            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $first->id)->count());
            $this->assertSame(1, DB::connection('live_a')->table('features')->where('tenant_id', $second->id)->count());

            // A genuinely external global store on another database with the same table name stays usable.
            Feature::store('external_global')->for('user-1')->activate('external-flag', 'external-ok');
            $this->assertSame('external-ok', Feature::store('external_global')->for('user-1')->value('external-flag'));

            // Live schema inspection also detects that live_b shares live_a and rejects the conflicting layouts.
            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage('both partitioned and unpartitioned');
            $freshRegistrar->resolveForInspection();
        } finally {
            DB::setDefaultConnection('testing');
            config(['database.default' => 'testing']);
            DB::purge('live_a');
            DB::purge('live_b');
            $this->app->make('files')->deleteDirectory($tempDir);
        }
    }

    public function testSameDatabaseAliasSharesCacheIdentityAndDbUsingConnectionIsProtectedOnTenantStoresOnly(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);

        // Point testing_alias to the exact same SQLite file/handle as testing by using a shared temp SQLite file.
        $tempDir = ParallelTesting::tempDir('PennantAlias-' . Str::uuid7());
        $this->app->make('files')->ensureDirectoryExists($tempDir);
        $sqliteFile = $tempDir . '/shared.sqlite';
        touch($sqliteFile);

        config([
            'database.connections.testing_file_a' => ['driver' => 'sqlite', 'database' => $sqliteFile, 'prefix' => ''],
            'database.connections.testing_file_b' => ['driver' => 'sqlite', 'database' => $sqliteFile, 'prefix' => ''],
            'database.default' => 'testing_file_a',
            'pennant.stores.alias_primary' => [
                'driver' => 'database',
                'connection' => 'testing_file_a',
                'table' => 'features',
                'cache' => ['store' => 'pennant-primary', 'ttl' => 300],
            ],
            'pennant.stores.alias_secondary' => [
                'driver' => 'database',
                'connection' => 'testing_file_b',
                'table' => 'features',
                'cache' => ['store' => 'pennant-alias', 'ttl' => 300],
            ],
        ]);
        DB::setDefaultConnection('testing_file_a');

        try {
            (require dirname(__DIR__, 3) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php')->up();
            (require dirname(__DIR__, 3) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php')->up();

            $fileTenant = Tenant::factory()->create(['slug' => 'file-tenant']);

            $tenancy->forTenant($fileTenant, function (): void {
                // Warm alias_primary's shared cache.
                Feature::store('alias_primary')->for('user-1')->activate('shared-flag', 'v1');
                Feature::store('alias_primary')->flushCache();
                $this->assertSame('v1', Feature::store('alias_primary')->for('user-1')->value('shared-flag'));

                // Write through alias_secondary (same physical DB under a different connection alias).
                Feature::store('alias_secondary')->for('user-1')->activate('shared-flag', 'v2');

                // Clearing alias_primary's coroutine memo proves its shared cache token was rotated by alias_secondary.
                Feature::store('alias_primary')->flushCache();
                $this->assertSame('v2', Feature::store('alias_primary')->for('user-1')->value('shared-flag'));
            });
        } finally {
            DB::setDefaultConnection('testing');
            config(['database.default' => 'testing']);
            DB::purge('testing_file_a');
            DB::purge('testing_file_b');
            $this->app->make('files')->deleteDirectory($tempDir);
        }

        // DB::usingConnection() pointing at an unrelated DB fails closed on partitioned tenant stores...
        $tenancy->forTenant($tenant, function (): void {
            try {
                DB::usingConnection('other_sqlite', static fn () => Feature::store('database')->for('user-1')->active('any'));
                $this->fail('Expected MisconfigurationException when routing partitioned store onto another DB.');
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString('does not share the tenant database', $exception->getMessage());
            }
        });

        // ...while remaining allowed on explicitly unpartitioned global stores.
        DB::connection('other_sqlite')->getSchemaBuilder()->create('global_features', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('scope');
            $table->text('value');
            $table->timestamps();
            $table->unique(['name', 'scope']);
        });
        DB::usingConnection('other_sqlite', function (): void {
            Feature::store('global')->for('user-1')->activate('other-db-flag', 'ok');
            $this->assertSame('ok', Feature::store('global')->for('user-1')->value('other-db-flag'));
        });
    }

    public function testPennantPurgeCommandScopesPartitionedStoreAndAllowsGlobalStoreCentrally(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($first, static fn () => Feature::for('user-1')->activate('beta', true));
        $tenancy->forTenant($second, static fn () => Feature::for('user-1')->activate('beta', true));
        Feature::store('global')->for('user-1')->activate('global-flag', true);

        // Partitioned store fails closed centrally.
        try {
            Artisan::call('pennant:purge', ['features' => ['beta']]);
            $this->fail('Expected pennant:purge to fail closed without a tenant on partitioned store.');
        } catch (FeaturePartitionNotResolved) {
            $this->addToAssertionCount(1);
        }

        // Purging under tenant A leaves tenant B intact.
        $tenancy->forTenant($first, function (): void {
            $this->assertSame(0, Artisan::call('pennant:purge', ['features' => ['beta']]));
        });

        $this->assertSame(0, DB::table('features')->where('tenant_id', $first->id)->count());
        $this->assertSame(1, DB::table('features')->where('tenant_id', $second->id)->count());

        // Global store purges centrally without a tenant.
        $this->assertSame(0, Artisan::call('pennant:purge', ['features' => ['global-flag'], '--store' => 'global']));
        $this->assertSame(0, DB::table('global_features')->count());
    }

    public function testPurgeAndImportInvalidatePennantCachesWithRetryWithoutResolvingUnusedStores(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);

        // Wire one shared cache store (with toggleable failure) before warming any Pennant cache entries.
        $flakyStore = new FlakyPennantCacheStore;
        $cacheManager = $this->app->make('cache');
        $cacheManager->extend('flaky-pennant', static fn (): CacheRepository => new CacheRepository($flakyStore));
        config(['cache.stores.pennant-primary' => ['driver' => 'flaky-pennant']]);
        $cacheManager->purge('pennant-primary');
        $this->app->make(FeatureManager::class)->forgetDrivers();

        // Register an unused custom store whose creator throws if ever resolved.
        $this->app->make(FeatureManager::class)->extend('never-resolve', function (): Driver {
            $this->fail('Unused Pennant store must not be resolved during tenant cache invalidation.');
        });
        config(['pennant.stores.unused_custom' => ['driver' => 'never-resolve', 'partitioned' => true]]);

        $tenancy->forTenant($first, function (): void {
            Feature::store('database')->for('user-1')->activate('rollout', 'before-export');
            Feature::store('database')->flushCache();
            $this->assertSame('before-export', Feature::store('database')->for('user-1')->value('rollout'));
        });

        $tenancy->forTenant($second, function (): void {
            Feature::store('database')->for('user-1')->activate('rollout', 'second-tenant');
            Feature::store('database')->flushCache();
            $this->assertSame('second-tenant', Feature::store('database')->for('user-1')->value('rollout'));
        });

        $this->archiveTenant($first);

        $exportRoot = ParallelTesting::tempDir('PennantExport-' . Str::uuid7());
        config([
            'tenancy.export.disk' => 'tenancy-export',
            'filesystems.disks.tenancy-export' => ['driver' => 'local', 'root' => $exportRoot],
            'queue.connections.tenancy-data' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => 'tenancy-data',
                'retry_after' => 3900,
                'block_for' => null,
                'after_commit' => true,
            ],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);

        try {
            $path = TenantArchivePath::from('pennant/export-' . $first->id);
            $manifest = $this->exportTenant($first, $path);

            $external = Double::for(TenantExternalStatePurger::class)->strict();
            $external->allows('deleteFiles');
            $external->allows('deleteExternalState');
            $this->app->instance(TenantExternalStatePurger::class, $external);

            // Inject a transient cache failure on the first invalidation attempt during purge.
            $flakyStore->failOnce = true;
            $purger = $this->app->make(TenantPurger::class);
            $purgeOperationUuid = (string) Str::uuid7();
            $purger->fenceForDestruction($first, $purgeOperationUuid, true);

            // First delivery fails during cache invalidation (before finalizing purge) so retry runs cleanly.
            try {
                $purger->purge($first->id, $purgeOperationUuid, initial: true);
                $this->fail('Expected transient cache invalidation failure to propagate for retry.');
            } catch (FlakyPennantCacheOutageException $exception) {
                $this->assertSame('Transient Pennant cache outage.', $exception->getMessage());
            }

            // Retry succeeds and clears first tenant's coroutine memo without touching second tenant's memo.
            $this->assertTrue($purger->purge($first->id, $purgeOperationUuid, initial: false)->completed);

            $state = PennantState::current();
            $firstPartitionKey = (new FeaturePartition('tenant_id', $first->id))->key();
            $secondPartitionKey = (new FeaturePartition('tenant_id', $second->id))->key();
            $this->assertArrayNotHasKey($firstPartitionKey, $state->values['testing']['database'] ?? []);
            $this->assertArrayHasKey($secondPartitionKey, $state->values['testing']['database'] ?? []);

            // Prime a deliberately different stale value into the same shared cache backend before import.
            $cacheRepository = $cacheManager->store('pennant-primary');
            $storedValueCache = new StoredValueCache('features', [[$cacheRepository, 300]], $cacheRepository, 300);
            $firstPartition = new FeaturePartition('tenant_id', $first->id);
            [, $tokens] = $storedValueCache->read('testing', $firstPartition, ['rollout' => ['user-1' => true]]);
            $this->assertNotNull($tokens);
            $storedValueCache->publish('testing', $firstPartition, $tokens, [
                'rollout' => ['user-1' => json_encode('stale-before-import', JSON_THROW_ON_ERROR)],
            ]);

            $tenancy->forTenant($first, function (): void {
                Feature::store('database')->flushCache();
                $this->assertSame('stale-before-import', Feature::store('database')->for('user-1')->value('rollout'));
            });

            // Mutate tenant B directly in SQL without invalidation so only a preserved shared cache hit returns 'second-tenant'.
            DB::table('features')
                ->where('tenant_id', $second->id)
                ->update(['value' => json_encode('mutated-in-db', JSON_THROW_ON_ERROR)]);

            // Import restores tenant A and rotates only tenant A's shared cache partition.
            $this->assertTrue($this->importTenant($manifest, $path)->completed);

            $restored = Tenant::query()->findOrFail($first->id);
            $tenancy->forTenant($restored, function (): void {
                Feature::store('database')->flushCache();
                $this->assertSame('before-export', Feature::store('database')->for('user-1')->value('rollout'));
            });

            $tenancy->forTenant($second, function (): void {
                Feature::store('database')->flushCache();
                $this->assertSame('second-tenant', Feature::store('database')->for('user-1')->value('rollout'));
            });
        } finally {
            $this->app->make('files')->deleteDirectory($exportRoot);
        }
    }

    public function testNumericStoreNamesMixedDriverCasingAndDeferredPartitionedAliasLayoutDiscovery(): void
    {
        $integration = $this->app->make(TenancyIntegration::class);
        $manager = $this->app->make(FeatureManager::class);

        // Numeric store names and mixed-case built-in driver names are discovered consistently with runtime dispatch.
        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'table' => 'tenant_flags', 'partitioned' => true],
                '123' => ['driver' => 'Database', 'table' => 'features', 'partitioned' => false],
            ],
        ]);
        $manager->forgetDrivers();

        $this->assertFalse($integration->usesTenantTableLayout('features'));
        $this->assertFalse($integration->resolveStaticTableLayout('features'));

        // Exact custom creator for 'database' still lets 'Database' dispatch to the built-in database driver.
        $manager->extend('database', fn () => new CustomMemoryPennantDriver);
        $this->assertFalse($integration->usesTenantTableLayout('features'));

        // Unrelated broken cache TTL does not break layout inspection or healthy store discovery.
        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'table' => 'features', 'partitioned' => true],
                'broken_other' => ['driver' => 'database', 'table' => 'other_features', 'cache' => ['store' => 'pennant-primary', 'ttl' => 0]],
            ],
        ]);
        $manager = new FeatureManager($this->app);
        $this->app->instance(FeatureManager::class, $manager);
        $integration->register($manager);
        $this->assertTrue($integration->resolveStaticTableLayout('features'));

        // Static layout returns null when a global store on features competes with an unresolved partitioned Postgres alias.
        $pgsqlConfig = [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '5432',
            'database' => 'app_db',
            'username' => 'postgres',
            'password' => '',
            'prefix' => '',
        ];
        config([
            'database.default' => 'pgsql_primary',
            'database.connections.pgsql_primary' => $pgsqlConfig,
            'database.connections.pgsql_alias' => $pgsqlConfig,
            'pennant.stores' => [
                'global_features' => ['driver' => 'database', 'connection' => 'pgsql_primary', 'table' => 'features', 'partitioned' => false],
                'alias_partitioned' => ['driver' => 'database', 'connection' => 'pgsql_alias', 'table' => 'features', 'partitioned' => true],
            ],
        ]);
        $manager->forgetDrivers();

        $this->assertNull($integration->resolveStaticTableLayout('features', 'pgsql_primary'));

        // Moving the alias to another host resolves the conflict statically back to global (false).
        config(['database.connections.pgsql_alias.host' => 'other.internal']);
        $this->assertFalse($integration->resolveStaticTableLayout('features', 'pgsql_primary'));
    }

    public function testTableNamingAndDriverCaseCollisionRulesPreservePostgresExactAndRejectQualifiedSingleStore(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);

        // Single-store schema-qualified, aliased, empty, and NUL table names fail closed at boot, migration, and runtime.
        foreach (['main.features', 'main.global_features', 'features as f', '', "features\0"] as $invalidTable) {
            config([
                'pennant.stores' => [
                    'database' => ['driver' => 'database', 'table' => $invalidTable, 'partitioned' => false],
                ],
            ]);

            $integration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
            $this->app->instance(TenantTablePolicyRegistrar::class, new TenantTablePolicyRegistrar($this->app->make('config')));

            $initException = null;

            try {
                $integration->initialize();
            } catch (MisconfigurationException $exception) {
                $initException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $initException);
            $this->assertStringContainsString('unqualified table name', $initException->getMessage());

            $migrationException = null;

            try {
                $integration->usesTenantTableLayout('features');
            } catch (MisconfigurationException $exception) {
                $migrationException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $migrationException);
            $this->assertNull($integration->resolveStaticTableLayout('features'));
        }

        // Ordinary spaces in unqualified table names stay valid.
        config([
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'table' => 'tenant features', 'partitioned' => true],
            ],
        ]);
        $spaceRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $spaceRegistrar);
        $spaceIntegration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
        $spaceIntegration->initialize();
        $this->assertArrayHasKey('tenant features', $spaceRegistrar->policies());
        $this->assertTrue($spaceIntegration->usesTenantTableLayout('tenant features'));
        $this->assertTrue($spaceIntegration->resolveStaticTableLayout('tenant features'));

        // On SQLite/MySQL (including when a MySQL URL overrides a raw pgsql driver), a global store or global_tables
        // entry differing only by case from the stock migration target is rejected live and unknown offline.
        foreach ([
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'app_db', 'prefix' => ''],
            'pgsql_overridden_by_mysql_url' => ['driver' => 'pgsql', 'url' => 'mysql://root@127.0.0.1:3306/app_db', 'prefix' => ''],
        ] as $connectionName => $connectionConfig) {
            config([
                'database.default' => $connectionName,
                "database.connections.{$connectionName}" => $connectionConfig,
                'tenancy.schema.global_tables' => [],
                'pennant.stores' => [
                    'central' => ['driver' => 'database', 'table' => 'FEATURES', 'partitioned' => false],
                ],
            ]);

            $integration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
            $this->app->instance(TenantTablePolicyRegistrar::class, new TenantTablePolicyRegistrar($this->app->make('config')));
            $this->assertNull($integration->resolveStaticTableLayout('features', $connectionName));

            $caseMigrationException = null;

            try {
                $integration->usesTenantTableLayout('features', $connectionName);
            } catch (MisconfigurationException $exception) {
                $caseMigrationException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $caseMigrationException);
            $this->assertStringContainsString('differing only by case', $caseMigrationException->getMessage());

            // An explicit tenancy.schema.global_tables entry differing only by case also conflicts on non-PostgreSQL drivers.
            config([
                'tenancy.schema.global_tables' => ['FEATURES'],
                'pennant.stores' => [
                    'primary' => ['driver' => 'database', 'table' => 'features', 'partitioned' => true],
                ],
            ]);
            $this->assertNull($integration->resolveStaticTableLayout('features', $connectionName));

            $globalTableMigrationException = null;

            try {
                $integration->usesTenantTableLayout('features', $connectionName);
            } catch (MisconfigurationException $exception) {
                $globalTableMigrationException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $globalTableMigrationException);
            $this->assertStringContainsString('differing only by case', $globalTableMigrationException->getMessage());

            $globalTableInitException = null;

            try {
                $integration->initialize();
            } catch (MisconfigurationException $exception) {
                $globalTableInitException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $globalTableInitException);
            $this->assertStringContainsString('conflicts with global table [FEATURES] differing only by case', $globalTableInitException->getMessage());

            // Same-mode duplicate spellings differing only by case on the tenant DB are also rejected.
            config([
                'tenancy.schema.global_tables' => [],
                'pennant.stores' => [
                    'primary' => ['driver' => 'database', 'table' => 'features', 'partitioned' => true],
                    'duplicate_case' => ['driver' => 'database', 'table' => 'FEATURES', 'partitioned' => true],
                ],
            ]);

            $duplicateCaseException = null;

            try {
                $integration->initialize();
            } catch (MisconfigurationException $exception) {
                $duplicateCaseException = $exception;
            }

            $this->assertInstanceOf(MisconfigurationException::class, $duplicateCaseException);
            $this->assertStringContainsString('differ only by case', $duplicateCaseException->getMessage());
        }

        // On PostgreSQL (including a URL-only connection with no raw driver key), quoted identifiers are case-sensitive:
        // a global FEATURES store and global_tables entry leave the stock features migration in tenant layout.
        config([
            'database.default' => 'pgsql_exact',
            'database.connections.pgsql_exact' => [
                'url' => 'pgsql://postgres@127.0.0.1:5432/app_db',
                'prefix' => '',
            ],
            'tenancy.schema.global_tables' => ['FEATURES'],
            'pennant.stores' => [
                'database' => ['driver' => 'database', 'connection' => 'pgsql_exact', 'table' => 'features', 'partitioned' => true],
                'central' => ['driver' => 'database', 'connection' => 'pgsql_exact', 'table' => 'FEATURES', 'partitioned' => false],
            ],
        ]);
        $pgsqlRegistrar = new TenantTablePolicyRegistrar($this->app->make('config'));
        $this->app->instance(TenantTablePolicyRegistrar::class, $pgsqlRegistrar);
        $pgsqlIntegration = new TenancyIntegration($this->app, $this->app->make('config'), $tenancy);
        $pgsqlIntegration->initialize();

        $this->assertArrayHasKey('features', $pgsqlRegistrar->policies());
        $this->assertContains('FEATURES', $pgsqlRegistrar->globalTables());
        $this->assertTrue($pgsqlIntegration->usesTenantTableLayout('features', 'pgsql_exact'));
        $this->assertTrue($pgsqlIntegration->resolveStaticTableLayout('features', 'pgsql_exact'));
    }

    /**
     * Create a persisted tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::factory()->create(['slug' => $slug]);
    }
}

class IntermediatePennantGuardProvider extends ServiceProvider
{
    public static ?string $blockStore = null;

    public function register(): void
    {
        Feature::guardWritesUsing(static function (string $store, ?FeaturePartition $partition): void {
            if (self::$blockStore === $store) {
                throw new AppPennantGuardBlockedException("App write guard blocked store [{$store}].");
            }
        });
    }
}

class LateRegisterPennantConsumerProvider extends ServiceProvider
{
    public function register(): void
    {
        // Resolves a Pennant store during register() (before registered() callbacks fire)
        // to prove Tenancy partitioning attaches in both provider orders without blocking boot.
        $this->app->instance(
            'late.register.pennant.consumer.store',
            $this->app->make(FeatureManager::class)->store('database'),
        );
    }
}

class AppPennantGuardBlockedException extends RuntimeException
{
}

class FlakyPennantCacheOutageException extends RuntimeException
{
}

class CustomMemoryPennantDriver implements CanListStoredFeatures, Driver
{
    public function define(string $feature, callable $resolver): void
    {
    }

    public function defined(): array
    {
        return [];
    }

    public function stored(): array
    {
        return ['custom-stored'];
    }

    public function getAll(array $features): array
    {
        return [];
    }

    public function get(string $feature, mixed $scope): mixed
    {
        return false;
    }

    public function set(string $feature, mixed $scope, mixed $value): void
    {
    }

    public function setForAllScopes(string $feature, mixed $value): void
    {
    }

    public function delete(string $feature, mixed $scope): void
    {
    }

    public function purge(?array $features): void
    {
    }
}

class FlakyPennantCacheStore extends ArrayStore
{
    public bool $failOnce = false;

    public function putMany(array $values, int $seconds): bool
    {
        if ($this->failOnce) {
            $this->failOnce = false;

            throw new FlakyPennantCacheOutageException('Transient Pennant cache outage.');
        }

        return parent::putMany($values, $seconds);
    }
}

class OverriddenHookFeatureManager extends FeatureManager
{
    public string $overrideCacheStore = 'pennant-alias';

    /** @var array<string, array<string, mixed>> */
    public array $configOverrides = [];

    protected function getConfig(string $name): ?array
    {
        return $this->configOverrides[$name] ?? parent::getConfig($name);
    }

    protected function databaseTable(array $config): string
    {
        return 'overridden_features';
    }

    protected function cacheProfile(string $name, array $cache): array
    {
        return [$this->overrideCacheStore, 120];
    }
}

class ForwardingDatabaseDriver extends DatabaseDriver
{
    public int $connectionCalls = 0;

    public int $newQueryCalls = 0;

    protected function newQuery(): QueryBuilder
    {
        ++$this->newQueryCalls;

        return parent::newQuery();
    }

    protected function connection(): Connection
    {
        ++$this->connectionCalls;

        return parent::connection();
    }
}
