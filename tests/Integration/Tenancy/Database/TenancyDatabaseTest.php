<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\TestCase;

class TenancyDatabaseTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * Configure portable foreign-key enforcement.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $connection = $config->string('database.default');

        if (
            $config->string(
                "database.connections.{$connection}.driver",
            ) === 'sqlite'
        ) {
            $config->set(
                "database.connections.{$connection}.foreign_key_constraints",
                true,
            );
        }
    }

    /**
     * Prepare the portable tenancy schema fixtures.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('tenancy_database_parents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->string('name');
            $table->unique(['tenant_id', 'id']);
            $table->tenantUnique('name');
        });

        Schema::create('tenancy_database_children', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->foreignUuid('parent_id');
            $table->sameTenantForeign(
                'tenancy_database_parents',
                'parent_id',
            );
        });
    }

    /**
     * Remove dependent fixtures before migration rollback.
     */
    protected function tearDownInCoroutine(): void
    {
        // Rollback runs before callbacks registered in afterRefreshingDatabase.
        Schema::dropIfExists('tenancy_database_children');
        Schema::dropIfExists('tenancy_database_parents');
    }

    /**
     * Assert the landlord migration and object-shaped settings are portable.
     */
    public function testCoreTenantMigrationIsPortable(): void
    {
        $landlord = DB::table('tenants')
            ->where('id', Tenant::LANDLORD_KEY)
            ->first();

        $this->assertNotNull($landlord);
        $this->assertSame(Tenant::LANDLORD_SLUG, $landlord->slug);
        $this->assertSame('{}', $landlord->settings);
    }

    public function testStaleTenantRootUpdatesRespectTheStoredLifecycleState(): void
    {
        [$key] = $this->tenantKeys();
        $first = Tenant::query()->findOrFail($key);
        $stale = Tenant::query()->findOrFail($key);

        // A MySQL update can affect zero rows if another writer saved the same value.
        Tenant::withoutTimestamps(function () use ($first, $stale): void {
            $first->update(['name' => 'Shared name']);
            $this->assertTrue($stale->update(['name' => 'Shared name']));
        });

        $first->withLifecycleMutation(function () use ($first): void {
            $first->update(['status' => TenantStatus::Archived, 'archived_at' => now()]);
        });

        $this->expectException(TenantArchivedException::class);
        $stale->update(['name' => 'Changed after archive']);
    }

    /**
     * Assert tenant uniqueness includes the ownership key.
     */
    public function testTenantUniqueAllowsTheSameValueAcrossTenants(): void
    {
        [$firstTenant, $secondTenant] = $this->tenantKeys();

        DB::table('tenancy_database_parents')->insert([
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $firstTenant,
                'name' => 'shared',
            ],
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $secondTenant,
                'name' => 'shared',
            ],
        ]);

        $this->assertSame(
            2,
            DB::table('tenancy_database_parents')
                ->where('name', 'shared')
                ->count(),
        );
    }

    /**
     * Assert tenant uniqueness rejects duplicates within one tenant.
     */
    public function testTenantUniqueRejectsDuplicatesWithinOneTenant(): void
    {
        [$tenant] = $this->tenantKeys();

        DB::table('tenancy_database_parents')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant,
            'name' => 'duplicate',
        ]);

        $this->expectException(QueryException::class);

        DB::table('tenancy_database_parents')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant,
            'name' => 'duplicate',
        ]);
    }

    /**
     * Assert same-tenant foreign keys accept matching ownership.
     */
    public function testSameTenantForeignAcceptsMatchingOwnership(): void
    {
        [$tenant] = $this->tenantKeys();
        $parent = (string) Str::uuid7();

        DB::table('tenancy_database_parents')->insert([
            'id' => $parent,
            'tenant_id' => $tenant,
            'name' => 'parent',
        ]);
        DB::table('tenancy_database_children')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant,
            'parent_id' => $parent,
        ]);

        $this->assertSame(
            1,
            DB::table('tenancy_database_children')->count(),
        );
    }

    /**
     * Assert same-tenant foreign keys reject cross-tenant references.
     */
    public function testSameTenantForeignRejectsCrossTenantReferences(): void
    {
        [$firstTenant, $secondTenant] = $this->tenantKeys();
        $parent = (string) Str::uuid7();

        DB::table('tenancy_database_parents')->insert([
            'id' => $parent,
            'tenant_id' => $firstTenant,
            'name' => 'parent',
        ]);

        $this->expectException(QueryException::class);

        DB::table('tenancy_database_children')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $secondTenant,
            'parent_id' => $parent,
        ]);
    }

    /**
     * Assert same-tenant foreign keys can constrain an existing nullable column.
     */
    public function testSameTenantForeignConstrainsExistingNullableColumn(): void
    {
        Schema::create('tenancy_database_alter_children', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->uuid('parent_id')->nullable();
        });

        try {
            Schema::table('tenancy_database_alter_children', function (Blueprint $table): void {
                $table->sameTenantForeign(
                    'tenancy_database_parents',
                    'parent_id',
                    name: 'tenancy_database_alter_children_parent_fk',
                )->restrictOnDelete();
            });

            $columns = collect(Schema::getColumns('tenancy_database_alter_children'))
                ->keyBy('name');

            $this->assertTrue($columns['parent_id']['nullable']);
            $this->assertTrue(
                collect(Schema::getForeignKeys('tenancy_database_alter_children'))
                    ->contains(
                        fn (array $foreignKey): bool => $foreignKey['columns'] === ['tenant_id', 'parent_id']
                            && $foreignKey['foreign_table'] === 'tenancy_database_parents'
                            && $foreignKey['foreign_columns'] === ['tenant_id', 'id'],
                    ),
            );
        } finally {
            Schema::dropIfExists('tenancy_database_alter_children');
        }
    }

    /**
     * Assert same-tenant foreign keys attach to explicit integer columns on create.
     */
    public function testSameTenantForeignConstrainsExplicitIntegerColumns(): void
    {
        Schema::create('tenancy_database_int_parents', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('tenancy_database_int_children', function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->foreignId('parent_id');
            $table->sameTenantForeign('tenancy_database_int_parents', 'parent_id');
        });

        try {
            [$firstTenant, $secondTenant] = $this->tenantKeys();
            $parentId = DB::table('tenancy_database_int_parents')->insertGetId([
                'tenant_id' => $firstTenant,
            ]);

            DB::table('tenancy_database_int_children')->insert([
                'tenant_id' => $firstTenant,
                'parent_id' => $parentId,
            ]);

            $this->assertSame(1, DB::table('tenancy_database_int_children')->count());

            $this->expectException(QueryException::class);

            DB::table('tenancy_database_int_children')->insert([
                'tenant_id' => $secondTenant,
                'parent_id' => $parentId,
            ]);
        } finally {
            Schema::dropIfExists('tenancy_database_int_children');
            Schema::dropIfExists('tenancy_database_int_parents');
        }
    }

    /**
     * Assert tenant ownership prevents raw root deletion.
     */
    public function testTenantUuidRestrictsRootDeletion(): void
    {
        [$tenant] = $this->tenantKeys();

        DB::table('tenancy_database_parents')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant,
            'name' => 'parent',
        ]);

        $this->expectException(QueryException::class);

        DB::table('tenants')->where('id', $tenant)->delete();
    }

    /**
     * Assert rows tied to their tenant through a same-tenant parent keep the root.
     */
    public function testTransitivelyAnchoredRowsRestrictRootDeletion(): void
    {
        Schema::create('tenancy_database_anchored_children', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('parent_id');
            $table->sameTenantForeign(
                'tenancy_database_parents',
                'parent_id',
            )->restrictOnDelete();
        });

        try {
            [$tenant] = $this->tenantKeys();
            $parent = (string) Str::uuid7();
            DB::table('tenancy_database_parents')->insert([
                'id' => $parent,
                'tenant_id' => $tenant,
                'name' => 'parent',
            ]);
            DB::table('tenancy_database_anchored_children')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant,
                'parent_id' => $parent,
            ]);

            foreach ([
                'tenancy_database_parents' => $parent,
                'tenants' => $tenant,
            ] as $table => $key) {
                try {
                    DB::table($table)->where('id', $key)->delete();

                    $this->fail("Deleting [{$table}] should have been restricted.");
                } catch (QueryException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            Schema::dropIfExists('tenancy_database_anchored_children');
        }
    }

    public function testPresenceValidationScopesOwnedTablesAndCachesMetadataAcrossEngines(): void
    {
        [$first, $second] = $this->tenantKeys();
        DB::table('tenancy_database_parents')->insert([
            ['id' => (string) Str::uuid7(), 'tenant_id' => $first, 'name' => 'alpha'],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $first, 'name' => 'gamma'],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $second, 'name' => 'beta'],
        ]);

        $tenancy = $this->app->make(TenancyManager::class);
        $firstTenant = Tenant::query()->findOrFail($first);

        // Missing context throws on owned tables, while root table stays global.
        $this->assertTrue(Validator::make(['slug' => 'first'], ['slug' => 'unique:tenants,slug'])->fails());
        $this->assertThrows(
            static fn (): bool => Validator::make(
                ['name' => 'alpha'],
                ['name' => 'unique:tenancy_database_parents,name'],
            )->passes(),
            TenantContextMissingException::class,
        );

        // Active tenant scopes ordinary exists/unique, and second batched pass makes 0 metadata queries.
        $tenancy->forTenant($firstTenant, function (): void {
            $this->assertTrue(Validator::make(['name' => 'alpha'], ['name' => 'exists:tenancy_database_parents,name'])->passes());
            $this->assertTrue(Validator::make(['name' => 'beta'], ['name' => 'exists:tenancy_database_parents,name'])->fails());
            $this->assertTrue(Validator::make(['name' => 'beta'], ['name' => 'unique:tenancy_database_parents,name'])->passes());

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertTrue(
                Validator::make(
                    ['items' => [['name' => 'alpha'], ['name' => 'gamma']]],
                    ['items.*.name' => 'exists:tenancy_database_parents,name'],
                )->passes(),
            );
            $this->assertCount(1, DB::getQueryLog());
            $this->assertStringContainsString('tenant_id', DB::getQueryLog()[0]['query']);
        });

        // Explicit bypass checks globally across tenants.
        $this->assertTrue(
            $tenancy->withoutTenantScope(
                static fn (): bool => Validator::make(
                    ['name' => 'beta'],
                    ['name' => 'unique:tenancy_database_parents,name'],
                )->fails(),
            ),
        );

        // On non-in-memory engines (MySQL, MariaDB, PostgreSQL, file SQLite), verify alias co-location caching.
        $defaultName = config()->string('database.default');
        $defaultConfig = config()->array("database.connections.{$defaultName}");
        if (($defaultConfig['database'] ?? null) !== ':memory:') {
            config()->set('database.connections.tenancy_validation_alias', $defaultConfig);

            try {
                $tenancy->forTenant($firstTenant, function (): void {
                    $this->assertTrue(
                        Validator::make(['name' => 'alpha'], ['name' => 'exists:tenancy_validation_alias.tenancy_database_parents,name'])->passes(),
                    );
                    $this->assertTrue(
                        Validator::make(['name' => 'beta'], ['name' => 'exists:tenancy_validation_alias.tenancy_database_parents,name'])->fails(),
                    );

                    $alias = DB::connection('tenancy_validation_alias');
                    $alias->flushQueryLog();
                    $alias->enableQueryLog();
                    $this->assertTrue(
                        Validator::make(
                            ['items' => [['name' => 'alpha'], ['name' => 'gamma']]],
                            ['items.*.name' => 'exists:tenancy_validation_alias.tenancy_database_parents,name'],
                        )->passes(),
                    );
                    $this->assertCount(1, $alias->getQueryLog());
                });
            } finally {
                DB::purge('tenancy_validation_alias');
            }
        }
    }

    /**
     * Create two customer tenant keys.
     *
     * @return array{string, string}
     */
    protected function tenantKeys(): array
    {
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();

        DB::table('tenants')->insert([
            [
                'id' => $first,
                'name' => 'First',
                'slug' => 'first',
                'status' => 'active',
                'settings' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $second,
                'name' => 'Second',
                'slug' => 'second',
                'status' => 'active',
                'settings' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [$first, $second];
    }
}
