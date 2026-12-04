<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantAccessGrantTest;

use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantAccessGrantException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\TenantAccessGrantRepository;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

#[WithConfig('database.default', 'testing')]
class TenantAccessGrantTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('cache.default', 'array');
        $app->make('config')->set([
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
    }

    /**
     * Prepare access-grant fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('grant_subjects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tenant_access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->uuidMorphs('subject');
            $table->string('grant_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'subject_type', 'subject_id']);
        });
    }

    /**
     * Assert the manager owns the complete access-grant lifecycle.
     */
    #[Group('tenancy-security-invariant-access-grant-source')]
    public function testManagerOwnsGrantLifecycle(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);

        $grant = $manager->grant($subject, $tenant, 'owner');
        $sameGrant = $manager->grant($subject, $tenant, 'owner');

        $this->assertSame($grant->id, $sameGrant->id);
        $this->assertTrue($subject->belongsToTenant($tenant));
        $this->assertSame('owner', $subject->grantTypeFor($tenant));
        $this->assertTrue($subject->hasGrantType($tenant, 'owner'));

        $manager->changeType($subject, $tenant, 'staff');

        $this->assertSame('staff', $subject->grantTypeFor($tenant));

        $manager->deactivate($subject, $tenant);

        $this->assertFalse($subject->belongsToTenant($tenant));

        $manager->activate($subject, $tenant);

        $this->assertTrue($subject->belongsToTenant($tenant));

        $manager->revoke($subject, $tenant);

        $this->assertFalse($subject->belongsToTenant($tenant));
    }

    /**
     * Assert ordinary grant mutations establish the target without inheriting bypass.
     */
    public function testManagerMutatesUnderTargetTenantAndRestoresCaller(): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $observed = false;

        TenantAccessGrant::creating(
            function () use ($target, $tenancy, &$observed): void {
                $observed = true;

                $this->assertSame($target->id, $tenancy->tenantKey());
                $this->assertFalse($tenancy->isBypassed());
            },
        );

        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $target, 'owner');

        $this->assertTrue($observed);
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert archived tenants reject every ordinary grant mutation before SQL.
     */
    public function testManagerRejectsArchivedTenantMutationsBeforeSql(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant, 'owner');
        $this->archiveTenant($tenant);

        $this->assertFrozenGrantMutationsRejected(
            $tenant,
            $subject,
            TenantArchivedException::class,
            'archived',
        );
    }

    /**
     * Assert incomplete import shells reject every ordinary grant mutation before SQL.
     */
    public function testManagerRejectsImportShellMutationsBeforeSql(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant, 'owner');
        $this->freezeAsImportShell($tenant);

        $this->assertFrozenGrantMutationsRejected(
            $tenant,
            $subject,
            TenantLifecycleException::class,
            'incomplete import shell',
        );
    }

    /**
     * Assert an alternate tenant contract cannot hide stored import provenance.
     */
    public function testManagerResolvesAlternateTenantContractBeforeReadingProvenance(): void
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($subject, $tenant, 'owner');
        $this->freezeAsImportShell($tenant);

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('incomplete import shell');

        $manager->grant(
            $subject,
            new GrantTenantContractStub($tenant),
            'owner',
        );
    }

    /**
     * Assert subject cleanup remains lifecycle-blind across frozen tenants.
     */
    #[Group('tenancy-security-invariant-access-grant-source')]
    public function testManagerRevokesEverySubjectGrantAcrossFrozenTenants(): void
    {
        $archived = $this->tenant('archived');
        $importShell = Tenant::create([
            'name' => 'Import',
            'slug' => 'import',
            'status' => TenantStatus::Provisioning,
            'settings' => [],
        ]);
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($subject, $archived, 'owner');
        $manager->grant($subject, $importShell, 'owner');
        $this->archiveTenant($archived);
        $this->freezeAsImportShell($importShell);

        $this->assertSame(2, $manager->revokeAllForSubject($subject));
        $this->assertSame(
            0,
            $this->app->make(TenancyManager::class)->withoutTenantScope(
                fn (): int => TenantAccessGrant::query()->count(),
            ),
        );
    }

    /**
     * Assert a different grant type is never treated as an idempotent grant.
     */
    public function testManagerRejectsConflictingGrantType(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($subject, $tenant, 'owner');

        $this->expectException(TenantAccessGrantException::class);
        $this->expectExceptionMessage('already exists');

        $manager->grant($subject, $tenant, 'staff');
    }

    /**
     * Assert a competing matching grant is returned after a unique race.
     */
    public function testManagerRecoversFromConcurrentMatchingGrant(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $existing = $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant, 'owner');

        $grant = $this->concurrentGrantManager()
            ->grant($subject, $tenant, 'owner');

        $this->assertSame($existing->id, $grant->id);
    }

    /**
     * Assert non-unique database failures are never mistaken for grant races.
     */
    public function testManagerPropagatesNonUniqueQueryFailures(): void
    {
        $this->app->make('config')->set(
            'tenancy.access_grants.model',
            MissingTableTenantAccessGrant::class,
        );

        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);

        $this->expectException(QueryException::class);

        $this->concurrentGrantManager()->grant($subject, $tenant, 'owner');
    }

    /**
     * Assert an absent idempotent revoke repairs stale cache after commit.
     */
    public function testAbsentRevokeForgetsStaleCacheAfterOutermostCommit(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $staleRecord = [
            'grant_type' => 'owner',
            'is_active' => true,
        ];
        $cache->put($cacheKey, $staleRecord, 300);
        $connection = (new TenantAccessGrant)->getConnection();

        $connection->transaction(function () use (
            $cache,
            $cacheKey,
            $staleRecord,
            $subject,
            $tenant,
        ): void {
            $this->app
                ->make(TenantAccessGrantManager::class)
                ->revoke($subject, $tenant);

            $this->assertSame($staleRecord, $cache->get($cacheKey));
        });

        $this->assertNull($cache->get($cacheKey));
    }

    /**
     * Assert an absent revoke never invalidates cache when its outer transaction rolls back.
     */
    public function testAbsentRevokeKeepsStaleCacheAfterOutermostRollback(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $staleRecord = [
            'grant_type' => 'owner',
            'is_active' => true,
        ];
        $cache->put($cacheKey, $staleRecord, 300);
        $connection = (new TenantAccessGrant)->getConnection();

        try {
            $connection->transaction(function () use (
                $cache,
                $cacheKey,
                $staleRecord,
                $subject,
                $tenant,
            ): never {
                $this->app
                    ->make(TenantAccessGrantManager::class)
                    ->revoke($subject, $tenant);

                $this->assertSame($staleRecord, $cache->get($cacheKey));

                throw new GrantTransactionRollback;
            });
        } catch (GrantTransactionRollback) {
        }

        $this->assertSame($staleRecord, $cache->get($cacheKey));
    }

    public function testEventfulDeletionInvalidatesAfterCommitWithoutLoadingTheSubject(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $grant = $this->app->make(TenantAccessGrantManager::class)->grant($subject, $tenant);
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $this->assertNotNull($repository->find($subject, $tenant));
        $cached = $cache->get($cacheKey);
        $subject->delete();
        $failure = new GrantTransactionRollback;

        try {
            $grant->getConnection()->transaction(function () use ($tenancy, $grant, $cache, $cacheKey, $cached, $failure): void {
                $tenancy->withoutTenantScope(fn () => $grant->delete());
                $this->assertSame($cached, $cache->get($cacheKey));

                throw $failure;
            });
            $this->fail('The deletion should roll back.');
        } catch (GrantTransactionRollback $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($cached, $cache->get($cacheKey));
        $this->assertDatabaseHas('tenant_access_grants', ['id' => $grant->id]);
        $this->assertNotNull($repository->find($subject, $tenant));

        $tenancy->withoutTenantScope(function () use ($grant): void {
            $persisted = TenantAccessGrant::findOrFail($grant->id);
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $persisted->delete();
                $this->assertCount(1, DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
            }
        });

        $this->assertNull($cache->get($cacheKey));
        $this->assertNull($repository->find($subject, $tenant));
    }

    public function testPurgingAndRecreatingATenantDoesNotRestoreCachedAccess(): void
    {
        config()->set('tenancy.schema.global_tables', [
            ...config()->array('tenancy.schema.global_tables'),
            'grant_subjects',
        ]);
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'tenant_access_grants',
            'morph' => 'subject',
            'alias' => GrantSubject::class,
            'target_table' => 'grant_subjects',
            'target_key' => 'id',
            'compatibility_columns' => ['name'],
        ]]);
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($subject, $tenant);
        $manager->grant($subject, $other);
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $this->assertNotNull($repository->find($subject, $tenant));
        $this->assertNotNull($repository->find($subject, $other));
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $this->assertIsArray($cache->get($cacheKey));
        $this->archiveTenant($tenant);
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $this->app->instance(TenantExternalStatePurger::class, $externalState);

        $result = $this->app->make(TenantPurger::class)->purge(
            $tenant->id,
            (string) Str::uuid7(),
            initial: true,
        );

        $this->assertTrue($result->completed);
        $this->assertNull($cache->get($cacheKey));
        $this->assertNotNull($repository->find($subject, $other));
        $this->assertDatabaseHas('grant_subjects', ['id' => $subject->id]);
        Tenant::create([
            'id' => $tenant->id,
            'name' => 'Recreated',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
        $this->assertNull($repository->find($subject, $tenant));
        CoroutineContext::forget(TenantAccessGrantRepository::MEMO_CONTEXT_KEY);
        $this->assertNull($repository->find($subject, $tenant));
    }

    /**
     * Assert directly tenant-owned models cannot also use access grants.
     */
    public function testManagerRejectsDirectlyOwnedSubjects(): void
    {
        Schema::create('directly_owned_subjects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
            $table->timestamps();
        });

        $tenant = $this->tenant('acme');
        $subject = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): DirectlyOwnedSubject => DirectlyOwnedSubject::create([
                'name' => 'Taylor',
            ]),
        );

        $this->expectException(TenantAccessGrantException::class);
        $this->expectExceptionMessage('cannot receive a global access grant');

        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant);
    }

    /**
     * Assert access-grant identity cannot be transferred by ordinary model writes.
     */
    public function testGrantIdentityIsImmutable(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $grant = $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant);
        $grant->tenant_id = $other->id;

        $this->expectException(TenantAccessGrantException::class);
        $this->expectExceptionMessage('cannot change its tenant or subject');

        $this->app->make(TenancyManager::class)->withoutTenantScope(
            fn (): bool => $grant->save(),
        );
    }

    /**
     * Assert malformed truthy cache data cannot grant access.
     */
    #[Group('tenancy-security-invariant-access-grant-source')]
    public function testMalformedTruthyCacheRecordFallsBackAndRepairs(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($subject, $tenant, 'owner');
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $repository = $this->repositoryReportingTo($exceptions);
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cache->put($cacheKey, [
            'grant_type' => 'spoofed',
            'is_active' => 'false',
        ], 300);

        $record = $repository->find($subject, $tenant);

        $this->assertSame('owner', $record?->grantType);
        $this->assertSame([
            'grant_type' => 'owner',
            'is_active' => true,
        ], $cache->get($cacheKey));
    }

    /**
     * Assert malformed inactive data stays denied across memoized reads.
     */
    #[Group('tenancy-security-invariant-access-grant-source')]
    public function testMalformedFalsyCacheRecordNeverBecomesSameCoroutineGrant(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report');
        $repository = $this->repositoryReportingTo($exceptions);
        $cacheKey = $repository->cacheKey($tenant->id, $subject);
        $cache = $this->app->make(CacheFactory::class)->store('array');
        $cache->put($cacheKey, [
            'grant_type' => 'owner',
            'is_active' => false,
        ], 300);

        $this->assertFalse($subject->belongsToTenant($tenant));
        $this->assertFalse($subject->belongsToTenant($tenant));
        $this->assertFalse($cache->get($cacheKey));
    }

    /**
     * Assert forgetting an already-absent pair is not an error.
     */
    public function testForgettingAbsentCacheRecordDoesNotReportFailure(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->never();
        $repository = $this->repositoryReportingTo($exceptions);

        $repository->forget($tenant->id, $subject);
    }

    /**
     * Assert provider lookup scopes use the current tenant and active grant.
     */
    public function testGrantScopesUseCurrentTenant(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $owner = GrantSubject::create(['name' => 'Owner']);
        $staff = GrantSubject::create(['name' => 'Staff']);
        $other = GrantSubject::create(['name' => 'Other']);
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $manager->grant($owner, $tenant, 'owner');
        $manager->grant($staff, $tenant, 'staff');
        $manager->grant($other, $otherTenant, 'owner');

        $ids = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): array => GrantSubject::query()
                ->whereHasGrantForCurrentTenant()
                ->orderBy('name')
                ->pluck('id')
                ->all(),
        );
        $ownerIds = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): array => GrantSubject::query()
                ->ofGrantType('owner')
                ->pluck('id')
                ->all(),
        );

        $this->assertSame([$owner->id, $staff->id], $ids);
        $this->assertSame([$owner->id], $ownerIds);
    }

    /**
     * Assert provider lookup scopes fail without tenant context.
     */
    public function testGrantScopesFailWithoutTenantContext(): void
    {
        $this->expectException(TenantContextMissingException::class);

        GrantSubject::query()->whereHasGrantForCurrentTenant()->get();
    }

    /**
     * Assert pair caching avoids a second database query after memo reset.
     */
    public function testGrantPairCacheAvoidsRepeatedDatabaseQueries(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant, 'owner');
        $repository = $this->app->make(TenantAccessGrantRepository::class);
        $connection = (new TenantAccessGrant)->getConnection();
        CoroutineContext::forget(TenantAccessGrantRepository::MEMO_CONTEXT_KEY);
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $first = $repository->find($subject, $tenant);
        $queriesAfterMiss = count($connection->getQueryLog());
        CoroutineContext::forget(TenantAccessGrantRepository::MEMO_CONTEXT_KEY);
        $second = $repository->find($subject, $tenant);

        $this->assertSame('owner', $first?->grantType);
        $this->assertSame('owner', $second?->grantType);
        $this->assertSame(
            $queriesAfterMiss,
            count($connection->getQueryLog()),
        );
    }

    /**
     * Assert cache failures fall through to the authoritative database.
     */
    public function testGrantReadsRemainAvailableDuringCacheFailure(): void
    {
        $tenant = $this->tenant('acme');
        $subject = GrantSubject::create(['name' => 'Taylor']);
        $this->app
            ->make(TenantAccessGrantManager::class)
            ->grant($subject, $tenant, 'owner');
        $cache = Double::for(CacheRepository::class)->strict();
        $cache->expects('get')->throws(
            new RuntimeException('Cache unavailable.'),
        );
        $cache->expects('put')->throws(
            new RuntimeException('Cache unavailable.'),
        );
        $factory = Double::for(CacheFactory::class)->strict();
        $factory->expects('store')->times(2)->returns($cache);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->times(2);
        $tenancyCache = new TenancyCache(
            $factory,
            $this->app->make(ConfigRepository::class),
            $exceptions,
        );
        $repository = new TenantAccessGrantRepository(
            $tenancyCache,
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(TenancyManager::class),
        );
        CoroutineContext::forget(TenantAccessGrantRepository::MEMO_CONTEXT_KEY);

        $record = $repository->find($subject, $tenant);

        $this->assertSame('owner', $record?->grantType);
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
     * Move a tenant into its archived write-frozen state.
     */
    protected function archiveTenant(Tenant $tenant): void
    {
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now();
            $tenant->save();
        });
    }

    /**
     * Mark a provisioning tenant as an incomplete import shell.
     */
    protected function freezeAsImportShell(Tenant $tenant): void
    {
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->imported_manifest_hash = str_repeat('a', 32);
            $tenant->save();
        });
    }

    /**
     * Assert every ordinary grant mutation fails before reaching the database.
     *
     * @param class-string<Throwable> $exceptionClass
     */
    protected function assertFrozenGrantMutationsRejected(
        TenantContract $tenant,
        GrantSubject $subject,
        string $exceptionClass,
        string $message,
    ): void {
        $manager = $this->app->make(TenantAccessGrantManager::class);
        $absentSubject = GrantSubject::create(['name' => 'Absent']);
        $operations = [
            'idempotent grant' => fn (): TenantAccessGrant => $manager->grant(
                $subject,
                $tenant,
                'owner',
            ),
            'absent revoke' => fn (): mixed => $manager->revoke(
                $absentSubject,
                $tenant,
            ),
            'change type' => fn (): TenantAccessGrant => $manager->changeType(
                $subject,
                $tenant,
                'staff',
            ),
            'idempotent activate' => fn (): TenantAccessGrant => $manager->activate(
                $subject,
                $tenant,
            ),
            'deactivate' => fn (): TenantAccessGrant => $manager->deactivate(
                $subject,
                $tenant,
            ),
        ];

        foreach ($operations as $name => $operation) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $thrown = null;

            try {
                $operation();
            } catch (Throwable $exception) {
                $thrown = $exception;
            }

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            if ($thrown === null) {
                $this->fail("The [{$name}] operation should have thrown.");
            }

            $this->assertInstanceOf($exceptionClass, $thrown, $name);
            $this->assertStringContainsString(
                $message,
                $thrown->getMessage(),
                $name,
            );
            $this->assertSame([], $queries, $name);
        }
    }

    /**
     * Replace the grant repository with one using the given exception handler.
     */
    protected function repositoryReportingTo(ExceptionHandler $exceptions): TenantAccessGrantRepository
    {
        CoroutineContext::forget(TenantAccessGrantRepository::MEMO_CONTEXT_KEY);
        $cache = new TenancyCache(
            $this->app->make(CacheFactory::class),
            $this->app->make(ConfigRepository::class),
            $exceptions,
        );
        $repository = new TenantAccessGrantRepository(
            $cache,
            $this->app->make(ConfigRepository::class),
            $exceptions,
            $this->app->make(TenancyManager::class),
        );
        $this->app->instance(TenantAccessGrantRepository::class, $repository);

        return $repository;
    }

    /**
     * Create a grant manager that simulates a concurrent insert after its first lookup.
     */
    protected function concurrentGrantManager(): ConcurrentGrantManager
    {
        return new ConcurrentGrantManager(
            $this->app->make(ConfigRepository::class),
            $this->app->make(TenancyManager::class),
            $this->app->make(TenantAccessGrantRepository::class),
        );
    }
}

/**
 * @property string $id
 * @property string $name
 */
class GrantSubject extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
    use HasUuids;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 */
class DirectlyOwnedSubject extends Model
{
    use HasUuids;
    use TenantScoped;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];
}

class GrantTenantContractStub extends Model implements TenantContract
{
    /**
     * Create a tenant-contract test double.
     */
    public function __construct(protected Tenant $tenant)
    {
        parent::__construct();
    }

    /**
     * Return the stable tenant key.
     */
    public function getTenantKey(): string
    {
        return $this->tenant->getTenantKey();
    }

    /**
     * Return a compact tenant key.
     */
    public function shortKey(): string
    {
        return $this->tenant->shortKey();
    }

    /**
     * Return the public tenant identifier.
     */
    public function getTenantIdentifier(): string
    {
        return $this->tenant->getTenantIdentifier();
    }

    /**
     * Determine whether the tenant may resolve.
     */
    public function isActive(): bool
    {
        return $this->tenant->isActive();
    }

    /**
     * Return the tenant status exposed by this test double.
     */
    public function getTenantStatus(): TenantStatus
    {
        return $this->tenant->getTenantStatus();
    }

    /**
     * Return when the tenant most recently became active.
     */
    public function getTenantActivatedAt(): ?DateTimeInterface
    {
        return $this->tenant->getTenantActivatedAt();
    }

    /**
     * Determine whether the tenant is the landlord.
     */
    public function isLandlord(): bool
    {
        return $this->tenant->isLandlord();
    }
}

class ConcurrentGrantManager extends TenantAccessGrantManager
{
    protected bool $skipNextLookup = true;

    /**
     * Simulate the tuple appearing between the locked lookup and insert.
     */
    protected function findGrant(
        Model $subject,
        string $tenantKey,
        bool $lock = false,
    ): ?TenantAccessGrant {
        if ($this->skipNextLookup) {
            $this->skipNextLookup = false;

            return null;
        }

        return parent::findGrant($subject, $tenantKey, $lock);
    }
}

class MissingTableTenantAccessGrant extends TenantAccessGrant
{
    protected ?string $table = 'missing_tenant_access_grants';
}

class GrantTransactionRollback extends RuntimeException
{
}
