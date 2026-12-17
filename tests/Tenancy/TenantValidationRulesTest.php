<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Translation\Translator as TranslatorInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\TenantConnectionCompatibility;
use Hypervel\Tenancy\Database\TenantTableOwnershipResolver;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Validation\TenantPresenceConditions;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Validation\DatabaseCondition;
use Hypervel\Validation\DatabaseConditionOperator;
use Hypervel\Validation\DatabaseConditions;
use Hypervel\Validation\DatabasePresenceVerifier;
use Hypervel\Validation\PresenceQuery;
use Hypervel\Validation\PresenceVerifierInterface;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Validator as BaseValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use UnitEnum;

use function array_unique;
use function Hypervel\Coroutine\parallel;
use function in_array;
use function json_encode;
use function touch;
use function ucfirst;
use function usleep;

#[WithConfig('database.default', 'testing')]
class TenantValidationRulesTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $tempDir = null;

    /**
     * Prepare the validation fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_validation_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
            $table->string('kind');
            $table->json('meta')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('global_validation_catalog', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code');
        });
    }

    /**
     * Clean up temporary SQLite files created during tests.
     */
    protected function tearDown(): void
    {
        try {
            if ($this->tempDir !== null) {
                (new Filesystem)->deleteDirectory($this->tempDir);
                $this->tempDir = null;
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Group('tenancy-security-invariant-validation-tenant-scoping')]
    public function testStringFluentAndModelRulesScopeToTheCurrentTenant(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $ownAlpha = $this->record($tenant, 'shared');
        $ownBeta = $this->record($tenant, 'second');
        $foreignId = $this->record($otherTenant, 'other-only');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $validator = Validator::make(
            [
                'string_duplicate' => 'shared',
                'string_available' => 'other-only',
                'string_present' => 'shared',
                'string_foreign' => 'other-only',
                'fluent_duplicate' => 'shared',
                'model_present' => $ownAlpha,
                'model_foreign' => $foreignId,
                'array_present' => [$ownAlpha, $ownBeta],
                'array_mixed' => [$ownAlpha, $foreignId],
            ],
            [
                'string_duplicate' => ['unique:tenant_validation_records,name'],
                'string_available' => ['unique:tenant_validation_records,name'],
                'string_present' => ['exists:tenant_validation_records,name'],
                'string_foreign' => ['exists:tenant_validation_records,name'],
                'fluent_duplicate' => [Rule::unique(TenantValidationRecord::class, 'name')],
                'model_present' => ['exists:' . TenantValidationRecord::class . ',id'],
                'model_foreign' => ['exists:' . TenantValidationRecord::class . ',id'],
                'array_present' => ['array', 'exists:tenant_validation_records,id'],
                'array_mixed' => ['array', 'exists:tenant_validation_records,id'],
            ],
        );

        $this->assertTrue($validator->errors()->has('string_duplicate'));
        $this->assertFalse($validator->errors()->has('string_available'));
        $this->assertFalse($validator->errors()->has('string_present'));
        $this->assertTrue($validator->errors()->has('string_foreign'));
        $this->assertTrue($validator->errors()->has('fluent_duplicate'));
        $this->assertFalse($validator->errors()->has('model_present'));
        $this->assertTrue($validator->errors()->has('model_foreign'));
        $this->assertFalse($validator->errors()->has('array_present'));
        $this->assertTrue($validator->errors()->has('array_mixed'));
    }

    public function testValidatesInsideTheSelectedTenantContextFromLandlord(): void
    {
        $tenant = $this->tenant('acme');
        $this->record($tenant, 'shared');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->actAsLandlord();

        $errors = $tenancy->forTenant($tenant, static fn () => Validator::make(
            ['duplicate' => 'shared', 'present' => 'shared'],
            [
                'duplicate' => [Rule::unique('tenant_validation_records', 'name')],
                'present' => [Rule::exists('tenant_validation_records', 'name')],
            ],
        )->errors());

        $this->assertTrue($errors->has('duplicate'));
        $this->assertFalse($errors->has('present'));
        $this->assertTrue($tenancy->isLandlord());
    }

    #[Group('tenancy-security-invariant-validation-tenant-scoping')]
    public function testOwnedTableThrowsWithoutTenantContextForUniqueAndExists(): void
    {
        $tenant = $this->tenant('acme');
        $this->record($tenant, 'shared');
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertThrows(
            static fn (): bool => Validator::make(
                ['name' => 'shared'],
                ['name' => ['unique:tenant_validation_records,name']],
            )->passes(),
            TenantContextMissingException::class,
            'tenant_validation_records',
        );

        // withoutTenant() only clears context and still throws on owned tables.
        $tenancy->setTenant($tenant);
        $tenancy->withoutTenant(function (): void {
            $this->assertThrows(
                static fn (): bool => Validator::make(
                    ['name' => 'shared'],
                    ['name' => ['exists:tenant_validation_records,name']],
                )->passes(),
                TenantContextMissingException::class,
            );
        });
    }

    public function testMissingContextDoesNotThrowWhenEarlierChecksSkipOrFailOrExistsReceivesEmptyArrays(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $earlierFailed = Validator::make(
            [
                'first_id' => 'not-an-int',
                'second_id' => 'still-not-an-int',
                'optional' => null,
                'skip' => '1',
                'excluded' => 'anything',
            ],
            [
                'first_id' => ['required', 'integer', 'exists:tenant_validation_records,id'],
                'second_id' => ['required', 'integer', 'exists:tenant_validation_records,id'],
                'optional' => ['nullable', 'unique:tenant_validation_records,name'],
                'excluded' => ['exclude_if:skip,1', 'unique:tenant_validation_records,name'],
            ],
        );

        $this->assertTrue($earlierFailed->fails());
        $this->assertSame(['first_id', 'second_id'], $earlierFailed->errors()->keys());
        $this->assertSame([], DB::getQueryLog());

        // Two empty-array exists rules must match single-rule behavior and pass with zero queries.
        $emptyArrays = Validator::make(
            ['tags' => [], 'categories' => []],
            [
                'tags' => ['array', 'exists:tenant_validation_records,id'],
                'categories' => ['array', 'exists:tenant_validation_records,id'],
            ],
        );

        $this->assertTrue($emptyArrays->passes());
        $this->assertSame([], DB::getQueryLog());
    }

    public function testRuleUsesTheTenantCurrentAtValidationTimeAndIsolatesConcurrentCoroutines(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('other');
        $this->record($tenantA, 'only-a');
        $this->record($tenantB, 'only-b');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->setTenant($tenantA);
        $rule = Rule::unique('tenant_validation_records', 'name');
        $tenancy->setTenant($tenantB);

        $this->assertTrue(Validator::make(['name' => 'only-b'], ['name' => [$rule]])->fails());
        $tenancy->forgetTenant();

        [$resultA, $resultB] = parallel([
            static function () use ($tenancy, $tenantA): array {
                return $tenancy->forTenant($tenantA, static function (): array {
                    usleep(5000);

                    return [
                        'own_exists' => Validator::make(['name' => 'only-a'], ['name' => 'exists:tenant_validation_records,name'])->passes(),
                        'other_exists' => Validator::make(['name' => 'only-b'], ['name' => 'exists:tenant_validation_records,name'])->passes(),
                    ];
                });
            },
            static function () use ($tenancy, $tenantB): array {
                return $tenancy->forTenant($tenantB, static function (): array {
                    usleep(5000);

                    return [
                        'own_exists' => Validator::make(['name' => 'only-b'], ['name' => 'exists:tenant_validation_records,name'])->passes(),
                        'other_exists' => Validator::make(['name' => 'only-a'], ['name' => 'exists:tenant_validation_records,name'])->passes(),
                    ];
                });
            },
        ]);

        $this->assertSame(['own_exists' => true, 'other_exists' => false], $resultA);
        $this->assertSame(['own_exists' => true, 'other_exists' => false], $resultB);
    }

    public function testUniqueRuleRetainsIgnoreJsonAndClosureConditions(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $recordId = $this->record($tenant, 'shared', 'active', ['featured' => true]);
        $this->record($otherTenant, 'shared', 'archived', ['featured' => false]);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $ignoringCurrent = Validator::make(
            ['name' => 'shared'],
            ['name' => [Rule::unique('tenant_validation_records', 'name')->ignore($recordId)]],
        );
        $differentJson = Validator::make(
            ['name' => 'shared'],
            ['name' => [Rule::unique('tenant_validation_records', 'name')->where('meta->featured', false)]],
        );
        $matchingClosure = Validator::make(
            ['name' => 'shared'],
            [
                'name' => [
                    Rule::unique('tenant_validation_records', 'name')->where(
                        static fn (QueryBuilder $query) => $query
                            ->where('kind', 'active')
                            ->orWhere('kind', 'archived'),
                    ),
                ],
            ],
        );
        $foreignOrClauseCannotEscapeTenant = Validator::make(
            ['name' => 'shared'],
            [
                'name' => [
                    Rule::unique('tenant_validation_records', 'name')->where(
                        static fn (QueryBuilder $query) => $query
                            ->where('kind', 'other')
                            ->orWhere('kind', 'archived'),
                    ),
                ],
            ],
        );

        $this->assertTrue($ignoringCurrent->passes());
        $this->assertTrue($differentJson->passes());
        $this->assertTrue($matchingClosure->fails());
        $this->assertTrue($foreignOrClauseCannotEscapeTenant->passes());
    }

    public function testRootAndGlobalTablesStayGlobalWhileStockNamedOwnedTableIsScoped(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        DB::table('global_validation_catalog')->insert([
            'id' => (string) Str::uuid7(),
            'code' => 'USD',
        ]);
        Schema::create('jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('queue');
        });
        DB::table('jobs')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $otherTenant->id,
            'queue' => 'other-queue',
        ]);

        // Root table validates catalog-wide with or without tenant context.
        $this->assertTrue(Validator::make(['slug' => 'acme'], ['slug' => 'unique:tenants,slug'])->fails());
        $this->assertTrue(Validator::make(['slug' => 'fresh'], ['slug' => 'unique:tenants,slug'])->passes());

        // Undeclared table without tenant_id works without tenant context.
        $this->assertTrue(Validator::make(['code' => 'USD'], ['code' => 'exists:global_validation_catalog,code'])->passes());

        // Registered global table makes zero metadata queries.
        $this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal(self::class, 'declared_global_items');
        Schema::create('declared_global_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code');
        });
        DB::table('declared_global_items')->insert(['id' => (string) Str::uuid7(), 'code' => 'GLB']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertTrue(Validator::make(['code' => 'GLB'], ['code' => 'exists:declared_global_items,code'])->passes());
        $this->assertCount(1, DB::getQueryLog());

        // A stock framework table name with a tenant_id column is still scoped.
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $this->assertTrue(Validator::make(['queue' => 'other-queue'], ['queue' => 'unique:jobs,queue'])->passes());
        $this->assertTrue(Validator::make(['queue' => 'other-queue'], ['queue' => 'exists:jobs,queue'])->fails());
    }

    public function testRlsExemptOwnedTableScopesNormallyAndSupportsExplicitWithoutTenantScope(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenantB, static function () use ($tenantB): void {
            TenantDomain::factory()->create([
                'tenant_id' => $tenantB->id,
                'domain' => 'other.example.com',
            ]);
        });

        // Under tenant A, tenant_domains is still tenant-scoped despite rlsExempt.
        $tenancy->forTenant($tenantA, function (): void {
            $this->assertTrue(
                Validator::make(['domain' => 'other.example.com'], ['domain' => 'unique:tenant_domains,domain'])->passes(),
            );
            $this->assertTrue(
                Validator::make(['domain' => 'other.example.com'], ['domain' => 'exists:tenant_domains,domain'])->fails(),
            );
        });

        // Without tenant context, tenant_domains throws TenantContextMissingException.
        $this->assertThrows(
            static fn (): bool => Validator::make(
                ['domain' => 'other.example.com'],
                ['domain' => 'unique:tenant_domains,domain'],
            )->passes(),
            TenantContextMissingException::class,
        );

        // Deliberate administrative global uniqueness runs inside withoutTenantScope().
        $globalFails = $tenancy->withoutTenantScope(
            static fn (): bool => Validator::make(
                ['domain' => 'other.example.com'],
                ['domain' => 'unique:tenant_domains,domain'],
            )->fails(),
        );
        $this->assertTrue($globalFails);
    }

    public function testSecondValidationAndLargeBatchMakeNoMetadataOrConnectionIdentityQueries(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $names = [];
        for ($index = 0; $index < 25; ++$index) {
            $name = "item-{$index}";
            $names[] = ['name' => $name];
            $this->record($tenant, $name);
        }
        $this->record($otherTenant, 'foreign-item');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        // First validation warms the confirmed table ownership cache (1 metadata + 1 presence query).
        $this->assertTrue(
            Validator::make(['name' => 'item-0'], ['name' => 'exists:tenant_validation_records,name'])->passes(),
        );

        DB::flushQueryLog();
        DB::enableQueryLog();

        $batch = Validator::make(
            ['items' => $names],
            ['items.*.name' => ['exists:tenant_validation_records,name']],
        );

        $this->assertTrue($batch->passes());
        $this->assertCount(1, DB::getQueryLog());
        $this->assertStringContainsString('tenant_id', DB::getQueryLog()[0]['query']);

        // Validating the same warmed table under a SQL alias reuses its cached ownership without metadata queries.
        DB::flushQueryLog();
        $this->assertTrue(
            Validator::make(['name' => 'item-0'], ['name' => 'exists:tenant_validation_records as tvr,name'])->passes(),
        );
        $this->assertCount(1, DB::getQueryLog());
        $this->assertStringContainsString('tenant_id', DB::getQueryLog()[0]['query']);
    }

    public function testMissingTableIsNotCachedAndFreshResolverSeesSchemaChanges(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertThrows(
            static fn (): bool => Validator::make(
                ['code' => 'a'],
                ['code' => 'exists:late_created_items,code'],
            )->passes(),
            QueryException::class,
        );

        Schema::create('late_created_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('code');
        });
        DB::table('late_created_items')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $otherTenant->id,
            'code' => 'foreign',
        ]);

        // Because missing tables are never cached, the newly created owned table is scoped immediately.
        $this->assertTrue(
            Validator::make(['code' => 'foreign'], ['code' => 'exists:late_created_items,code'])->fails(),
        );

        // Changing a confirmed table's layout keeps the cached worker answer until a fresh resolver is built.
        $cachedResolver = $this->app->make(TenantTableOwnershipResolver::class);
        $this->assertFalse($cachedResolver->isTenantOwned(null, 'global_validation_catalog'));

        Schema::table('global_validation_catalog', function (Blueprint $table): void {
            $table->uuid('tenant_id')->nullable();
        });
        $this->assertFalse($cachedResolver->isTenantOwned(null, 'global_validation_catalog'));

        $freshResolver = new TenantTableOwnershipResolver(
            $this->app->make(DatabaseManager::class),
            $this->app->make(TenantTablePolicyRegistrar::class),
            $this->app->make(TenantConnectionCompatibility::class),
        );
        $this->assertTrue($freshResolver->isTenantOwned(null, 'global_validation_catalog'));
    }

    public function testConnectionAliasPrefixUnrelatedConnectionAndSchemaQualifiers(): void
    {
        $this->tempDir = ParallelTesting::tempDir('TenantValidationRulesTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->tempDir);
        $files->makeDirectory($this->tempDir, 0755, true);

        $tenantDb = $this->tempDir . '/tenant.sqlite';
        $unrelatedDb = $this->tempDir . '/unrelated.sqlite';
        $attachedDb = $this->tempDir . '/attached.sqlite';
        touch($tenantDb);
        touch($unrelatedDb);
        touch($attachedDb);

        $config = $this->app->make(ConfigRepository::class);
        $originalDefault = $config->string('database.default');
        $config->set([
            'database.default' => 'tenant_file',
            'database.connections.tenant_file' => [
                'driver' => 'sqlite',
                'database' => $tenantDb,
                'prefix' => 'app_',
            ],
            'database.connections.tenant_alias' => [
                'driver' => 'sqlite',
                'database' => $tenantDb,
                'prefix' => 'app_',
            ],
            'database.connections.different_prefix' => [
                'driver' => 'sqlite',
                'database' => $tenantDb,
                'prefix' => 'other_',
            ],
            'database.connections.unrelated' => [
                'driver' => 'sqlite',
                'database' => $unrelatedDb,
                'prefix' => '',
            ],
        ]);

        try {
            Schema::connection('tenant_file')->create('projects', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id');
                $table->string('slug');
            });
            Schema::connection('different_prefix')->create('projects', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id');
                $table->string('slug');
            });
            Schema::connection('unrelated')->create('projects', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id');
                $table->string('slug');
            });

            $tenantA = (new Tenant)->newInstance([], true)->setRawAttributes(['id' => (string) Str::uuid7()], true);
            $tenantB = (new Tenant)->newInstance([], true)->setRawAttributes(['id' => (string) Str::uuid7()], true);
            DB::connection('tenant_file')->table('projects')->insert([
                ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantA->id, 'slug' => 'alpha'],
                ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantB->id, 'slug' => 'beta'],
            ]);
            DB::connection('different_prefix')->table('projects')->insert([
                ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantB->id, 'slug' => 'beta'],
            ]);
            DB::connection('unrelated')->table('projects')->insert([
                ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantB->id, 'slug' => 'beta'],
            ]);

            // Unrelated connection and different-prefix connection stay unscoped even without tenant context.
            $this->assertTrue(
                Validator::make(['slug' => 'beta'], ['slug' => 'exists:unrelated.projects,slug'])->passes(),
            );
            $this->assertTrue(
                Validator::make(['slug' => 'beta'], ['slug' => 'exists:different_prefix.projects,slug'])->passes(),
            );

            $tenancy = $this->app->make(TenancyManager::class);
            $this->assertThrows(
                static fn (): bool => Validator::make(['slug' => 'beta'], ['slug' => 'exists:projects as p,p.slug'])->passes(),
                TenantContextMissingException::class,
            );

            // Prefixed tenant connection, role suffixes, empty connection name, aliases, and table aliases all scope to tenant A.
            $tenancy->forTenant($tenantA, function (): void {
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:tenant_file.projects,slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:tenant_file.projects,slug'])->fails());
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:tenant_file::write.projects,slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:tenant_file::write.projects,slug'])->fails());
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:tenant_file::read.projects,slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:tenant_file::read.projects,slug'])->fails());
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:.projects,slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:.projects,slug'])->fails());
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:projects as p,p.slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:projects as p,p.slug'])->fails());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'unique:projects as p,p.slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'alpha'], ['slug' => 'exists:tenant_alias.projects,slug'])->passes());
                $this->assertTrue(Validator::make(['slug' => 'beta'], ['slug' => 'exists:tenant_alias.projects,slug'])->fails());

                // Second validation on the alias makes 0 metadata queries and 1 batched SELECT.
                $alias = DB::connection('tenant_alias');
                $alias->flushQueryLog();
                $alias->enableQueryLog();
                $this->assertTrue(
                    Validator::make(
                        ['slugs' => ['alpha', 'alpha']],
                        ['slugs.*' => 'exists:tenant_alias.projects,slug'],
                    )->passes(),
                );
                $this->assertCount(1, $alias->getQueryLog());
            });

            // Schema-qualified model: same schema ('main') scopes; attached schema ('aux') stays unscoped; 3-part fails closed.
            DB::connection('tenant_file')->statement("attach database '{$attachedDb}' as aux");
            DB::connection('tenant_file')->statement('create table aux.app_projects (id text primary key, tenant_id text not null, slug text not null)');
            DB::connection('tenant_file')->statement(
                'insert into aux.app_projects (id, tenant_id, slug) values (?, ?, ?)',
                [(string) Str::uuid7(), $tenantB->id, 'beta'],
            );

            $tenancy->forTenant($tenantA, function (): void {
                $this->assertTrue(
                    Validator::make(['slug' => 'beta'], ['slug' => [Rule::exists(MainSchemaProject::class, 'slug')]])->fails(),
                );
                $this->assertTrue(
                    Validator::make(['slug' => 'beta'], ['slug' => [Rule::exists(AuxSchemaProject::class, 'slug')]])->passes(),
                );
            });

            $resolver = $this->app->make(TenantTableOwnershipResolver::class);
            $this->assertThrows(
                static fn (): bool => $resolver->isTenantOwned('tenant_file', 'a.b.c'),
                InvalidArgumentException::class,
            );
        } finally {
            try {
                foreach (['tenant_file', 'tenant_file::write', 'tenant_file::read', 'tenant_alias', 'different_prefix', 'unrelated'] as $connection) {
                    DB::purge($connection);
                }
            } finally {
                $config->set('database.default', $originalDefault);
            }
        }
    }

    public function testDatabaseSubclassInMemoryVerifierAndCustomValidatorSubclass(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $this->record($tenant, 'alpha');
        $this->record($otherTenant, 'beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // Custom DatabasePresenceVerifier subclass receives the tenant condition.
        $databaseSubclass = new CustomTenantDatabasePresenceVerifier($this->app->make(DatabaseManager::class));
        $tenancy->forTenant($tenant, function () use ($databaseSubclass, $tenant): void {
            $validator = Validator::make(
                ['present' => 'alpha', 'foreign' => 'beta'],
                [
                    'present' => ['exists:tenant_validation_records,name'],
                    'foreign' => ['exists:tenant_validation_records,name'],
                ],
            );
            $validator->setPresenceVerifier($databaseSubclass);

            $this->assertFalse($validator->errors()->has('present'));
            $this->assertTrue($validator->errors()->has('foreign'));
            $this->assertSame(
                [['tenant_id', '=', $tenant->id]],
                $databaseSubclass->recordedQueries[0]->conditions->toArray(),
            );
        });

        // Independent in-memory PresenceVerifierInterface runs without SQL metadata access or TenantContextMissingException.
        $inMemoryVerifier = new InMemoryValidationPresenceVerifier(['tenant_validation_records' => ['alpha']]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $inMemoryValidator = Validator::make(
            ['name' => 'alpha'],
            ['name' => ['exists:tenant_validation_records,name']],
        );
        $inMemoryValidator->setPresenceVerifier($inMemoryVerifier);
        $this->assertTrue($inMemoryValidator->passes());
        $this->assertSame([], DB::getQueryLog());

        // Independent SQL verifier can reuse TenantPresenceConditions::resolve() directly.
        $conditions = $this->app->make(TenantPresenceConditions::class);
        $tenancy->forTenant($tenant, function () use ($conditions, $tenant): void {
            $resolved = $conditions->resolve(
                new PresenceQuery(null, 'tenant_validation_records', 'name', new DatabaseConditions),
            );
            $this->assertNotNull($resolved);
            $this->assertSame([['tenant_id', '=', $tenant->id]], $resolved->toArray());
        });

        // Custom Validator subclass registered through Validator::resolver() runs executeDelegatedPlans() and still scopes.
        Validator::resolver(
            static fn (
                TranslatorInterface $translator,
                array $data,
                array $rules,
                array $messages,
                array $attributes,
            ): BaseValidator => new CustomTenancyValidator($translator, $data, $rules, $messages, $attributes),
        );
        $tenancy->forTenant($tenant, function (): void {
            $validator = Validator::make(
                ['duplicate' => 'alpha', 'available' => 'beta', 'foreign' => 'beta'],
                [
                    'duplicate' => ['unique:tenant_validation_records,name'],
                    'available' => ['unique:tenant_validation_records,name'],
                    'foreign' => ['exists:tenant_validation_records,name'],
                ],
            );
            $this->assertInstanceOf(CustomTenancyValidator::class, $validator);
            $this->assertTrue($validator->errors()->has('duplicate'));
            $this->assertFalse($validator->errors()->has('available'));
            $this->assertTrue($validator->errors()->has('foreign'));
        });

        // Registering an app presence condition resolver composes with Tenancy's scoping.
        $this->record($tenant, 'archived-own', 'archived');
        Validator::resolvePresenceConditionsUsing(
            static fn (PresenceQuery $query): DatabaseConditions => new DatabaseConditions(
                new DatabaseCondition('kind', DatabaseConditionOperator::Equals, 'active'),
            ),
        );
        $tenancy->forTenant($tenant, function (): void {
            $this->assertTrue(Validator::make(['name' => 'alpha'], ['name' => 'exists:tenant_validation_records,name'])->passes());
            $this->assertTrue(Validator::make(['name' => 'archived-own'], ['name' => 'exists:tenant_validation_records,name'])->fails());
            $this->assertTrue(Validator::make(['name' => 'beta'], ['name' => 'exists:tenant_validation_records,name'])->fails());
        });
    }

    /**
     * Create a customer tenant fixture.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Create a validation record fixture.
     *
     * @param null|array<string, mixed> $meta
     */
    protected function record(
        Tenant $tenant,
        string $name,
        string $kind = 'active',
        ?array $meta = null,
    ): string {
        $id = (string) Str::uuid7();

        DB::table('tenant_validation_records')->insert([
            'id' => $id,
            'tenant_id' => $tenant->id,
            'name' => $name,
            'kind' => $kind,
            'meta' => $meta === null ? null : json_encode($meta, JSON_THROW_ON_ERROR),
            'deleted_at' => null,
        ]);

        return $id;
    }
}

class TenantValidationRecord extends Model
{
    protected ?string $table = 'tenant_validation_records';
}

class MainSchemaProject extends Model
{
    protected UnitEnum|string|null $connection = 'tenant_file';

    protected ?string $table = 'main.projects';
}

class AuxSchemaProject extends Model
{
    protected UnitEnum|string|null $connection = 'tenant_file';

    protected ?string $table = 'aux.projects';
}

class CustomTenantDatabasePresenceVerifier extends DatabasePresenceVerifier
{
    /** @var list<PresenceQuery> */
    public array $recordedQueries = [];

    public function getCount(PresenceQuery $query, mixed $value): int
    {
        $this->recordedQueries[] = $query;

        return parent::getCount($query, $value);
    }
}

class InMemoryValidationPresenceVerifier implements PresenceVerifierInterface
{
    /**
     * @param array<string, list<mixed>> $collections
     */
    public function __construct(
        protected array $collections,
    ) {
    }

    public function getCount(PresenceQuery $query, mixed $value): int
    {
        return in_array($value, $this->collections[$query->collection] ?? [], true) ? 1 : 0;
    }

    public function getMultiCount(PresenceQuery $query, array $values): int
    {
        $count = 0;
        foreach (array_unique($values) as $value) {
            if ($this->getCount($query, $value) > 0) {
                ++$count;
            }
        }

        return $count;
    }
}

class CustomTenancyValidator extends BaseValidator
{
}
