<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use UnitEnum;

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
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();
        $repository->findByKey($tenant->id);
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertNull($repository->findByKey(strtoupper($tenant->id)));
        $this->assertNull(
            $repository->findByKey(str_replace('-', '', $tenant->id)),
        );
        $this->assertNull(
            $repository->findByKey((string) Str::uuid()),
        );
        $this->assertSame([], $connection->getQueryLog());
    }

    /**
     * Assert tenant creation clears a cached canonical-key miss.
     */
    public function testCreationInvalidatesCanonicalKeyMiss(): void
    {
        $key = (string) Str::uuid7();
        $repository = $this->repository();

        $this->assertNull($repository->findByKey($key));
        $this->assertFalse(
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

    /**
     * Assert a physical binding mapping feeds the warm tenant snapshot.
     */
    public function testPhysicalBindingMappingIsWarmAfterOneQuery(): void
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
        $this->assertSame(
            $tenant->id,
            $this->cache()->get(
                $repository->bindingCacheKey(
                    'binding_code',
                    'acme-code',
                ),
            ),
        );
        $this->assertIsArray(
            $this->cache()->get(
                $repository->tenantCacheKey($tenant->id),
            ),
        );
        $second = $repository->findByColumn(
            'binding_code',
            'acme-code',
        );

        $this->assertTrue($tenant->is($first));
        $this->assertNotNull($second);
        $this->assertTrue($tenant->is($second));
        $this->assertSame(1, $queriesAfterColdLookup);
        $this->assertSame(
            $queriesAfterColdLookup,
            count($connection->getQueryLog()),
        );
        $this->assertNotSame($first, $second);
    }

    /**
     * Assert a cold hostname query fills both warm cache records.
     */
    public function testHostnameLookupIsWarmAfterOneJoinedQuery(): void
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

        $this->assertIsArray(
            $this->cache()->get(
                $repository->domainCacheKey('app.acme.test'),
            ),
        );
        $this->assertIsArray(
            $this->cache()->get(
                $repository->tenantCacheKey($tenant->id),
            ),
        );

        $secondDomain = $repository->findByHostname('app.acme.test');
        $this->assertNotNull($secondDomain);
        $secondTenant = $repository->findByKey($secondDomain->tenantKey);

        $this->assertSame(1, $queriesAfterColdLookup);
        $this->assertSame(
            $queriesAfterColdLookup,
            count($connection->getQueryLog()),
        );
        $this->assertNotSame($firstDomain, $secondDomain);
        $this->assertNotNull($firstTenant);
        $this->assertNotNull($secondTenant);
        $this->assertNotSame($firstTenant, $secondTenant);
    }

    /**
     * Assert malformed domain records fall through and repair from the database.
     *
     * @param array<string, mixed> $cached
     */
    #[DataProvider('malformedDomainCacheRecordProvider')]
    public function testMalformedDomainCacheRecordFallsThroughAndRepairs(
        array $cached,
    ): void {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $this->domain($tenant, 'app.acme.test');
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $repository = $this->repositoryReportingTo($exceptions);
        $cacheKey = $repository->domainCacheKey('app.acme.test');
        $cached['tenant_key'] = $tenant->id;
        $this->cache()->put($cacheKey, $cached, 300);
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $record = $repository->findByHostname('app.acme.test');

        $this->assertNotNull($record);
        $this->assertSame($tenant->id, $record->tenantKey);
        $this->assertSame(1, count($connection->getQueryLog()));
        $this->assertSame([
            'hostname' => 'app.acme.test',
            'tenant_key' => $tenant->id,
            'role' => 'app',
            'is_primary' => true,
            'canonical_behavior' => 'serve',
        ], $this->cache()->get($cacheKey));
    }

    /**
     * Provide malformed domain cache records.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedDomainCacheRecordProvider(): iterable
    {
        $valid = [
            'hostname' => 'app.acme.test',
            'tenant_key' => 'replaced-by-test',
            'role' => 'app',
            'is_primary' => true,
            'canonical_behavior' => 'serve',
        ];
        $missingRole = $valid;
        unset($missingRole['role']);

        yield 'missing field' => [$missingRole];
        yield 'additional field' => [[...$valid, 'future' => true]];
        yield 'non-boolean primary flag' => [[
            ...$valid,
            'is_primary' => 1,
        ]];
        yield 'invalid canonical behavior' => [[
            ...$valid,
            'canonical_behavior' => 'invalid',
        ]];
    }

    /**
     * Assert a cached domain record cannot establish tenancy for another host.
     */
    public function testForeignHostnameDomainCacheRecordFallsThroughAndRepairs(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $foreign = $this->tenant('other', 'other-code', 2);
        $this->domain($tenant, 'app.acme.test');
        $this->domain($foreign, 'app.other.test');
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $repository = $this->repositoryReportingTo($exceptions);
        $foreignCacheKey = $repository->domainCacheKey('app.other.test');
        $this->assertNotNull(
            $repository->findByHostname('app.other.test'),
        );
        $foreignRecord = $this->cache()->get($foreignCacheKey);
        $this->assertIsArray($foreignRecord);
        $cacheKey = $repository->domainCacheKey('app.acme.test');
        $this->cache()->put($cacheKey, $foreignRecord, 300);
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $record = $repository->findByHostname('app.acme.test');

        $this->assertNotNull($record);
        $this->assertSame('app.acme.test', $record->hostname);
        $this->assertSame($tenant->id, $record->tenantKey);
        $this->assertSame(1, count($connection->getQueryLog()));
        $this->assertSame([
            'hostname' => 'app.acme.test',
            'tenant_key' => $tenant->id,
            'role' => 'app',
            'is_primary' => true,
            'canonical_behavior' => 'serve',
        ], $this->cache()->get($cacheKey));
    }

    /**
     * Assert invalid tenant snapshots cannot establish the wrong tenant.
     */
    #[DataProvider('invalidTenantSnapshotProvider')]
    public function testInvalidTenantSnapshotFallsThroughAndRepairs(
        bool $foreignIdentity,
    ): void {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $foreign = $this->tenant('other', 'other-code', 2);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $repository = $this->repositoryReportingTo($exceptions);
        $cacheKey = $repository->tenantCacheKey($tenant->id);
        $cached = $foreignIdentity
            ? $foreign->getRawOriginal()
            : $tenant->getRawOriginal();

        if (! $foreignIdentity) {
            unset($cached['id']);
        }

        $this->cache()->put($cacheKey, $cached, 300);
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $resolved = $repository->findByKey($tenant->id);

        $this->assertNotNull($resolved);
        $this->assertSame($tenant->id, $resolved->getTenantKey());
        $this->assertSame(1, count($connection->getQueryLog()));
        $this->assertSame(
            $tenant->id,
            $this->cache()->get($cacheKey)['id'] ?? null,
        );
    }

    /**
     * Provide invalid tenant snapshots.
     *
     * @return iterable<string, array{bool}>
     */
    public static function invalidTenantSnapshotProvider(): iterable
    {
        yield 'foreign identity' => [true];
        yield 'missing identity' => [false];
    }

    /**
     * Assert warm hydration pins the effective connection without borrowing one.
     */
    public function testWarmHydrationDoesNotBorrowAConnection(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $this->cache()->put(
            $this->repository()->tenantCacheKey($tenant->id),
            $tenant->getRawOriginal(),
            300,
        );
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('getDefaultConnection')
            ->returns('sqlite');
        $database->expects('connection')->never();
        $repository = new TenantRepository(
            $this->app->make(TenancyCache::class),
            $this->app->make(ConfigRepository::class),
            $this->app->make(ExceptionHandler::class),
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
        $this->cache()->put(
            $this->repository()->tenantCacheKey($tenant->id),
            $tenant->getRawOriginal(),
            300,
        );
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
            $this->app->make(ExceptionHandler::class),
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
     * Assert a matched landlord without a domain fails as an internal contradiction.
     */
    public function testLandlordBoundaryRejectsMissingRegistrableDomain(): void
    {
        $this->expectException(TenancyException::class);
        $this->expectExceptionMessage(
            'surface matcher held no landlord registrable domain',
        );

        $this->repository()->ensureLandlordDomainIsAvailable(null);
    }

    /**
     * Assert landlord-boundary checks always read authoritative domain state.
     */
    public function testLandlordBoundaryLookupIsUncached(): void
    {
        $tenant = $this->tenant('acme', 'acme-code', 1);
        $repository = $this->repository();

        $repository->ensureLandlordDomainIsAvailable('example.com');

        DB::table('tenant_domains')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->id,
            'domain' => 'acme.example.com',
            'registrable_domain' => 'example.com',
            'type' => 'app',
            'primary_slot' => 'domain:acme',
            'canonical_behavior' => 'serve',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $repository->ensureLandlordDomainIsAvailable('example.com');
            $this->fail('The landlord-domain collision was not rejected.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                'must not be used by any tenant_domains row',
                $exception->getMessage(),
            );
        }

        DB::table('tenant_domains')->delete();

        $repository->ensureLandlordDomainIsAvailable('example.com');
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
        $this->assertFalse(
            $this->cache()->get(
                $repository->domainCacheKey('app.acme.test'),
            ),
        );

        $this->domain($tenant, 'app.acme.test');

        $this->assertNotNull(
            $repository->findByHostname('app.acme.test'),
        );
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
        $oldKey = $repository->domainCacheKey('old.acme.test');
        $newKey = $repository->domainCacheKey('new.acme.test');
        $repository->findByHostname('old.acme.test');
        $repository->findByHostname('new.acme.test');
        $connection = $domain->getConnection();
        $connection->beginTransaction();

        try {
            $this->app->make(TenantDomainManager::class)->rename(
                $domain,
                'new.acme.test',
            );
        } finally {
            $connection->rollBack();
        }

        $this->assertIsArray($this->cache()->get($oldKey));
        $this->assertFalse($this->cache()->get($newKey));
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

        $tenant->binding_code = 'new-code';
        $tenant->save();
        $this->cache()->put($oldKey, $tenant->id, 300);

        $this->assertNull(
            $repository->findByColumn('binding_code', 'old-code'),
        );
        $this->assertFalse($this->cache()->get($oldKey));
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
        $this->cache()->put($newKey, false, 300);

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
        $this->cache()->put($newKey, false, 300);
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
        $this->assertFalse($this->cache()->get($newKey));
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

        $tenant->name = 'Renamed';
        $tenant->save();

        $this->assertSame($tenant->id, $this->cache()->get($key));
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
        );
        $repository = new TenantRepository(
            $cache,
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(DatabaseManager::class),
            $this->app->make(TenantBindingFieldFormatter::class),
        );

        $repository->forgetMany(['absent']);
    }

    /**
     * Assert invalidation backend exceptions remain visible.
     */
    public function testInvalidationBackendExceptionsAreReported(): void
    {
        $failure = new RuntimeException('Cache unavailable.');
        $cache = Double::for(CacheRepository::class)->strict();
        $cache->expects('forget')
            ->with('failing')
            ->throws($failure);
        $factory = Double::for(CacheFactory::class)->strict();
        $factory->expects('store')
            ->with('array')
            ->returns($cache);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::same($failure));
        $tenancyCache = new TenancyCache(
            $factory,
            $this->app->make(ConfigRepository::class),
            $exceptions,
        );
        $repository = new TenantRepository(
            $tenancyCache,
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(DatabaseManager::class),
            $this->app->make(TenantBindingFieldFormatter::class),
        );

        $repository->forgetMany(['failing']);
    }

    /**
     * Return the tenant repository.
     */
    private function repository(): TenantRepository
    {
        return $this->app->make(TenantRepository::class);
    }

    /**
     * Return a tenant repository using the given exception handler.
     */
    private function repositoryReportingTo(ExceptionHandler $exceptions): TenantRepository
    {
        $cache = new TenancyCache(
            $this->app->make(CacheFactory::class),
            $this->app->make(ConfigRepository::class),
            $exceptions,
        );

        return new TenantRepository(
            $cache,
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(DatabaseManager::class),
            $this->app->make(TenantBindingFieldFormatter::class),
        );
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
    ];
}

class TenantRepositoryDefaultConnectionTestTenant extends TenantRepositoryTestTenant
{
    /**
     * The connection name for the model.
     */
    protected UnitEnum|string|null $connection = 'testing';
}
