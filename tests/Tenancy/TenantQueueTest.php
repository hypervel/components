<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Bus\DispatchLockContext;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcher;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Engine\Channel;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobQueued;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\JobProcessingMarker;
use Hypervel\Queue\SerializesModels;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Routing\Router;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Context;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Actions\EnterMaintenance;
use Hypervel\Tenancy\Actions\ImportTenant;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Contracts\TenantRequired;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Import\ImportDeliveryResult;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantContextRestored;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantMissingForJobException;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Queue\TenantJobContext;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

use function assert;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function serialize;
use function str_repeat;
use function time;
use function ucfirst;
use function unserialize;

#[WithConfig('database.default', 'testing')]
#[WithMigration('queue')]
class TenantQueueTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Define the tenancy queue test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
            'queue.connections.central-sync' => [
                'driver' => 'sync',
                'central' => true,
            ],
            'queue.connections.deferred' => [
                'driver' => 'deferred',
            ],
        ]);
    }

    /**
     * Define tenant queue URL fixtures.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->get('/{tenant}/queue-url', fn () => '')
            ->name('tenant.queue');
    }

    /**
     * Reset queue job observations.
     */
    protected function setUp(): void
    {
        TenantQueueObservation::reset();

        parent::setUp();
    }

    /**
     * Assert sync delivery restores tenancy before handle and restores its caller.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testSyncJobRestoresTenantAndThenCallerFrame(): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);
        Queue::connection('sync')->push(new TenantCapturingJob);
        $tenancy->setTenant($caller);

        Queue::connection('sync')->push(new TenantCapturingJob);

        $this->assertSame([$target->id, $caller->id], TenantQueueObservation::$handled);
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    public function testBackgroundJobRestoresTenantWithoutInheritingDatabaseSelection(): void
    {
        $tenant = $this->tenant('caller');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $completed = new Channel(1);
        $this->app->make(Dispatcher::class)->listen(JobProcessed::class, static function () use ($completed): void {
            $completed->push(DB::getDefaultConnection());
        });

        DB::usingConnection('reports', static fn () => Queue::connection('background')->push(new TenantCapturingJob));

        $this->assertSame('testing', $completed->pop(2));
        $this->assertSame([$tenant->id], TenantQueueObservation::$handled);
    }

    public function testSyncJobRefreshesTheCallersTenantSnapshot(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $tenant = $this->tenant('caller');
        $tenancy->setTenant($tenant);

        Queue::connection('sync')->push(new EnterTenantMaintenanceJob);

        $this->assertSame($tenant->id, $tenancy->tenantKey());
        $this->assertSame(TenantStatus::Maintenance, $tenancy->tenantOrFail()->getTenantStatus());
    }

    /**
     * Assert nested sync delivery unwinds tenant frames in LIFO order.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testNestedSyncJobRestoresOuterTenant(): void
    {
        $outer = $this->tenant('outer');
        $inner = $this->tenant('inner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($outer);

        Queue::connection('sync')->push(
            new NestedTenantJob($inner->id),
        );

        $this->assertSame([
            "outer:{$outer->id}",
            "inner:{$inner->id}",
            "outer:{$outer->id}",
        ], TenantQueueObservation::$nested);
        $this->assertSame($outer->id, $tenancy->tenantKey());
    }

    /**
     * Assert nested delivery starts a fresh trust frame.
     */
    #[Group('tenancy-security-invariant-bypass-not-inherited')]
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testNestedSyncJobDoesNotInheritBypassOrHttpProvenance(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $role = new DomainRole(
            name: 'app',
            guard: 'web',
            requiresTenant: true,
            session: 'platform',
            resolver: 'domain',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Redirect,
        );
        $outcome = new ResolutionOutcome($tenant, 'domain', $role);
        $tenancy->establish($outcome);

        $tenancy->withoutTenantScope(
            function () use ($tenancy, $tenant, $outcome): void {
                Queue::connection('sync')->push(
                    new TenantStateCapturingJob,
                );

                $this->assertSame($tenant->id, $tenancy->tenantKey());
                $this->assertTrue($tenancy->isBypassed());
                $this->assertSame($outcome, $tenancy->resolution());
            },
        );

        $this->assertSame([[
            'tenant' => $tenant->id,
            'bypassed' => false,
            'role' => null,
            'resolution' => null,
        ]], TenantQueueObservation::$states);
        $this->assertSame($tenant->id, $tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
        $this->assertSame($outcome, $tenancy->resolution());
    }

    public function testImportSetupPrivilegeStopsAtJobAndDeferredLockBoundaries(): void
    {
        $tenant = Tenant::create(['name' => 'Restoring', 'status' => TenantStatus::Provisioning]);
        $hash = str_repeat('a', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['skipped_rows' => []],
        ])->save());
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->withImportFinalization($tenant, $hash, function () use ($tenancy, &$release): void {
            $release = DispatchLockContext::captureReleaseContext();
            $this->assertThrows(fn () => Queue::connection('sync')->push(new TenantWriteJob), TenantLifecycleException::class);
            parallel([function () use ($tenancy): void {
                $this->assertThrows(fn () => $tenancy->ensureTenantWriteAllowed('child'), TenantLifecycleException::class);
            }]);
            $tenancy->ensureTenantWriteAllowed('setup');
        });

        $release(function () use ($tenant, $tenancy): void {
            $this->assertSame($tenant->id, $tenancy->tenantKey());
            $this->assertThrows(fn () => $tenancy->ensureTenantWriteAllowed('release'), TenantLifecycleException::class);
        });
        $this->assertFalse($tenancy->hasTenant());
    }

    /**
     * Assert a not-aware job strips only tenant context.
     */
    public function testNotTenantAwareJobRunsTenantless(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        Queue::connection('sync')->push(new CentralTenantCapturingJob);

        $this->assertSame([null], TenantQueueObservation::$handled);
        $this->assertSame($tenant->id, $tenancy->tenantKey());
    }

    /**
     * Assert string-job data cannot change its captured tenant policy.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    #[TestWith([false, false], 'caller command name is a central job class')]
    #[TestWith([true, false], 'caller command is a central job object')]
    #[TestWith([true, true], 'object-shaped caller data')]
    public function testStringJobDataCannotOverrideTenantRestoration(bool $markedObject, bool $objectData): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);

        $data = [
            'command' => $markedObject ? new CentralTenantCapturingJob : 'backup:run',
            'commandName' => $markedObject ? 'backup:run' : CentralTenantCapturingJob::class,
        ];
        Queue::connection('database')->push(StringTenantCapturingJob::class, $objectData ? (object) $data : $data);
        $tenancy->setTenant($caller);

        $this->workDatabaseQueue();

        $this->assertSame([$target->id], TenantQueueObservation::$handled);
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert a central connection never transports tenant context.
     */
    public function testCentralConnectionRunsTenantless(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);

        Queue::connection('central-sync')->push(
            new TenantCapturingJob,
        );

        $this->assertSame([null], TenantQueueObservation::$handled);
        $this->assertSame($tenant->id, $tenancy->tenantKey());
    }

    /**
     * Assert required jobs fail before handle when no tenant was dispatched.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testTenantRequiredJobFailsWithoutTenant(): void
    {
        try {
            Queue::connection('sync')->push(new RequiredTenantJob);
            $this->fail('Expected a tenant-required job to fail.');
        } catch (TenantMissingForJobException) {
            $this->assertSame([], TenantQueueObservation::$handled);
            $this->assertNull(TenantQueueObservation::$failedTenantKey);
        }
    }

    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testWorkerSeesTenantsCreatedActivatedOrImportedOnAnotherServer(): void
    {
        $this->freezeTime();

        // The servers share the bottom store, but each has its own short-lived local copy.
        foreach (['worker', 'publisher'] as $server) {
            config([
                "cache.stores.{$server}-local" => ['driver' => 'array'],
                "cache.stores.{$server}" => ['driver' => 'stack', 'stores' => ["{$server}-local" => ['ttl' => 3], 'array']],
            ]);
        }

        $suspended = $this->tenant('suspended', TenantStatus::Suspended);
        $provisioning = Tenant::create(['name' => 'Provisioning', 'status' => TenantStatus::Provisioning]);
        $imported = Tenant::create(['name' => 'Restoring', 'status' => TenantStatus::Provisioning]);
        $imported->withLifecycleMutation(static fn () => $imported->forceFill([
            'imported_manifest_hash' => str_repeat('a', 32),
        ])->save());
        $key = (string) Str::uuid7();
        $repository = $this->app->make(TenantRepository::class);
        config(['tenancy.cache.store' => 'worker']);
        $this->assertNull($repository->findByKey($key));
        $this->assertSame(TenantStatus::Suspended, $repository->findByKey($suspended->id)?->getTenantStatus());
        $this->assertSame(TenantStatus::Provisioning, $repository->findByKey($provisioning->id)?->getTenantStatus());
        $this->assertSame(TenantStatus::Provisioning, $repository->findByKey($imported->id)?->getTenantStatus());

        config(['tenancy.cache.store' => 'publisher']);
        $created = Tenant::factory()->create(['id' => $key]);
        $activated = $this->app->make(ActivateTenant::class)->handle($suspended);
        $this->app->make(TenantSettings::class)->set($provisioning, 'storage.bucket', 'uploads');
        $configured = $this->app->make(ActivateTenant::class)->handle($provisioning);
        $imported->withLifecycleMutation(static fn () => $imported->forceFill([
            'status' => TenantStatus::Active,
            'activated_at' => now(),
        ])->save());
        $tenancy = $this->app->make(TenancyManager::class);

        foreach ([$created, $activated, $configured] as $tenant) {
            $tenancy->forTenant($tenant, static fn () => Queue::connection('database')->push(new RequiredTenantJob));
        }

        $tenancy->forTenant($imported, static fn () => Queue::connection('database')->push(new TenantWriteJob));

        // A queued TenantImported listener receives the key without an ambient tenant.
        $importedKey = $imported->id;
        Queue::connection('database')->push(static function (TenancyManager $tenancy) use ($importedKey): void {
            $tenancy->forTenant($importedKey, static fn () => $tenancy->ensureTenantWriteAllowed('listener'));
        });

        $bucket = null;
        $this->app->make(Dispatcher::class)->listen(TenantContextRestored::class, static function (TenantContextRestored $event) use ($configured, $tenancy, &$bucket): void {
            if ($event->tenantKey === $configured->id) {
                $bucket = $tenancy->tenantOrFail()->settings['storage']['bucket'] ?? null;
            }
        });

        config(['tenancy.cache.store' => 'worker']);
        for ($job = 0; $job < 5; ++$job) {
            $this->workDatabaseQueue();
        }

        $this->assertSame([$key, $activated->id, $configured->id], TenantQueueObservation::$handled);
        $this->assertSame('uploads', $bucket);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * Assert ineligible tenants fail before handle but remain visible to failed().
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testIneligibleTenantFailsInsideItsTenantContext(): void
    {
        $caller = $this->tenant('caller');
        $suspended = $this->tenant(
            'suspended',
            TenantStatus::Suspended,
        );
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($suspended);
        Queue::connection('database')->push(new RequiredTenantJob);
        $tenancy->setTenant($caller);
        $failedEvents = 0;
        $this->app->make(Dispatcher::class)->listen(
            JobFailed::class,
            static function () use (&$failedEvents): void {
                ++$failedEvents;
            },
        );

        $this->workDatabaseQueue();

        $this->assertSame([], TenantQueueObservation::$handled);
        $this->assertSame(
            $suspended->id,
            TenantQueueObservation::$failedTenantKey,
        );
        $this->assertSame(1, TenantQueueObservation::$failedCount);
        $this->assertSame(1, $failedEvents);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert a poison payload reports its original exception without a tenancy frame.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testPoisonPayloadPreservesItsOriginalFailure(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);

        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')
            ->with(Argument::type(InvalidPayloadException::class));
        $this->app->instance(ExceptionHandler::class, $exceptions);
        $this->app->forgetInstance('queue.worker');

        $attemptedException = null;
        $this->app->make(Dispatcher::class)->listen(
            JobAttempted::class,
            static function (
                JobAttempted $event,
            ) use (&$attemptedException): void {
                $attemptedException = $event->exception;
            },
        );

        $this->workDatabaseQueue();

        $this->assertInstanceOf(
            InvalidPayloadException::class,
            $attemptedException,
        );
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    /**
     * Refuse an orphan left by a post-enqueue failure and accept a fresh retry.
     */
    public function testPostEnqueueFailureLeavesARefusedOrphanAndAllowsRetry(): void
    {
        config()->set('queue.connections.database.after_commit', false);

        $manifest = new TenantArchiveManifest(
            operationUuid: (string) Str::uuid7(),
            tenantKey: (string) Str::uuid7(),
            exportedAt: '2026-07-29T12:00:00.000000Z',
            schemaFingerprint: str_repeat('a', 32),
            sourceDriver: 'pgsql',
            rootTable: 'tenants',
            tables: [[
                'name' => 'tenants',
                'portable_key' => ['id'],
                'transformer' => TenantRootTransformer::class,
                'transformer_version' => '4',
                'row_count' => 1,
                'object_count' => 1,
                'largest_row_bytes' => 36,
                'file_bytes' => 0,
                'file_count' => 0,
            ]],
        );
        $config = new Repository([
            'tenancy' => [
                'data_operations' => [
                    'connection' => 'database',
                    'queue' => 'default',
                    'timeout' => 1800,
                    'tries' => 7,
                    'backoff' => [30, 480],
                ],
            ],
        ]);
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactions->expects('getPendingTransactions')
            ->times(2)
            ->returns(new Collection);
        $preflight = Double::for(DataOperationPreflight::class)->strict();
        $preflight->expects('exportDiskName')
            ->times(2)
            ->returns('archives');
        $bus = $this->app->make(BusDispatcher::class);
        $events = $this->app->make(Dispatcher::class);

        $oldLease = Double::for(RefreshableLock::class)->strict();
        $oldLease->expects('release')->returns(true);
        $oldDelivery = Double::for(Lock::class)->strict();
        $oldDelivery->expects('release')->returns(true);
        $oldOperation = null;
        $oldLocks = Double::for(DataOperationLocks::class)->strict();
        $oldLocks->expects('acquire')
            ->resolves(function (
                string $tenantKey,
                string $operationUuid,
            ) use (
                $manifest,
                &$oldOperation,
                $oldLease,
            ): RefreshableLock {
                $this->assertSame($manifest->tenantKey, $tenantKey);
                $oldOperation = $operationUuid;

                return $oldLease;
            });
        $oldLocks->expects('acquireDelivery')
            ->returns($oldDelivery);
        $oldLocks->expects('restore')
            ->returns(null);
        $oldImporter = Double::for(TenantImporter::class)->strict();
        $oldImporter->expects('preflightImport')
            ->returns($manifest);
        $oldImporter->expects('requireManifest')
            ->returns($manifest);
        $oldImporter->expects('completedImport')
            ->times(2)
            ->with($manifest->tenantKey, $manifest->hash())
            ->returns(false);
        $oldImporter->expects('import')->never();
        $postEnqueueFailure = null;
        $queuedCount = 0;
        $events->listen(
            JobQueued::class,
            static function () use (
                &$queuedCount,
                &$postEnqueueFailure,
            ): void {
                ++$queuedCount;

                if ($queuedCount !== 1) {
                    return;
                }

                $postEnqueueFailure = new RuntimeException(
                    'The JobQueued listener failed.',
                );

                throw $postEnqueueFailure;
            },
        );
        $oldAction = new ImportTenant(
            $config,
            $transactions,
            $oldLocks,
            $preflight,
            $oldImporter,
            $bus,
        );

        $failure = null;

        try {
            $oldAction->handle('exports/tenant-a');
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        $this->assertInstanceOf(
            RuntimeException::class,
            $postEnqueueFailure,
        );
        $this->assertSame($postEnqueueFailure, $failure);
        $this->assertSame(1, DB::table('jobs')->count());
        $queued = Queue::connection('database')->pop('default');
        $this->assertNotNull($queued);
        $orphan = unserialize(
            $queued->payload()['data']['command'],
            ['allowed_classes' => true],
        );
        $this->assertInstanceOf(ImportTenantData::class, $orphan);
        $this->assertSame($oldOperation, $orphan->operationUuid);

        try {
            $orphan->handle($oldLocks, $oldImporter, $bus, new NullLogger);

            $this->fail('Expected the orphan to lose its released lease.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'lost its lease',
                $exception->getMessage(),
            );
        } finally {
            $queued->delete();
        }

        $newLease = Double::for(RefreshableLock::class)->strict();
        $newLease->expects('release')->returns(true);
        $newDelivery = Double::for(Lock::class)->strict();
        $newDelivery->expects('release')->returns(true);
        $newLocks = Double::for(DataOperationLocks::class)->strict();
        $newLocks->expects('acquire')
            ->returns($newLease);
        $newLocks->expects('acquireDelivery')
            ->returns($newDelivery);
        $newLocks->expects('restore')
            ->returns($newLease);
        $newImporter = Double::for(TenantImporter::class)->strict();
        $newImporter->expects('preflightImport')
            ->returns($manifest);
        $newImporter->expects('requireManifest')
            ->returns($manifest);
        $newImporter->expects('completedImport')->returns(false);
        $newImporter->expects('import')
            ->returns(new ImportDeliveryResult(
                completed: true,
                cursor: new TenantImportCursor,
            ));
        $newAction = new ImportTenant(
            $config,
            $transactions,
            $newLocks,
            $preflight,
            $newImporter,
            $bus,
        );
        $newOperation = $newAction->handle('exports/tenant-a');
        $freshQueued = Queue::connection('database')->pop('default');
        $this->assertNotNull($freshQueued);
        $fresh = unserialize(
            $freshQueued->payload()['data']['command'],
            ['allowed_classes' => true],
        );
        $this->assertInstanceOf(ImportTenantData::class, $fresh);
        $this->assertSame($newOperation, $fresh->operationUuid);

        try {
            $fresh->handle($newLocks, $newImporter, $bus, new NullLogger);
        } finally {
            $freshQueued->delete();
        }

        $this->assertSame(2, $queuedCount);
    }

    /**
     * Assert tenant restoration precedes serialized-model hydration.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testRestoresTenantBeforeSerializedModelsAreHydrated(): void
    {
        Schema::create('tenant_queue_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        try {
            $caller = $this->tenant('caller');
            $target = $this->tenant('target');
            $tenancy = $this->app->make(TenancyManager::class);
            $tenancy->setTenant($target);
            $model = TenantQueuedModel::create([
                'id' => (string) Str::uuid(),
                'name' => 'Target model',
            ]);
            Queue::connection('database')->push(
                new SerializedTenantModelJob($model),
            );
            $tenancy->setTenant($caller);

            $this->workDatabaseQueue();

            $this->assertSame(
                [['tenant' => $target->id, 'name' => 'Target model']],
                TenantQueueObservation::$models,
            );
            $this->assertSame($caller->id, $tenancy->tenantKey());
        } finally {
            Schema::dropIfExists('tenant_queue_models');
        }
    }

    /**
     * Assert queue retry republishes and restores the transported tenant.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testDatabaseFailedJobRetainsTenantThroughQueueRetry(): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);
        Queue::connection('database')->push(new RetryingTenantJob);
        $tenancy->setTenant($caller);

        $this->workDatabaseQueue();

        $failedJob = DB::table('failed_jobs')->first();
        $this->assertNotNull($failedJob);
        $failedPayload = json_decode(
            $failedJob->payload,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(
            serialize($target->id),
            $failedPayload['hypervel:log:context']['data'][
                TenancyManager::LOG_CONTEXT_KEY
            ],
        );

        $this->artisan('queue:retry', [
            'id' => [$failedJob->uuid],
        ])->assertExitCode(0);

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, DB::table('jobs')->count());
        $retriedPayload = json_decode(
            DB::table('jobs')->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(
            serialize($target->id),
            $retriedPayload['hypervel:log:context']['data'][
                TenancyManager::LOG_CONTEXT_KEY
            ],
        );

        $this->workDatabaseQueue();

        $this->assertSame(
            [$target->id, $target->id],
            TenantQueueObservation::$retried,
        );
        $this->assertSame(1, TenantQueueObservation::$retryFailedCount);
        $this->assertSame(
            $target->id,
            TenantQueueObservation::$failedTenantKey,
        );
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert queued URL generation reads the delivery-local tenant lazily.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    #[Group('tenancy-security-invariant-url-origin-policy')]
    public function testQueuedUrlGenerationUsesTenantAndRestoresCaller(): void
    {
        $this->app->make(ConfigRepository::class)->set(
            'tenancy.urls.origin_role',
            null,
        );
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);
        Queue::connection('database')->push(new TenantUrlCapturingJob);
        $tenancy->setTenant($caller);

        $this->workDatabaseQueue();

        $this->assertCount(1, TenantQueueObservation::$urls);
        $this->assertStringEndsWith(
            "/{$target->slug}/queue-url",
            TenantQueueObservation::$urls[0],
        );
        $this->assertStringEndsWith(
            "/{$caller->slug}/queue-url",
            URL::route('tenant.queue'),
        );
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert a transient setup failure clears the delivery frame.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testTransientSetupFailureClearsFrameBeforeFailedCallback(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('findConfirmedByKey')
            ->with($tenant->id)
            ->throws(new RuntimeException('Repository unavailable.'));
        $this->replaceTenantJobContext($tenants);

        try {
            Queue::connection('sync')->push(new RequiredTenantJob);
            $this->fail('Expected repository lookup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Repository unavailable.',
                $exception->getMessage(),
            );
            $this->assertNull(TenantQueueObservation::$failedTenantKey);
            $this->assertSame(1, TenantQueueObservation::$failedCount);
            $this->assertSame($tenant->id, $tenancy->tenantKey());
        }
    }

    /**
     * Assert a missing transported tenant clears the delivery frame.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testMissingTransportedTenantClearsFrameBeforeFailedCallback(): void
    {
        $tenant = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('findConfirmedByKey')
            ->with($tenant->id)
            ->returns(null);
        $this->replaceTenantJobContext($tenants);

        try {
            Queue::connection('sync')->push(new RequiredTenantJob);
            $this->fail('Expected the missing tenant job to fail.');
        } catch (TenantMissingForJobException) {
            $this->assertNull(TenantQueueObservation::$failedTenantKey);
            $this->assertSame(1, TenantQueueObservation::$failedCount);
            $this->assertSame($tenant->id, $tenancy->tenantKey());
        }
    }

    /**
     * Assert a restoration-listener failure retains the job target.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testRestorationListenerFailureRetainsTargetUntilFailedCallback(): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $this->app->make(Dispatcher::class)->listen(
            TenantContextRestored::class,
            static function (): never {
                throw new RuntimeException('Listener failed.');
            },
        );

        try {
            $tenancy->forTenant(
                $target,
                static function (): void {
                    Queue::connection('sync')->push(
                        new RequiredTenantJob,
                    );
                },
            );
            $this->fail('Expected the restoration listener to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Listener failed.', $exception->getMessage());
            $this->assertSame(
                $target->id,
                TenantQueueObservation::$failedTenantKey,
            );
            $this->assertSame(1, TenantQueueObservation::$failedCount);
            $this->assertSame($caller->id, $tenancy->tenantKey());
        }
    }

    /**
     * Assert contradictory marker policy is rejected at payload creation.
     */
    public function testContradictoryMarkersAreRejectedAtDispatch(): void
    {
        $this->expectException(MisconfigurationException::class);

        Queue::connection('sync')->push(
            new ContradictoryTenantJob,
        );
    }

    /**
     * Assert payload filtering preserves unrelated visible and hidden Context.
     */
    public function testPayloadFilterRemovesOnlyTenantContext(): void
    {
        Context::add('trace_id', 'trace');
        Context::addHidden('hypervel:queue:unique:key', 'unique');
        $payload = [
            'data' => ['command' => new CentralTenantCapturingJob],
            'hypervel:log:context' => Context::dehydrate(),
        ];

        $filtered = $this->app->make(TenantJobContext::class)
            ->filterPayload('sync', null, $payload);
        $context = $filtered['hypervel:log:context'];

        $this->assertArrayHasKey('trace_id', $context['data']);
        $this->assertArrayNotHasKey(
            TenancyManager::LOG_CONTEXT_KEY,
            $context['data'],
        );
        $this->assertArrayHasKey(
            'hypervel:queue:unique:key',
            $context['hidden'],
        );
    }

    /**
     * Assert wrapped work follows dispatch context rather than inner markers.
     */
    public function testWrapperDoesNotApplyMarkersFromItsWrappedClass(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $payload = [
            'data' => [
                'command' => new CallQueuedListener(
                    CentralQueuedListener::class,
                    'handle',
                    [],
                ),
            ],
            'hypervel:log:context' => Context::dehydrate(),
        ];

        $filtered = $this->app->make(TenantJobContext::class)
            ->filterPayload('sync', null, $payload);

        $this->assertSame([], $filtered);
        $this->assertArrayHasKey(
            TenancyManager::LOG_CONTEXT_KEY,
            $payload['hypervel:log:context']['data'],
        );
    }

    /**
     * Assert tenant context is restored before log Context hydrates tenant-owned models on a real worker.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testRestoresTenantBeforeLogContextHydratesTenantOwnedModels(): void
    {
        Schema::create('tenant_queue_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        try {
            $caller = $this->tenant('caller');
            $target = $this->tenant('target');
            $tenancy = $this->app->make(TenancyManager::class);
            $tenancy->setTenant($target);
            $model = TenantQueuedModel::create([
                'id' => (string) Str::uuid(),
                'name' => 'Context model',
            ]);

            Context::add('subject', $model);
            Queue::connection('database')->push(new ContextModelCapturingJob);

            Context::flush();
            $tenancy->setTenant($caller);

            $this->workDatabaseQueue();

            $this->assertSame(
                [['tenant' => $target->id, 'name' => 'Context model']],
                TenantQueueObservation::$models,
            );
            $this->assertSame($caller->id, $tenancy->tenantKey());
            $this->assertSame(0, DB::table('failed_jobs')->count());
        } finally {
            Schema::dropIfExists('tenant_queue_models');
        }
    }

    /**
     * Assert a missing tenant-owned model in public Context fails the job without leaking caller context.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testMissingTenantOwnedModelInLogContextFailsWithoutLeakingCaller(): void
    {
        Schema::create('tenant_queue_models', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        try {
            $caller = $this->tenant('caller');
            $target = $this->tenant('target');
            $tenancy = $this->app->make(TenancyManager::class);
            $tenancy->setTenant($target);
            $model = TenantQueuedModel::create([
                'id' => (string) Str::uuid(),
                'name' => 'Deleted context model',
            ]);

            Context::add('subject', $model);
            Queue::connection('database')->push(new ContextModelCapturingJob);
            $model->delete();

            Context::flush();
            $tenancy->setTenant($caller);

            $this->workDatabaseQueue();

            $this->assertSame([], TenantQueueObservation::$models);
            $this->assertSame(1, DB::table('failed_jobs')->count());
            $this->assertSame($caller->id, $tenancy->tenantKey());
        } finally {
            Schema::dropIfExists('tenant_queue_models');
        }
    }

    /**
     * Assert coroutine-backed deferred queues establish the transported tenant and restore the caller.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testDeferredCoroutineQueueRestoresTenantAndCallerFrame(): void
    {
        $caller = $this->tenant('caller');
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);

        [$callerAfter] = parallel([
            static function () use ($tenancy, $target, $caller): ?string {
                $tenancy->setTenant($target);
                Queue::connection('deferred')->push(new TenantCapturingJob);
                $tenancy->setTenant($caller);

                return $tenancy->tenantKey();
            },
        ]);

        $this->assertSame([$target->id], TenantQueueObservation::$handled);
        $this->assertSame($caller->id, $callerAfter);
    }

    /**
     * Assert the timeout monitor establishes tenant context in its separate coroutine without leaking state.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    public function testTimeoutMonitorEstablishesTenantContextForTerminalCallbacks(): void
    {
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);
        Queue::connection('database')->push(new RequiredTenantJob);
        $tenancy->forgetTenant();

        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job);

        $cache = new CacheRepository(new WorkerArrayStore);
        $cache->put('timeout-marker', true, 60);
        $marker = new JobProcessingMarker($cache, 'timeout-marker');

        $timedOutTenant = null;
        $failedEvents = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            JobTimedOut::class,
            static function () use ($tenancy, &$timedOutTenant): void {
                $timedOutTenant = $tenancy->tenantKey();
            },
        );
        $events->listen(
            JobFailed::class,
            static function () use (&$failedEvents): void {
                ++$failedEvents;
            },
        );

        $worker = $this->timeoutWorker();

        [$monitorTenantAfter] = parallel([
            static function () use ($worker, $job, $marker, $tenancy): ?string {
                $worker->invokeHandleTimeoutJob($job, new WorkerOptions(maxTries: 1), $marker);

                return $tenancy->tenantKey();
            },
        ]);

        $this->assertSame(1, TenantQueueObservation::$failedCount);
        $this->assertSame(1, $failedEvents);
        $this->assertSame($target->id, TenantQueueObservation::$failedTenantKey);
        $this->assertSame($target->id, $timedOutTenant);
        $this->assertFalse($cache->has('timeout-marker'));
        $this->assertNull($monitorTenantAfter);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * Assert a context lookup failure in the timeout monitor does not suppress cleanup or double-fail.
     */
    #[Group('tenancy-security-invariant-queue-tenant-restore')]
    #[TestWith(['transient'], 'transient repository failure')]
    #[TestWith(['missing'], 'missing tenant')]
    public function testTimeoutMonitorPreservesCleanupAndNeverDoubleFailsWhenContextSetupFails(string $failureMode): void
    {
        $target = $this->tenant('target');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($target);
        Queue::connection('database')->push(new RequiredTenantJob);
        $tenancy->forgetTenant();

        $job = Queue::connection('database')->pop('default');
        $this->assertNotNull($job);

        $tenants = Double::for(TenantRepository::class)->strict();

        if ($failureMode === 'transient') {
            $tenants->expects('findConfirmedByKey')
                ->with($target->id)
                ->throws(new RuntimeException('Repository unavailable.'));
        } else {
            $tenants->expects('findConfirmedByKey')
                ->with($target->id)
                ->returns(null);
        }

        $this->replaceTenantJobContext($tenants);

        $reported = [];
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->allows('report')->resolves(static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $cache = new CacheRepository(new WorkerArrayStore);
        $cache->put('timeout-marker-fail', true, 60);
        $marker = new JobProcessingMarker($cache, 'timeout-marker-fail');

        $timedOutEvents = 0;
        $failedEvents = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            JobTimedOut::class,
            static function () use (&$timedOutEvents): void {
                ++$timedOutEvents;
            },
        );
        $events->listen(
            JobFailed::class,
            static function () use (&$failedEvents): void {
                ++$failedEvents;
            },
        );

        $worker = $this->timeoutWorker($exceptions);
        $worker->invokeHandleTimeoutJob($job, new WorkerOptions(maxTries: 1), $marker);

        $this->assertCount(1, $reported);
        $this->assertSame(1, TenantQueueObservation::$failedCount);
        $this->assertSame(1, $failedEvents);
        $this->assertNull(TenantQueueObservation::$failedTenantKey);
        $this->assertSame(1, $timedOutEvents);
        $this->assertFalse($cache->has('timeout-marker-fail'));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function testCentralNoContextJobSkipsLogContextAllocation(): void
    {
        $observed = [];
        $this->app->make(Dispatcher::class)->listen(
            JobProcessed::class,
            static function () use (&$observed): void {
                $observed[] = ContextRepository::hasInstance();
            },
        );

        Queue::connection('sync')->push(new CentralTenantCapturingJob);

        $this->assertSame([null], TenantQueueObservation::$handled);
        $this->assertSame([false], $observed);
    }

    /**
     * Replace the registered queue context handler.
     */
    protected function replaceTenantJobContext(
        TenantRepository $tenants,
    ): void {
        $jobs = new TenantJobContext(
            $this->app->make(TenancyManager::class),
            $tenants,
            $this->app->make(ConfigRepository::class),
            $this->app->make(Dispatcher::class),
        );

        $this->app->instance(TenantJobContext::class, $jobs);

        Queue::establishJobContextUsing(null);
        Queue::establishJobContextUsing($jobs->isolate(...));
        Queue::establishJobContextUsing(static function (Job $job) use ($jobs): null {
            $jobs->establish($job);

            return null;
        });
        Queue::resolveJobLockScopeUsing($jobs->resolveLockScope(...));
    }

    /**
     * Build a worker exposing handleTimeoutJob for monitor-coroutine testing.
     */
    protected function timeoutWorker(?ExceptionHandler $exceptions = null): TimeoutExposingWorker
    {
        return new TimeoutExposingWorker(
            $this->app->make('queue'),
            $this->app->make(Dispatcher::class),
            $exceptions ?? $this->app->make(ExceptionHandler::class),
            static fn (): bool => false,
            $this->app->make('cache'),
        );
    }

    /**
     * Process one database-backed job.
     */
    protected function workDatabaseQueue(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
            '--memory' => 1024,
        ])->assertExitCode(0);
    }

    /**
     * Create a tenant for queue restoration.
     */
    protected function tenant(
        string $slug,
        TenantStatus $status = TenantStatus::Active,
    ): Tenant {
        $tenant = Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        if ($status !== TenantStatus::Active) {
            DB::table('tenants')->where('id', $tenant->id)->update([
                'status' => $status->value,
            ]);
            $tenant->refresh();
        }

        return $tenant;
    }
}

class TenantCapturingJob implements ShouldQueue
{
    /**
     * Capture the current tenant.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$handled[] = $tenancy->tenantKey();
    }
}

class StringTenantCapturingJob
{
    /**
     * Capture the restored tenant for a string-handler job.
     */
    public function fire(Job $job, array $data): void
    {
        TenantQueueObservation::$handled[] = app(TenancyManager::class)->tenantKey();
    }
}

class CentralTenantCapturingJob extends TenantCapturingJob implements NotTenantAware
{
}

class RequiredTenantJob extends TenantCapturingJob implements TenantRequired
{
    /**
     * Capture tenant context made available to failed callbacks.
     */
    public function failed(): void
    {
        ++TenantQueueObservation::$failedCount;
        TenantQueueObservation::$failedTenantKey = app(
            TenancyManager::class,
        )->tenantKey();
    }
}

class ContradictoryTenantJob extends TenantCapturingJob implements NotTenantAware, TenantRequired
{
}

class EnterTenantMaintenanceJob implements ShouldQueue
{
    /**
     * Put the current tenant into maintenance.
     */
    public function handle(EnterMaintenance $maintenance, TenancyManager $tenancy): void
    {
        $tenant = $tenancy->tenantOrFail();
        assert($tenant instanceof Tenant);
        $maintenance->handle($tenant);
    }
}

class NestedTenantJob implements ShouldQueue
{
    /**
     * Create a nested tenant job.
     */
    public function __construct(
        public string $innerTenantKey,
    ) {
    }

    /**
     * Dispatch an inner sync job under another tenant.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$nested[] = 'outer:' . $tenancy->tenantKey();

        $tenancy->forTenant(
            $this->innerTenantKey,
            function (): void {
                Queue::connection('sync')->push(
                    new NestedTenantCapturingJob,
                );
            },
        );

        TenantQueueObservation::$nested[] = 'outer:' . $tenancy->tenantKey();
    }
}

class NestedTenantCapturingJob implements ShouldQueue
{
    /**
     * Capture the nested tenant.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$nested[] = 'inner:' . $tenancy->tenantKey();
    }
}

class TenantWriteJob implements ShouldQueue
{
    /**
     * Attempt a scoped write from a nested job.
     */
    public function handle(TenancyManager $tenancy): void
    {
        $tenancy->ensureTenantWriteAllowed('nested job');
    }
}

class TenantStateCapturingJob implements ShouldQueue
{
    /**
     * Capture the complete job trust frame.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$states[] = [
            'tenant' => $tenancy->tenantKey(),
            'bypassed' => $tenancy->isBypassed(),
            'role' => $tenancy->currentRole()?->name,
            'resolution' => $tenancy->resolution()?->resolver,
        ];
    }
}

class TenantQueuedModel extends Model
{
    use TenantScoped;

    protected ?string $table = 'tenant_queue_models';

    protected array $guarded = [];

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;
}

class SerializedTenantModelJob implements ShouldQueue
{
    use SerializesModels;

    /**
     * Create a serialized tenant-model job.
     */
    public function __construct(
        public TenantQueuedModel $model,
    ) {
    }

    /**
     * Capture the restored model and tenant.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$models[] = [
            'tenant' => $tenancy->tenantKey(),
            'name' => $this->model->name,
        ];
    }
}

class ContextModelCapturingJob implements ShouldQueue
{
    /**
     * Capture a tenant-owned model hydrated from public log Context.
     */
    public function handle(TenancyManager $tenancy): void
    {
        $model = Context::get('subject');
        assert($model instanceof TenantQueuedModel);

        TenantQueueObservation::$models[] = [
            'tenant' => $tenancy->tenantKey(),
            'name' => $model->name,
        ];
    }
}

class TimeoutExposingWorker extends Worker
{
    /**
     * Expose handleTimeoutJob for timeout-monitor tests.
     */
    public function invokeHandleTimeoutJob(
        Job $job,
        WorkerOptions $options,
        ?JobProcessingMarker $processingMarker = null,
    ): void {
        $this->handleTimeoutJob($job, $options, $processingMarker);
    }
}

class RetryingTenantJob implements ShouldQueue, TenantRequired
{
    public static bool $failNext = true;

    /**
     * Capture the tenant and fail the first attempt.
     */
    public function handle(TenancyManager $tenancy): void
    {
        TenantQueueObservation::$retried[] = $tenancy->tenantKey();

        if (static::$failNext) {
            static::$failNext = false;

            throw new RuntimeException('Retry the tenant job.');
        }
    }

    /**
     * Capture tenant context made available to failed callbacks.
     */
    public function failed(): void
    {
        ++TenantQueueObservation::$retryFailedCount;
        TenantQueueObservation::$failedTenantKey = app(
            TenancyManager::class,
        )->tenantKey();
    }
}

class TenantUrlCapturingJob implements ShouldQueue
{
    /**
     * Capture a lazily generated tenant URL.
     */
    public function handle(): void
    {
        TenantQueueObservation::$urls[] = URL::route('tenant.queue');
    }
}

class CentralQueuedListener implements NotTenantAware
{
    /**
     * Handle the wrapped event.
     */
    public function handle(): void
    {
    }
}

class TenantQueueObservation
{
    /**
     * @var list<?string>
     */
    public static array $handled = [];

    /**
     * @var list<string>
     */
    public static array $nested = [];

    public static ?string $failedTenantKey = null;

    public static int $failedCount = 0;

    /**
     * @var list<array{
     *     tenant: ?string,
     *     bypassed: bool,
     *     role: ?string,
     *     resolution: ?string
     * }>
     */
    public static array $states = [];

    /**
     * @var list<array{tenant: ?string, name: string}>
     */
    public static array $models = [];

    /**
     * @var list<?string>
     */
    public static array $retried = [];

    public static int $retryFailedCount = 0;

    /**
     * @var list<string>
     */
    public static array $urls = [];

    /**
     * Reset queue job observations.
     */
    public static function reset(): void
    {
        static::$handled = [];
        static::$nested = [];
        static::$failedTenantKey = null;
        static::$failedCount = 0;
        static::$states = [];
        static::$models = [];
        static::$retried = [];
        static::$retryFailedCount = 0;
        static::$urls = [];
        RetryingTenantJob::$failNext = true;
    }
}
