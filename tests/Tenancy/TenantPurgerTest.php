<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantArchived;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Events\TenantPurged;
use Hypervel\Tenancy\Events\TenantPurging;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function str_repeat;
use function strtolower;

#[WithConfig('database.default', 'testing')]
class TenantPurgerTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Configure bounded purge deliveries.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set([
            'queue.connections.tenancy-test' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.data_operations.chunk_size' => 1,
            'tenancy.data_operations.chunks_per_delivery' => 1,
        ]);
    }

    /**
     * Assert external cleanup is bounded, repeatable, and tenant scoped.
     */
    public function testRunsExternalStateCleanersBeforeDestructiveStages(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);
        $domain = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantDomain => TenantDomain::create([
                'domain' => 'acme.example.com',
                'type' => 'app',
                'is_primary' => false,
            ]),
        );
        $this->app->make(TenancyManager::class)->forTenant(
            $other,
            fn (): TenantDomain => TenantDomain::create([
                'domain' => 'other.example.com',
                'type' => 'app',
                'is_primary' => false,
            ]),
        );

        $tenancy = $this->app->make(TenancyManager::class);
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->times(2);
        $cleaner->expects('clean')
            ->ordered()
            ->with(Argument::satisfies(fn (Tenant $candidate): bool => $candidate->is($tenant)))
            ->resolves(function () use ($tenancy, $tenant, $domain): TenantExternalStateCleanupResult {
                $this->assertFalse($tenancy->isBypassed());
                $this->assertSame($tenant->getTenantKey(), $tenancy->tenantKey());
                $this->assertSame(1, TenantDomain::query()->count());

                $domain->domain = 'changed.example.com';
                $domain->save();

                return TenantExternalStateCleanupResult::incomplete();
            });
        $cleaner->expects('clean')
            ->ordered()
            ->returns(TenantExternalStateCleanupResult::complete());
        $this->app->instance('test.external-state-cleaner', $cleaner);
        $this->app->tag(
            'test.external-state-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->allows('deleteExternalState');
        $purging = 0;
        $this->app->make(Dispatcher::class)->listen(
            TenantPurging::class,
            static function () use (&$purging): void {
                ++$purging;
            },
        );
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();

        $first = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertFalse($first->completed);
        $this->assertFalse($first->initialStageCompleted);
        $this->assertNull($first->blockedBy);
        $this->assertSame(0, $purging);
        $this->assertNull($tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
        $this->assertSame(
            'changed.example.com',
            DB::table('tenant_domains')
                ->where('id', $domain->id)
                ->value('domain'),
        );

        $second = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertTrue($second->initialStageCompleted);
        $this->assertSame(1, $purging);
        $this->assertNotNull(Tenant::query()->find($other->getTenantKey()));
    }

    /**
     * Assert cleanup stops at the first unfinished cleaner in registration order.
     */
    #[DataProvider('unfinishedCleanupResults')]
    public function testStopsAtTheFirstUnfinishedExternalStateCleaner(
        TenantExternalStateCleanupResult $cleanupResult,
    ): void {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $steps = [];
        $first = Double::for(TenantExternalStateCleaner::class)->strict();
        $first->expects('validate')
            ->resolves(static function () use (&$steps): void {
                $steps[] = 'first.validate';
            });
        $first->expects('clean')
            ->resolves(static function () use (
                &$steps,
                $cleanupResult,
            ): TenantExternalStateCleanupResult {
                $steps[] = 'first.clean';

                return $cleanupResult;
            });
        $second = Double::for(TenantExternalStateCleaner::class)->strict();
        $second->expects('validate')
            ->resolves(static function () use (&$steps): void {
                $steps[] = 'second.validate';
            });
        $second->expects('clean')->never();
        $this->app->instance('test.first-cleaner', $first);
        $this->app->instance('test.second-cleaner', $second);
        $this->app->tag(
            'test.first-cleaner',
            TenantExternalStateCleaner::TAG,
        );
        $this->app->tag(
            'test.second-cleaner',
            TenantExternalStateCleaner::TAG,
        );
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')->never();
        $externalState->expects('deleteExternalState')->never();

        $result = $this->purger($externalState)->purge(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            initial: true,
        );

        $this->assertFalse($result->completed);
        $this->assertFalse($result->initialStageCompleted);
        $this->assertSame(
            $cleanupResult->blocked ? $first::class : null,
            $result->blockedBy,
        );
        $this->assertSame([
            'first.validate',
            'second.validate',
            'first.clean',
        ], $steps);
    }

    /**
     * Provide every unfinished external-state cleanup result.
     *
     * @return iterable<string, array{TenantExternalStateCleanupResult}>
     */
    public static function unfinishedCleanupResults(): iterable
    {
        yield 'progressed' => [TenantExternalStateCleanupResult::incomplete()];
        yield 'blocked' => [TenantExternalStateCleanupResult::blocked()];
    }

    /**
     * Assert purge resumes from row state and commits one terminal fact.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPurgesInBoundedIdempotentDeliveries(): void
    {
        Schema::create('purge_nodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->unique(['tenant_id', 'id']);
            $table->uuid('parent_id')->nullable();
            $table->foreign(['tenant_id', 'parent_id'])
                ->references(['tenant_id', 'id'])
                ->on('purge_nodes');
        });

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $parent = (string) Str::uuid7();
        $child = (string) Str::uuid7();
        DB::table('purge_nodes')->insert([
            [
                'id' => $parent,
                'tenant_id' => $tenant->getTenantKey(),
                'parent_id' => null,
            ],
            [
                'id' => $child,
                'tenant_id' => $tenant->getTenantKey(),
                'parent_id' => $parent,
            ],
        ]);

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')
            ->with(Argument::satisfies(
                fn (Tenant $candidate): bool => $candidate->is(
                    $tenant,
                ),
            ));
        $externalState->expects('deleteExternalState')
            ->with(Argument::satisfies(
                fn (Tenant $candidate): bool => $candidate->is(
                    $tenant,
                ),
            ));

        $purging = 0;
        $purged = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            TenantPurging::class,
            static function () use (&$purging): void {
                ++$purging;
            },
        );
        $events->listen(
            TenantPurged::class,
            static function () use (&$purged): void {
                ++$purged;
            },
        );

        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $first = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertFalse($first->completed);
        $this->assertNull(
            DB::table('purge_nodes')
                ->where('id', $child)
                ->value('parent_id'),
        );
        $this->assertSame(TenantStatus::Archived, $tenant->fresh()->status);
        $this->assertNull($tenant->fresh()->imported_manifest_hash);

        $second = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );
        $third = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );
        $repository = $this->app->make(TenantRepository::class);
        $rootCacheKey = $repository->tenantCacheKey(
            $tenant->getTenantKey(),
        );
        $bindingCacheKey = $repository->bindingCacheKey(
            'slug',
            $tenant->slug,
        );
        $repository->findByKey($tenant->getTenantKey());
        $repository->findBySlug($tenant->slug);

        $this->assertNotNull($this->cache()->get($rootCacheKey));
        $this->assertNotNull($this->cache()->get($bindingCacheKey));

        $fourth = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );

        $this->assertFalse($second->completed);
        $this->assertFalse($third->completed);
        $this->assertTrue($fourth->completed);
        $stats = TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats;
        $this->assertSame(2, $stats['purge_nodes']);
        $this->assertSame(1, $stats['tenants']);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
        $this->assertSame(1, $purging);
        $this->assertSame(1, $purged);
        $this->assertNull($this->cache()->get($rootCacheKey));
        $this->assertNull($this->cache()->get($bindingCacheKey));

        $redelivery = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );

        $this->assertTrue($redelivery->completed);
        $this->assertSame($stats, TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats);
        $this->assertSame(1, $purging);
        $this->assertSame(1, $purged);
    }

    /**
     * Assert purge removes rows tied to the tenant without their own tenant foreign key.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPurgesTransitivelyAnchoredAndExemptRows(): void
    {
        Schema::create('purge_projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('purge_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('project_id');
            $table->sameTenantForeign('purge_projects', 'project_id');
            $table->index(['tenant_id', 'project_id']);
        });
        Schema::create('purge_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->index(['tenant_id', 'id']);
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'test',
            new TenantTablePolicy(
                table: 'purge_events',
                tenantForeignKeyExempt: true,
            ),
        );

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);

        foreach ([$tenant, $other] as $owner) {
            $project = (string) Str::uuid7();
            DB::table('purge_projects')->insert([
                'id' => $project,
                'tenant_id' => $owner->getTenantKey(),
            ]);
            DB::table('purge_tasks')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $owner->getTenantKey(),
                'project_id' => $project,
            ]);
            DB::table('purge_events')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $owner->getTenantKey(),
            ]);
        }

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $result = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        for ($delivery = 0; ! $result->completed && $delivery < 20; ++$delivery) {
            $result = $purger->purge(
                $tenant->getTenantKey(),
                $operationUuid,
            );
        }

        $this->assertTrue($result->completed);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));

        foreach (['purge_projects', 'purge_tasks', 'purge_events'] as $table) {
            $this->assertSame(1, TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats[$table]);
            $this->assertSame(
                [$other->getTenantKey()],
                DB::table($table)->pluck('tenant_id')->all(),
            );
        }
    }

    /**
     * Assert the shared dispatch fence closes activation without lifecycle events.
     */
    public function testFencesProvisioningBeforeWorkerExecution(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $archived = 0;
        $authorized = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            TenantArchived::class,
            static function () use (&$archived): void {
                ++$archived;
            },
        );
        $events->listen(
            TenantEarlyPurgeAuthorized::class,
            static function () use (&$authorized): void {
                ++$authorized;
            },
        );

        $fenced = $this->purger(
            Double::for(TenantExternalStatePurger::class)->strict(),
        )->fenceForDestruction(
            $tenant,
            (string) Str::uuid7(),
            true,
        );

        $this->assertSame(TenantStatus::Archived, $fenced->status);
        $this->assertTrue(
            $fenced->archived_at?->equalTo(
                $fenced->purge_eligible_at,
            ) ?? false,
        );
        $this->assertNull($fenced->imported_manifest_hash);
        $this->assertSame(0, $archived);
        $this->assertSame(0, $authorized);

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage(
            'Cannot move a tenant from [archived] to [active]',
        );

        $this->app->make(ActivateTenant::class)->handle($fenced);
    }

    /**
     * Assert ordinary purge uses the complete lifecycle eligibility predicate.
     */
    public function testOrdinaryPurgeFenceUsesLifecycleEligibility(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = $this->createTenant(TenantStatus::Active);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addHour();
            $tenant->save();
        });
        $purger = $this->purger(Double::for(TenantExternalStatePurger::class)->strict());

        try {
            $purger->fenceForDestruction(
                $tenant,
                (string) Str::uuid7(),
                true,
            );

            $this->fail('The open recovery window should refuse ordinary purge.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'Archive the tenant and wait for or close its recovery window',
                $exception->getMessage(),
            );
        }

        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->purge_eligible_at = CarbonImmutable::now();
            $tenant->save();
        });

        $fenced = $purger->fenceForDestruction(
            $tenant,
            (string) Str::uuid7(),
            true,
        );

        $this->assertSame($tenant->getTenantKey(), $fenced->getTenantKey());
    }

    /**
     * Assert discard cannot claim an ordinary archived customer.
     */
    public function testDiscardCannotClaimAnOrdinaryArchivedTenant(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = $this->createTenant(TenantStatus::Active);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addDay();
            $tenant->save();
        });
        $this->expectException(TenantImportException::class);
        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->discardImportShell(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            str_repeat('a', 32),
            initial: true,
        );
    }

    /**
     * Assert stale-shell cleanup fences only the expected provisioning shell.
     */
    public function testDiscardImportShellFencesExpectedProvisioningShell(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->never();
        $cleaner->expects('clean')->never();
        $this->app->instance('test.discard-cleaner', $cleaner);
        $this->app->tag(
            'test.discard-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $result = $this->purger($externalState)->discardImportShell(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            $manifestHash,
            initial: true,
        );

        $this->assertTrue($result->completed);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
    }

    /**
     * Assert stale serving configuration cannot strand an import shell.
     */
    public function testDiscardImportShellDeletesDomainsWithRemovedConfiguration(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );
        $domainKey = (string) Str::uuid7();
        DB::table('tenant_domains')->insert([
            'id' => $domainKey,
            'tenant_id' => $tenant->getTenantKey(),
            'domain' => "{$domainKey}.old.example.com",
            'platform_domain_key' => 'removed-key',
            'subdomain' => 'acme',
            'base_domain' => 'old.example.com',
            'registrable_domain' => 'example.com',
            'type' => 'removed-role',
            'primary_slot' => "domain:{$domainKey}",
            'canonical_behavior' => 'serve',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenancy = $this->app->make(TenancyManager::class);
        $outer = $this->createTenant(TenantStatus::Active);
        $tenancy->setTenant($outer);
        $observed = 0;
        TenantDomain::deleting(function () use ($tenancy, $tenant, &$observed): void {
            ++$observed;
            $this->assertSame($tenant->getTenantKey(), $tenancy->tenantKey());
            $this->assertTrue($tenancy->isBypassed());
            $this->assertSame(TenantStatus::Archived, $tenancy->tenant()->getTenantStatus());
        });

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $result = $purger->discardImportShell(
            $tenant->getTenantKey(),
            $operationUuid,
            $manifestHash,
            initial: true,
        );

        $this->assertFalse($result->completed);
        $repository = $this->app->make(TenantRepository::class);
        $rootCacheKey = $repository->tenantCacheKey($tenant->getTenantKey());
        $bindingCacheKey = $repository->bindingCacheKey('slug', $tenant->slug);
        $repository->findByKey($tenant->getTenantKey());
        $repository->findBySlug($tenant->slug);
        $this->assertNotNull($this->cache()->get($rootCacheKey));
        $this->assertNotNull($this->cache()->get($bindingCacheKey));

        for ($delivery = 0; ! $result->completed && $delivery < 10; ++$delivery) {
            $result = $purger->discardImportShell(
                $tenant->getTenantKey(),
                $operationUuid,
                $manifestHash,
                initial: false,
            );
        }

        $this->assertTrue($result->completed);
        $this->assertNull(
            DB::table('tenant_domains')->find($domainKey),
        );
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
        $this->assertNull(TenantPurgeRecord::query()->find($operationUuid));
        $this->assertNull($this->cache()->get($rootCacheKey));
        $this->assertNull($this->cache()->get($bindingCacheKey));
        $this->assertSame(1, $observed);
        $this->assertSame($outer->getTenantKey(), $tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
    }

    /**
     * Assert stale-shell cleanup rejects changed provisioning provenance.
     */
    public function testDiscardImportShellRejectsChangedProvisioningShell(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->imported_manifest_hash = str_repeat('a', 32);
            $tenant->save();
        });

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'no longer matches the lifecycle state or manifest provenance',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->discardImportShell(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                str_repeat('b', 32),
            );
    }

    /**
     * Assert stale-shell cleanup rejects an unfenced archived shell.
     */
    public function testDiscardImportShellRejectsArchivedShellWithProvenance(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->status = TenantStatus::Archived;
                $tenant->archived_at = CarbonImmutable::now();
                $tenant->purge_eligible_at = CarbonImmutable::now();
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'no longer matches the lifecycle state or manifest provenance',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->discardImportShell(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                $manifestHash,
            );
    }

    /**
     * Assert a missing stale shell is already completely discarded.
     */
    public function testDiscardImportShellAcceptsAnAbsentTarget(): void
    {
        $result = $this->purger(
            Double::for(TenantExternalStatePurger::class)->strict(),
        )->discardImportShell(
            (string) Str::uuid7(),
            (string) Str::uuid7(),
            str_repeat('a', 32),
        );

        $this->assertTrue($result->completed);
    }

    /**
     * Assert an active tenant cannot enter destructive purge.
     */
    public function testRejectsAnIneligibleTenant(): void
    {
        $tenant = $this->createTenant(TenantStatus::Active);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Archive the tenant and wait for or close its recovery window',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->purge(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                initial: true,
            );
    }

    public function testRetryKeepsCommittedCountsAndPermanentlyDeletesSoftDeletedModels(): void
    {
        config()->set('tenancy.data_operations.chunks_per_delivery', 100);
        Schema::create('purge_soft_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->softDeletes();
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register('test', new TenantTablePolicy(
            table: 'purge_soft_items',
            purge: PurgeStrategy::ViaModel,
            purgeModel: SoftPurgeItem::class,
        ));
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $key = $tenant->getTenantKey();
        DB::table('purge_soft_items')->insert([
            ['id' => (string) Str::uuid7(), 'tenant_id' => $key, 'deleted_at' => null],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $key, 'deleted_at' => CarbonImmutable::now()],
        ]);
        $deleted = [];
        SoftPurgeItem::forceDeleted(static function (SoftPurgeItem $model) use (&$deleted): void {
            $deleted[] = $model->getKey();
        });
        $failure = new RuntimeException('External cleanup interrupted.');
        $attempt = 0;
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteExternalState')->times(2)->resolves(static function () use (&$attempt, $failure): void {
            if (++$attempt === 1) {
                throw $failure;
            }
        });
        $operation = (string) Str::uuid7();
        $purger = $this->purger($external);
        try {
            $purger->purge($key, $operation);
            $this->fail('Expected external cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception, $exception->getMessage());
        }
        $record = TenantPurgeRecord::query()->findOrFail($operation);
        $this->assertNull($record->completed_at);
        $this->assertSame(2, $record->table_stats['purge_soft_items']);
        $this->assertCount(2, $deleted);
        $this->assertSame(0, DB::table('purge_soft_items')->count());
        $this->assertNull($purger->completedResult($key, $operation));

        $this->assertTrue($purger->purge($key, $operation)->completed);
        $record->refresh();
        $this->assertNotNull($record->completed_at);
        $this->assertSame(2, $record->table_stats['purge_soft_items']);
    }

    public function testQueuedPurgeRefusesNewTablesAfterReview(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $plan = $this->app->make(PurgeTenant::class)->plan($tenant);
        Schema::create('later_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
        });
        $id = (string) Str::uuid7();
        DB::table('later_items')->insert(['id' => $id, 'tenant_id' => $tenant->getTenantKey()]);

        try {
            $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->purge(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                true,
                $plan->fingerprint(),
            );
            $this->fail('The worker accepted a different purge plan.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString('changed after review', $exception->getMessage());
        }

        $this->assertTrue(DB::table('later_items')->where('id', $id)->exists());
    }

    public function testPurgesTenantOwnedTableWithIncrementingPrimaryKey(): void
    {
        config()->set('tenancy.data_operations.chunks_per_delivery', 50);
        Schema::create('purge_incrementing_orders', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->string('number');
        });

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);

        DB::table('purge_incrementing_orders')->insert([
            ['tenant_id' => $tenant->getTenantKey(), 'number' => 'A-1'],
            ['tenant_id' => $tenant->getTenantKey(), 'number' => 'A-2'],
            ['tenant_id' => $other->getTenantKey(), 'number' => 'B-1'],
        ]);

        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteFiles');
        $external->expects('deleteExternalState');

        $operation = (string) Str::uuid7();
        $result = $this->purger($external)->purge($tenant->getTenantKey(), $operation, initial: true);

        $this->assertTrue($result->completed);
        $this->assertSame(
            ['B-1'],
            DB::table('purge_incrementing_orders')->pluck('number')->all(),
        );
        $this->assertSame(2, TenantPurgeRecord::query()->findOrFail($operation)->table_stats['purge_incrementing_orders'] ?? null);
    }

    public function testProgressVetoRollsBackTheDeletionChunk(): void
    {
        Schema::create('purge_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
        });
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operation = (string) Str::uuid7();
        $id = (string) Str::uuid7();
        DB::table('purge_items')->insert(['id' => $id, 'tenant_id' => $tenant->getTenantKey()]);
        TenantPurgeRecord::updating(static fn () => false);

        try {
            $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->purge($tenant->getTenantKey(), $operation);
            $this->fail('Expected the progress veto to stop the purge.');
        } catch (TenancyException $exception) {
            $this->assertStringContainsString(TenantPurgeRecord::class, $exception->getMessage());
        }

        $this->assertTrue(DB::table('purge_items')->where('id', $id)->exists());
        $record = TenantPurgeRecord::query()->findOrFail($operation);
        $this->assertSame([], $record->table_stats);
        $this->assertNull($record->completed_at);
    }

    public function testCompletedPurgeRetriesCacheInvalidationWithoutRepeatingTheEvent(): void
    {
        $tenant = $this->createTenant(TenantStatus::Active);
        $key = $tenant->getTenantKey();
        $repository = $this->app->make(TenantRepository::class);
        $snapshot = $repository->tenantCacheKey($key);
        DB::table('tenants')->where('id', $key)->update([
            'status' => TenantStatus::Archived->value, 'archived_at' => now(), 'purge_eligible_at' => now(),
        ]);

        $operation = (string) Str::uuid7();
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $this->purger($external)->fenceForDestruction($tenant, $operation, true);
        $repository->findBySlug($tenant->slug);

        $failure = new RuntimeException('Cache unavailable after commit.');
        $unavailable = Double::for($repository)->passthru();
        $unavailable->expects('forgetMany')->with($repository->cacheKeysFor($tenant))->throws($failure);
        $this->app->instance(TenantRepository::class, $unavailable->instance());
        $external->expects('deleteExternalState');
        $events = [];
        $this->app->make(Dispatcher::class)->listen(TenantPurged::class, static function (TenantPurged $event) use (&$events): void {
            $events[] = $event->tableStats;
        });

        try {
            $this->purger($external)->purge($key, $operation);
            $this->fail('Expected the cache failure after completion.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertNotNull($this->cache()->get($snapshot));
        $this->app->instance(TenantRepository::class, $repository);
        $this->assertTrue($this->purger($external)->purge($key, $operation)->completed);
        $this->assertNull($repository->findBySlug($tenant->slug));
        $this->assertSame([['tenants' => 1]], $events);
    }

    /**
     * Return the tenant purger.
     */
    private function purger(
        TenantExternalStatePurger $externalState,
    ): TenantPurger {
        return new TenantPurger(
            $this->app->make(Repository::class),
            $this->app->make(DataOperationPreflight::class),
            $externalState,
            $this->app->make(TenantRepository::class),
            $this->app->make(TenancyManager::class),
            $this->app->make(Dispatcher::class),
            $this->app->make(ExceptionHandler::class),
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
    private function createTenant(TenantStatus $status): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ], $status);

        return $tenant;
    }
}

class SoftPurgeItem extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected ?string $table = 'purge_soft_items';
}
