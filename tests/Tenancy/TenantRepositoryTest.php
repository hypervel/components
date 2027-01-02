<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;
use UnitEnum;

use function array_column;
use function array_map;
use function count;
use function str_replace;
use function strtoupper;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantRepositoryTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
            'tenancy.tenant_model' => TenantRepositoryTestTenant::class,
            'tenancy.resolvers.path.allowed_binding_fields' => [
                'id',
                'slug',
                'short_key',
                'binding_code',
                'binding_number',
            ],
        ]);
    }

    /**
     * Add physical binding-field fixtures.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('binding_code')->nullable()->unique();
            $table->integer('binding_number')->nullable()->unique();
        });
    }

    public function testCreatedTenantKeepsNumericColumnsAfterHydration(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->string('2024')->nullable());

        $tenant = $this->app->make(CreateTenant::class)->handle(['name' => 'Acme', '2024' => 'active']);

        $this->assertSame('active', $this->repository()->findByKey($tenant->getTenantKey())->getAttribute('2024'));
    }

    public function testBatchUsesExplicitOrderingForLimitedSelections(): void
    {
        $first = $this->tenant('zulu', 'first-code', 1);
        $second = $this->tenant('second', 'second-code', 2);
        $third = $this->tenant('third', 'third-code', 3);
        $manager = $this->app->make(TenancyManager::class);

        foreach (['id' => [$third->id, $second->id], 'slug' => [$first->id, $third->id]] as $column => $expected) {
            $selected = Tenant::query()->customers()->orderByDesc($column)->limit(2);
            $visited = [];
            $manager->runForEach($selected, static function (Tenant $tenant) use (&$visited): void {
                $visited[] = $tenant->id;
            });
            $this->assertSame($expected, $visited);
        }
    }

    /**
     * Assert tenant enumeration excludes only the landlord by default.
     */
    public function testTenantSelectionIncludesEveryCustomerLifecycleStatus(): void
    {
        $statuses = TenantStatus::cases();
        $tenants = [];

        foreach ($statuses as $index => $status) {
            $tenant = $this->tenant(
                "tenant-{$index}",
                "tenant-code-{$index}",
                $index + 1,
            );
            DB::table('tenants')
                ->where('id', $tenant->id)
                ->update(['status' => $status->value]);
            $tenants[] = $tenant;
        }

        $repository = $this->repository();
        $customers = $repository->tenantSelection()->get();
        $all = $repository->tenantSelection(includeLandlord: true)->get();

        $this->assertCount(count($statuses), $customers);
        $this->assertNotContains(
            Tenant::LANDLORD_KEY,
            $customers->modelKeys(),
        );
        $this->assertEqualsCanonicalizing(
            array_column($statuses, 'value'),
            $customers
                ->map(
                    static fn (
                        TenantRepositoryTestTenant $tenant,
                    ): string => $tenant->getTenantStatus()->value,
                )
                ->all(),
        );
        $this->assertEqualsCanonicalizing(
            [
                Tenant::LANDLORD_KEY,
                ...array_map(
                    static fn (
                        TenantRepositoryTestTenant $tenant,
                    ): string => $tenant->id,
                    $tenants,
                ),
            ],
            $all->modelKeys(),
        );
    }

    /**
     * Assert alternate tenant-key spellings stop before cache and SQL.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testRejectsNonCanonicalKeysBeforeQuerying(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1, '019c1234-5678-7abc-8def-0123456789ab');
        $repository = $this->repository();
        $repository->findByKey($tenant->id);
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        foreach ([strtoupper($tenant->id), str_replace('-', '', $tenant->id), (string) Str::uuid()] as $key) {
            $this->assertNull($repository->findByKey($key));
            $this->assertNull($repository->findConfirmedByKey($key));
            $this->assertNull($repository->findFreshByKey($key));
        }

        $this->assertSame([], $connection->getQueryLog());
    }

    public function testConfirmedLookupReadsTheWriterAtMostOnce(): void
    {
        $repository = $this->repository();
        $active = Tenant::factory()->create();
        $suspended = Tenant::factory()->suspended()->create();
        $provisioning = Tenant::factory()->create(['status' => TenantStatus::Provisioning]);
        $repository->findByKey($active->id);
        $repository->findByKey($suspended->id);
        $repository->findByKey($provisioning->id);

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertSame(TenantStatus::Active, $repository->findConfirmedByKey($active->id)?->getTenantStatus());
        $this->assertCount(0, $connection->getQueryLog());

        $this->assertNull($repository->findConfirmedByKey((string) Str::uuid7()));
        $this->assertCount(1, $connection->getQueryLog());

        $this->assertSame(TenantStatus::Suspended, $repository->findConfirmedByKey($suspended->id)?->getTenantStatus());
        $this->assertCount(2, $connection->getQueryLog());

        $tenant = $connection->transaction(fn () => $repository->findConfirmedByKey($suspended->id));
        $this->assertSame(TenantStatus::Suspended, $tenant?->getTenantStatus());
        $this->assertCount(3, $connection->getQueryLog());

        $this->assertSame(TenantStatus::Provisioning, $repository->findConfirmedByKey($provisioning->id)?->getTenantStatus());
        $this->assertCount(4, $connection->getQueryLog());
    }

    /**
     * Assert tenant creation clears a cached canonical-key miss.
     */
    public function testCreationInvalidatesCanonicalKeyMiss(): void
    {
        $key = (string) Str::uuid7();
        $repository = $this->repository();

        $this->assertNull($repository->findByKey($key));
        $this->assertNotNull(
            $this->cache()->get($repository->tenantCacheKey($key)),
        );

        $tenant = $this->tenant(
            'acme',
            'acme-code',
            1,
            $key,
        );

        $this->assertTrue($tenant->is($repository->findByKey($key)));
    }

    /**
     * Assert operator lookup prefers a canonical key and otherwise uses the lowercase slug.
     */
    public function testFindsOperatorInputByKeyOrSlug(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $keyAlias = $this->tenant(
            $tenant->id,
            'key-alias-code',
            2,
        );
        $repository = $this->repository();

        $this->assertTrue(
            $tenant->is($repository->findByKeyOrSlug($tenant->id)),
        );
        $this->assertTrue(
            $tenant->is($repository->findByKeyOrSlug('ACME')),
        );
        $this->assertFalse(
            $keyAlias->is($repository->findByKeyOrSlug($tenant->id)),
        );
    }

    public function testRenamingASlugClearsSlugLookupsWithPathSlugBindingDisabled(): void
    {
        config()->set('tenancy.resolvers.path.allowed_binding_fields', ['id']);
        $tenant = $this->tenant('before', 'code', 1);
        $repository = $this->repository();
        $this->assertNull($repository->findBySlug('after'));
        $this->assertTrue($tenant->is($repository->findBySlug('before')));

        $tenant->slug = 'after';
        $tenant->save();
        $this->assertNull($repository->findBySlug('before'));
        $this->assertTrue($tenant->is($repository->findBySlug('after')));
    }

    /**
     * Assert a physical binding mapping feeds the warm tenant snapshot.
     */
    public function testPhysicalBindingAndTenantSnapshotAreCachedIndependently(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $first = $repository->findByColumn(
            'binding_code',
            'acme-code',
        );
        $queriesAfterColdLookup = count($connection->getQueryLog());
        $second = $repository->findByColumn(
            'binding_code',
            'acme-code',
        );

        $this->assertTrue($tenant->is($first));
        $this->assertNotNull($second);
        $this->assertTrue($tenant->is($second));
        $this->assertSame(2, $queriesAfterColdLookup);
        $this->assertSame(
            $queriesAfterColdLookup,
            count($connection->getQueryLog()),
        );
        $this->assertNotSame($first, $second);
    }

    /**
     * Assert hostname and tenant reads are warm after their independent fills.
     */
    public function testHostnameAndTenantSnapshotAreCachedIndependently(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $this->domain($tenant, 'app.acme.test');
        $repository = $this->repository();
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $firstDomain = $repository->findByHostname('app.acme.test');
        $this->assertNotNull($firstDomain);
        $firstTenant = $repository->findByKey($firstDomain->tenantKey);
        $queriesAfterColdLookup = count($connection->getQueryLog());

        $secondDomain = $repository->findByHostname('app.acme.test');
        $this->assertNotNull($secondDomain);
        $secondTenant = $repository->findByKey($secondDomain->tenantKey);

        $this->assertSame(2, $queriesAfterColdLookup);
        $this->assertSame(
            $queriesAfterColdLookup,
            count($connection->getQueryLog()),
        );
        $this->assertNotSame($firstDomain, $secondDomain);
        $this->assertNotNull($firstTenant);
        $this->assertNotNull($secondTenant);
        $this->assertNotSame($firstTenant, $secondTenant);
    }

    public function testHostnameIsReadOncePerRequest(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $request = Request::create('https://app.acme.test/');

        $this->assertNull($repository->findByHostname('app.acme.test', $request));

        $this->domain($tenant, 'app.acme.test');

        $this->assertNull($repository->findByHostname('app.acme.test', $request));

        $later = Request::create('https://app.acme.test/');
        $domain = $repository->findByHostname('app.acme.test', $later);

        $this->assertNotNull($domain);
        $this->assertSame($domain, $repository->findByHostname('app.acme.test', $later));
        $this->assertNull($repository->findByHostname('api.acme.test', $later));
        $this->assertNotSame($domain, $repository->findByHostname('app.acme.test'));
    }

    /**
     * Assert warm hydration pins the effective connection without borrowing one.
     */
    public function testWarmHydrationDoesNotBorrowAConnection(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $this->assertNotNull($this->repository()->findByKey($tenant->id));
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('getDefaultConnection')
            ->returns('sqlite');
        $database->expects('connection')->never();
        $repository = new TenantRepository(
            $this->app->make(TenancyCache::class),
            $this->app->make(ConfigRepository::class),
            $database,
            $this->app->make(TenantBindingFieldFormatter::class),
        );
        $resolver = Model::getConnectionResolver();
        $this->assertNotNull($resolver);
        Model::setConnectionResolver($database);

        try {
            $hydrated = $repository->findByKey($tenant->id);
        } finally {
            Model::setConnectionResolver($resolver);
        }

        $this->assertNotNull($hydrated);
        $this->assertSame('sqlite', $hydrated->getConnectionName());
    }

    /**
     * Assert warm hydration keeps an explicitly declared default connection.
     */
    public function testWarmHydrationKeepsTheDeclaredDefaultConnection(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $this->assertNotNull($this->repository()->findByKey($tenant->id));
        config()->set(
            'tenancy.tenant_model',
            TenantRepositoryDefaultConnectionTestTenant::class,
        );
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('getDefaultConnection')->never();
        $database->expects('connection')->never();
        $repository = new TenantRepository(
            $this->app->make(TenancyCache::class),
            $this->app->make(ConfigRepository::class),
            $database,
            $this->app->make(TenantBindingFieldFormatter::class),
        );

        $hydrated = $repository->findByKey($tenant->id);

        $this->assertNotNull($hydrated);
        $this->assertSame(
            config('database.default'),
            $hydrated->getConnectionName(),
        );
    }

    /**
     * Assert domain creation clears a cached hostname miss.
     */
    public function testDomainCreationInvalidatesHostnameMiss(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();

        $this->assertNull(
            $repository->findByHostname('app.acme.test'),
        );
        $this->assertNotNull(
            $this->cache()->get(
                $repository->domainCacheKey('app.acme.test'),
            ),
        );

        $this->domain($tenant, 'app.acme.test');

        $this->assertNotNull(
            $repository->findByHostname('app.acme.test'),
        );
    }

    public function testDomainCounterCanDisableACachedHostname(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $domain = $this->domain($tenant, 'verified.acme.test');
        $repository = $this->repository();
        $this->assertNotNull($repository->findByHostname('verified.acme.test'));

        $this->app->make(TenancyManager::class)->forTenant($tenant, function () use ($domain): void {
            $domain->increment('verification_failures', 1, ['disabled_at' => now()]);
        });

        $this->assertNull($repository->findByHostname('verified.acme.test'));
    }

    /**
     * Assert domain rename invalidates both hostname spellings.
     */
    public function testDomainRenameInvalidatesOldAndNewHostnames(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $domain = $this->domain($tenant, 'old.acme.test');
        $repository = $this->repository();
        $oldKey = $repository->domainCacheKey('old.acme.test');
        $newKey = $repository->domainCacheKey('new.acme.test');
        $repository->findByHostname('old.acme.test');
        $repository->findByHostname('new.acme.test');

        $this->app->make(TenantDomainManager::class)->rename(
            $domain,
            'new.acme.test',
        );

        $this->assertNull($this->cache()->get($oldKey));
        $this->assertNull($this->cache()->get($newKey));
    }

    /**
     * Assert domain type changes invalidate both primary-hostname facts.
     */
    public function testDomainTypeChangeInvalidatesOldAndNewPrimaryHostnames(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $domain = $this->domain($tenant, 'app.acme.test');
        $repository = $this->repository();
        $oldKey = $repository->primaryHostnameCacheKey(
            $tenant->id,
            'app',
        );
        $newKey = $repository->primaryHostnameCacheKey(
            $tenant->id,
            'central',
        );
        $repository->primaryHostname($tenant->id, 'app');
        $repository->primaryHostname($tenant->id, 'central');

        $this->app->make(TenantDomainManager::class)->changeType(
            $domain,
            'central',
        );

        $this->assertNull($this->cache()->get($oldKey));
        $this->assertNull($this->cache()->get($newKey));
    }

    /**
     * Assert domain deletion invalidates its old cache facts.
     */
    public function testDomainDeletionInvalidatesOldCacheFacts(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $domain = $this->domain($tenant, 'app.acme.test');
        $repository = $this->repository();
        $domainKey = $repository->domainCacheKey('app.acme.test');
        $primaryKey = $repository->primaryHostnameCacheKey(
            $tenant->id,
            'app',
        );
        $repository->findByHostname('app.acme.test');
        $repository->primaryHostname($tenant->id, 'app');

        $this->app->make(TenantDomainManager::class)->remove($domain);

        $this->assertNull($this->cache()->get($domainKey));
        $this->assertNull($this->cache()->get($primaryKey));
    }

    /**
     * Assert rolled-back domain updates preserve committed cache facts.
     */
    public function testDomainRollbackPreservesCommittedCacheFacts(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $domain = $this->domain($tenant, 'old.acme.test');
        $repository = $this->repository();
        $request = Request::create('https://old.acme.test/');
        $oldKey = $repository->domainCacheKey('old.acme.test');
        $newKey = $repository->domainCacheKey('new.acme.test');
        $oldBefore = $repository->findByHostname('old.acme.test', $request);
        $this->assertNotNull($oldBefore);
        $repository->findByHostname('new.acme.test');
        $connection = $domain->getConnection();
        $connection->beginTransaction();

        try {
            $this->app->make(TenantDomainManager::class)->rename(
                $domain,
                'new.acme.test',
            );

            $this->assertNull($repository->findByHostname('old.acme.test', $request));
        } finally {
            $connection->rollBack();
        }

        $this->assertNotNull($this->cache()->get($oldKey));
        $this->assertNotNull($this->cache()->get($newKey));
        $this->assertSame($oldBefore, $repository->findByHostname('old.acme.test', $request));
        $this->assertNotNull(
            $repository->findByHostname('old.acme.test'),
        );
        $this->assertNull(
            $repository->findByHostname('new.acme.test'),
        );
    }

    /**
     * Assert lifecycle transitions invalidate the cached tenant snapshot.
     */
    public function testLifecycleTransitionInvalidatesTenantSnapshot(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $cacheKey = $repository->tenantCacheKey($tenant->id);
        $repository->findByKey($tenant->id);

        $this->app->make(SuspendTenant::class)->handle($tenant);

        $this->assertNull($this->cache()->get($cacheKey));
        $this->assertSame(
            TenantStatus::Suspended,
            $repository->findByKey($tenant->id)?->getTenantStatus(),
        );
    }

    /**
     * Assert database numeric coercion cannot create a binding alias.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testRejectsNumericBindingAliases(): void
    {
        $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertNull(
            $repository->findByColumn('binding_number', '01'),
        );
        $queriesAfterColdLookup = count($connection->getQueryLog());
        $this->assertNull(
            $repository->findByColumn('binding_number', '01'),
        );

        $this->assertSame(1, $queriesAfterColdLookup);
        $this->assertSame(
            $queriesAfterColdLookup,
            count($connection->getQueryLog()),
        );
    }

    /**
     * Assert stale positive mappings repair through the current snapshot.
     */
    public function testRepairsAStalePositiveBindingMapping(): void
    {
        $tenant = $this->tenant('acme', 'old-code', 1);
        $repository = $this->repository();
        $oldKey = $repository->bindingCacheKey(
            'binding_code',
            'old-code',
        );

        $this->assertNotNull($repository->findByColumn('binding_code', 'old-code'));
        $stale = $this->cache()->get($oldKey);
        $this->assertNotNull($stale);
        $tenant->binding_code = 'new-code';
        $tenant->save();
        $this->cache()->put($oldKey, $stale, 300);

        $this->assertNull(
            $repository->findByColumn('binding_code', 'old-code'),
        );
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $this->assertNull($repository->findByColumn('binding_code', 'old-code'));
        $this->assertSame([], $connection->getQueryLog());
        $this->assertTrue(
            $tenant->is(
                $repository->findByColumn(
                    'binding_code',
                    'new-code',
                ),
            ),
        );
    }

    /**
     * Assert creation clears a cached negative binding result.
     */
    public function testCreationInvalidatesPhysicalBindingMappings(): void
    {
        $repository = $this->repository();
        $key = $repository->bindingCacheKey(
            'binding_code',
            'new-code',
        );
        $this->cache()->put($key, false, 300);
        $tenant = $this->tenant('acme', 'new-code', 1);

        $this->assertTrue(
            $tenant->is(
                $repository->findByColumn(
                    'binding_code',
                    'new-code',
                ),
            ),
        );
    }

    /**
     * Assert updates invalidate old and new mappings only after commit.
     */
    public function testRecentlyCreatedInstanceInvalidatesDirtyMappingsAfterCommit(): void
    {
        $tenant = $this->tenant('acme', 'old-code', 1);
        $repository = $this->repository();
        $oldKey = $repository->bindingCacheKey(
            'binding_code',
            'old-code',
        );
        $repository->findByColumn('binding_code', 'old-code');
        $newKey = $repository->bindingCacheKey(
            'binding_code',
            'new-code',
        );
        $this->assertNull($repository->findByColumn('binding_code', 'new-code'));

        $tenant->binding_code = 'new-code';
        $tenant->save();

        $this->assertNull($this->cache()->get($oldKey));
        $this->assertNull($this->cache()->get($newKey));
        $this->assertNull(
            $repository->findByColumn('binding_code', 'old-code'),
        );
        $this->assertTrue(
            $tenant->is(
                $repository->findByColumn(
                    'binding_code',
                    'new-code',
                ),
            ),
        );
    }

    /**
     * Assert an outer rollback preserves the committed binding mappings.
     */
    public function testRollbackDoesNotInvalidateBindingMappings(): void
    {
        $tenant = $this->tenant('acme', 'old-code', 1);
        $repository = $this->repository();
        $repository->findByColumn('binding_code', 'old-code');
        $newKey = $repository->bindingCacheKey(
            'binding_code',
            'new-code',
        );
        $this->assertNull($repository->findByColumn('binding_code', 'new-code'));
        $connection = $tenant->getConnection();

        $connection->beginTransaction();

        try {
            $tenant->binding_code = 'new-code';
            $this->assertTrue($tenant->save());
        } finally {
            $connection->rollBack();
        }

        $this->assertTrue(
            $tenant->is(
                $repository->findByColumn(
                    'binding_code',
                    'old-code',
                ),
            ),
        );
        $this->assertNotNull($this->cache()->get($newKey));
    }

    /**
     * Assert unrelated saves leave physical binding mappings intact.
     */
    public function testUnrelatedSavesDoNotInvalidateBindingMappings(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $key = $repository->bindingCacheKey(
            'binding_code',
            'acme-code',
        );
        $repository->findByColumn('binding_code', 'acme-code');

        $binding = $this->cache()->get($key);
        $this->assertNotNull($binding);
        $tenant->name = 'Renamed';
        $tenant->save();

        $this->assertSame($binding, $this->cache()->get($key));
    }

    /**
     * Assert an already-absent key is normal idempotent invalidation.
     */
    public function testAbsentInvalidationIsNotReported(): void
    {
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->never();
        $cache = new TenancyCache(
            $this->app->make(CacheFactory::class),
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(ModelCacheCoordinator::class),
        );
        $repository = new TenantRepository(
            $cache,
            $this->app->make(ConfigRepository::class),
            $this->app->make(DatabaseManager::class),
            $this->app->make(TenantBindingFieldFormatter::class),
        );

        $repository->forgetMany(['absent']);
    }

    /**
     * Return the tenant repository.
     */
    private function repository(): TenantRepository
    {
        return $this->app->make(TenantRepository::class);
    }

    /**
     * Return the tenancy cache store.
     */
    private function cache(): CacheRepository
    {
        return $this->app
            ->make(CacheFactory::class)
            ->store('array');
    }

    /**
     * Create a tenant fixture.
     */
    private function tenant(
        string $slug,
        string $bindingCode,
        int $bindingNumber,
        ?string $id = null,
    ): TenantRepositoryTestTenant {
        $attributes = [
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
            'binding_code' => $bindingCode,
            'binding_number' => $bindingNumber,
        ];

        if ($id !== null) {
            $attributes['id'] = $id;
        }

        return TenantRepositoryTestTenant::create($attributes);
    }

    /**
     * Create a serving primary domain fixture.
     */
    private function domain(
        TenantRepositoryTestTenant $tenant,
        string $hostname,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantDomain => TenantDomain::factory()
                ->verified()
                ->validated()
                ->activated()
                ->primary()
                ->create(['domain' => $hostname]),
        );
    }
}

class TenantRepositoryTestTenant extends Tenant
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'tenants';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'id',
        'name',
        'slug',
        'status',
        'settings',
        'archived_at',
        'purge_eligible_at',
        'imported_manifest_hash',
        'binding_code',
        'binding_number',
        '2024',
    ];
}

class TenantRepositoryDefaultConnectionTestTenant extends TenantRepositoryTestTenant
{
    /**
     * The connection name for the model.
     */
    protected UnitEnum|string|null $connection = 'testing';
}
