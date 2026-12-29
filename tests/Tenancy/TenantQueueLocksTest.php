<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Broadcasting\Channel;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Queueable;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Broadcasting\ShouldBeUnique as ShouldBroadcastBeUnique;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Cache\Repository as CacheContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use RuntimeException;

use function dispatch;
use function Hypervel\Coroutine\parallel;
use function json_decode;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
#[WithMigration('queue')]
class TenantQueueLocksTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure queue connections and stores for tenant lock tests.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'worker-array',
            'cache.stores.tenant-array' => [
                'driver' => 'tenant',
                'store' => 'array',
            ],
            'queue.default' => 'database',
            'queue.outbox.databases' => ['testing'],
            'queue.connections.central-database' => [
                'driver' => 'database',
                'table' => 'jobs',
                'queue' => 'default',
                'retry_after' => 90,
                'after_commit' => false,
                'central' => true,
            ],
            'queue.connections.outbox-redis' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => 'default',
                'retry_after' => 90,
                'after_commit' => false,
                'outbox' => true,
            ],
        ]);
    }

    /**
     * Reset static lock-test observations before each test.
     */
    protected function setUp(): void
    {
        TenantLockObservation::reset();

        parent::setUp();
    }

    public function testUniqueJobsAreTenantScopedAndReleasedViaRecordedPayload(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantUniqueLockJob('order-1'));
            dispatch(new TenantUniqueLockJob('order-1'));
        });

        $tenancy->forTenant($tenantB, static function (): void {
            dispatch(new TenantUniqueLockJob('order-1'));
        });

        $this->assertSame(2, DB::table('jobs')->count());

        $this->workDatabaseQueue();
        $this->workDatabaseQueue();

        $this->assertSame([
            $tenantA->id . ':order-1',
            $tenantB->id . ':order-1',
        ], TenantLockObservation::$handled);

        // Lock was released by recorded key, so tenant A can dispatch the same unique ID again.
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantUniqueLockJob('order-1'));
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testNonQueueableUniqueJobUsesCustomUnnamedRepositoryAndRecordedPayload(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);
        $unnamedCache = new CacheRepository(new WorkerArrayStore);
        NonQueueableTenantUniqueJob::$store = $unnamedCache;

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new NonQueueableTenantUniqueJob('invoice-9'));
            dispatch(new NonQueueableTenantUniqueJob('invoice-9'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            dispatch(new NonQueueableTenantUniqueJob('invoice-9'));
        });

        $this->assertSame(2, DB::table('jobs')->count());

        $this->workDatabaseQueue();
        $this->workDatabaseQueue();

        $this->assertSame([
            $tenantA->id . ':invoice-9',
            $tenantB->id . ':invoice-9',
        ], TenantLockObservation::$handled);

        // Re-acquiring succeeds because the worker released via the recorded key on the unnamed store.
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new NonQueueableTenantUniqueJob('invoice-9'));
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testTenantCacheStoreUniqueJobUsesTenantStoreNameAndReleasesLockOnWorker(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertSame('tenant-array', Cache::store('tenant-array')->getName());

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantCacheStoreUniqueJob('store-1'));
            dispatch(new TenantCacheStoreUniqueJob('store-1'));
        });

        $tenancy->forTenant($tenantB, static function (): void {
            dispatch(new TenantCacheStoreUniqueJob('store-1'));
        });

        $this->assertSame(2, DB::table('jobs')->count());

        $payload = json_decode((string) DB::table('jobs')->orderBy('id')->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('tenant-array', JobContext::hidden($payload, 'hypervel:queue:unique:cache-store'));

        $this->workDatabaseQueue();
        $this->workDatabaseQueue();

        $this->assertSame([
            $tenantA->id . ':store-1',
            $tenantB->id . ':store-1',
        ], TenantLockObservation::$handled);

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantCacheStoreUniqueJob('store-1'));
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testUniqueUntilProcessingReleasesTenantScopedLockBeforeHandle(): void
    {
        $tenantA = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantUniqueUntilProcessingJob('until-proc-1'));
            dispatch(new TenantUniqueUntilProcessingJob('until-proc-1'));
        });

        $this->assertSame(1, DB::table('jobs')->count());

        // Handle re-dispatches the same unique ID for tenant A, which succeeds because the lock released before handle().
        $this->workDatabaseQueue();

        $this->assertSame([$tenantA->id . ':until-proc-1'], TenantLockObservation::$handled);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testCentralAndNotTenantAwareUniqueJobsContendGloballyAcrossTenants(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // NotTenantAware job contends globally across tenants.
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new CentralNotTenantAwareUniqueJob('global-1'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            dispatch(new CentralNotTenantAwareUniqueJob('global-1'));
        });

        $this->assertSame(1, DB::table('jobs')->count());

        // Explicit central connection contends globally across tenants.
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch((new TenantUniqueLockJob('explicit-central'))->onConnection('central-database'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            dispatch((new TenantUniqueLockJob('explicit-central'))->onConnection('central-database'));
        });

        $this->assertSame(2, DB::table('jobs')->count());

        // Class-level Queue::route() targeting a central connection contends globally.
        Queue::route(RoutedCentralUniqueJob::class, 'default', 'central-database');
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new RoutedCentralUniqueJob('routed-central'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            dispatch(new RoutedCentralUniqueJob('routed-central'));
        });

        $this->assertSame(3, DB::table('jobs')->count());
    }

    public function testAfterResponseUniqueDispatchUsesSyncConnectionPolicy(): void
    {
        config()->set('queue.connections.sync.central', true);
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $skipped = 0;
        Event::listen(UniqueJobSkipped::class, static function () use (&$skipped): void {
            ++$skipped;
        });

        $job = new TenantUniqueLockJob('after-response-1');
        $key = UniqueLock::getKeyForConnection($job, 'sync');
        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get());

        try {
            // Run in a child coroutine so Coroutine::defer() completes before assertions.
            parallel([
                static function () use ($tenancy, $tenantA, $tenantB): void {
                    $tenancy->forTenant($tenantA, static function (): void {
                        dispatch(new TenantUniqueLockJob('after-response-1'))->afterResponse();
                    });
                    $tenancy->forTenant($tenantB, static function (): void {
                        dispatch(new TenantUniqueLockJob('after-response-1'))->afterResponse();
                    });
                },
            ]);
        } finally {
            $lock->forceRelease();
        }

        $this->assertSame(2, $skipped);
        $this->assertSame([], TenantLockObservation::$handled);
    }

    public function testQueuedListenerUsesViaQueueRouteAndBroadcastUsesResolvedConnection(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // Listener has viaQueue() only; Queue::forward() routes that queue to the central connection.
        Queue::forward('central-listener-queue', 'default', 'central-database');
        Event::listen(TenantLockEvent::class, RoutedViaQueueUniqueListener::class);
        Event::listen(TenantLockEvent::class, TenantScopedUniqueListener::class);

        $tenancy->forTenant($tenantA, static function (): void {
            Event::dispatch(new TenantLockEvent('evt-1'));
            Event::dispatch(new TenantLockEvent('evt-1'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            Event::dispatch(new TenantLockEvent('evt-1'));
        });

        // RoutedViaQueueUniqueListener ran once globally (1) + TenantScopedUniqueListener once per tenant (2) = 3.
        $this->assertSame(3, DB::table('jobs')->count());

        // Unique broadcast routed to central connection contends globally; tenant-scoped broadcast stays isolated.
        Queue::route(CentralUniqueBroadcastEvent::class, 'default', 'central-database');
        $tenancy->forTenant($tenantA, static function (): void {
            Broadcast::queue(new CentralUniqueBroadcastEvent('b-1'));
            Broadcast::queue(new TenantUniqueBroadcastEvent('b-1'));
            Broadcast::queue(new TenantUniqueBroadcastEvent('b-1'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            Broadcast::queue(new CentralUniqueBroadcastEvent('b-1'));
            Broadcast::queue(new TenantUniqueBroadcastEvent('b-1'));
        });

        // Added 1 central broadcast + 2 tenant broadcasts = 6 total queued jobs.
        $this->assertSame(6, DB::table('jobs')->count());
    }

    public function testDebouncedJobsAndMaxWaitKeysAreTenantScoped(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $jobA1 = new TenantDebouncedJob('sync-1', 'first-a');
        $jobA2 = new TenantDebouncedJob('sync-1', 'second-a');
        $jobB1 = new TenantDebouncedJob('sync-1', 'first-b');

        $keyA = $tenancy->forTenant($tenantA, static fn (): string => DebounceLock::getKey($jobA1));
        $keyB = $tenancy->forTenant($tenantB, static fn (): string => DebounceLock::getKey($jobB1));
        $this->assertNotSame($keyA, $keyB);

        $tenancy->forTenant($tenantA, static function () use ($jobA1, $jobA2): void {
            dispatch($jobA1);
            dispatch($jobA2);
        });
        $tenancy->forTenant($tenantB, static function () use ($jobB1): void {
            dispatch($jobB1);
        });

        $this->assertNotNull(Cache::get($keyA . ':first_dispatched_at'));
        $this->assertNotNull(Cache::get($keyB . ':first_dispatched_at'));

        // Advance time past the debounce delay so all three queued rows become available.
        $this->travel(65)->seconds();

        $this->workDatabaseQueue();
        $this->workDatabaseQueue();
        $this->workDatabaseQueue();

        // Tenant A's first dispatch was superseded; Tenant A's second and Tenant B's dispatch both ran.
        $this->assertSame([
            $tenantA->id . ':second-a',
            $tenantB->id . ':first-b',
        ], TenantLockObservation::$handled);
        $this->assertNull(Cache::get($keyA . ':first_dispatched_at'));
        $this->assertNull(Cache::get($keyB . ':first_dispatched_at'));
    }

    public function testDebouncedQueuedListenerUsesAttemptConnectionAndViaQueueRoute(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        Queue::forward('central-debounce-queue', 'default', 'central-database');
        Event::listen(TenantLockEvent::class, RoutedViaQueueDebouncedListener::class);

        // Dispatched under tenant A then tenant B on a central-routed queue: tenant B supersedes tenant A globally.
        $tenancy->forTenant($tenantA, static function (): void {
            Event::dispatch(new TenantLockEvent('deb-evt'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            Event::dispatch(new TenantLockEvent('deb-evt'));
        });

        $this->travel(65)->seconds();

        $this->workDatabaseQueue('central-database');
        $this->workDatabaseQueue('central-database');

        $this->assertSame(['central:deb-evt'], TenantLockObservation::$handled);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function testWithoutOverlappingScopesByTenantUnlessGloballyOrCentral(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        // Default WithoutOverlapping: holding tenant A's lock blocks A, not B.
        $job = new TenantOverlappingJob('resource-1');
        $middleware = new WithoutOverlapping('resource-1', lockSeconds: 180);
        $lockKeyA = $tenancy->forTenant($tenantA, static fn (): string => $middleware->getLockKey($job));
        $lockKeyB = $tenancy->forTenant($tenantB, static fn (): string => $middleware->getLockKey($job));
        $this->assertNotSame($lockKeyA, $lockKeyB);

        $heldA = Cache::lock($lockKeyA, 60);
        $this->assertTrue($heldA->get());

        $tenancy->forTenant($tenantA, static function (): void {
            Queue::connection('sync')->push(new TenantOverlappingJob('resource-1'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            Queue::connection('sync')->push(new TenantOverlappingJob('resource-1'));
        });
        $heldA->forceRelease();

        $this->assertSame([$tenantB->id . ':resource-1'], TenantLockObservation::$handled);

        // WithoutOverlapping::shared() shares across job classes within the same tenant, not across tenants.
        TenantLockObservation::reset();
        $sharedMiddleware = (new WithoutOverlapping('shared-1', lockSeconds: 180))->shared();
        $sharedKeyA = $tenancy->forTenant($tenantA, static fn (): string => $sharedMiddleware->getLockKey(new SharedOverlappingJobA('shared-1')));
        $sharedKeyAOtherClass = $tenancy->forTenant($tenantA, static fn (): string => $sharedMiddleware->getLockKey(new SharedOverlappingJobB('shared-1')));
        $sharedKeyB = $tenancy->forTenant($tenantB, static fn (): string => $sharedMiddleware->getLockKey(new SharedOverlappingJobA('shared-1')));
        $this->assertSame($sharedKeyA, $sharedKeyAOtherClass);
        $this->assertNotSame($sharedKeyA, $sharedKeyB);

        $heldSharedA = Cache::lock($sharedKeyA, 60);
        $this->assertTrue($heldSharedA->get());
        $tenancy->forTenant($tenantA, static function (): void {
            Queue::connection('sync')->push(new SharedOverlappingJobB('shared-1'));
        });
        $tenancy->forTenant($tenantB, static function (): void {
            Queue::connection('sync')->push(new SharedOverlappingJobB('shared-1'));
        });
        $heldSharedA->forceRelease();

        $this->assertSame([$tenantB->id . ':shared-b:shared-1'], TenantLockObservation::$handled);

        // WithoutOverlapping::globally() contends across tenants on the shared platform key.
        TenantLockObservation::reset();
        $globalMiddleware = (new WithoutOverlapping('platform-1', lockSeconds: 180))->globally();
        $globalKeyA = $tenancy->forTenant($tenantA, static fn (): string => $globalMiddleware->getLockKey(new GlobalOverlappingJob('platform-1')));
        $globalKeyB = $tenancy->forTenant($tenantB, static fn (): string => $globalMiddleware->getLockKey(new GlobalOverlappingJob('platform-1')));
        $this->assertSame($globalKeyA, $globalKeyB);

        $heldGlobal = Cache::lock($globalKeyA, 60);
        $this->assertTrue($heldGlobal->get());
        $tenancy->forTenant($tenantB, static function (): void {
            Queue::connection('sync')->push(new GlobalOverlappingJob('platform-1'));
        });
        $heldGlobal->forceRelease();

        $this->assertSame([], TenantLockObservation::$handled);

        // NotTenantAware job uses global overlap key even without globally().
        $centralKeyA = $tenancy->forTenant($tenantA, static fn (): string => $middleware->getLockKey(new CentralOverlappingJob('resource-1')));
        $centralKeyB = $tenancy->forTenant($tenantB, static fn (): string => $middleware->getLockKey(new CentralOverlappingJob('resource-1')));
        $this->assertSame($centralKeyA, $centralKeyB);
    }

    public function testDeferredLockReleaseAgainstTenantCacheStoreRestoresAcquiringTenantOnRollback(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenantA);

        try {
            DB::transaction(static function () use ($tenancy, $tenantB): void {
                dispatch((new TenantCacheStoreUniqueJob('tx-1'))->afterCommit());

                // Switch away from tenant A before rollback runs the deferred lock release.
                $tenancy->setTenant($tenantB);

                throw new RuntimeException('Force rollback.');
            });
            $this->fail('Expected transaction rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Force rollback.', $exception->getMessage());
        }

        // Caller stays on tenant B, and tenant A's lock in the tenant-scoped cache store was released.
        $this->assertSame($tenantB->id, $tenancy->tenantKey());
        $this->assertSame(0, DB::table('jobs')->count());

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch(new TenantCacheStoreUniqueJob('tx-1'));
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testOutboxForgetReleasesRecordedTenantScopedUniqueLock(): void
    {
        $tenantA = $this->tenant('acme');
        $tenancy = $this->app->make(TenancyManager::class);

        $tenancy->forTenant($tenantA, static function (): void {
            DB::transaction(static function (): void {
                dispatch((new OutboxTenantUniqueJob('outbox-1'))->onConnection('outbox-redis'));
            });
        });

        $outboxUuid = DB::table('job_outbox')->value('uuid');
        $this->assertNotNull($outboxUuid);

        // Duplicate dispatch under tenant A is blocked while the outbox entry holds the lock.
        $tenancy->forTenant($tenantA, static function (): void {
            dispatch((new OutboxTenantUniqueJob('outbox-1'))->onConnection('outbox-redis'));
        });
        $this->assertSame(1, DB::table('job_outbox')->count());

        // Forgetting the outbox entry centrally releases tenant A's recorded scoped unique lock.
        $this->artisan('queue:outbox-forget', [
            'uuid' => (string) $outboxUuid,
            '--force' => true,
        ])->assertExitCode(0);
        $this->assertSame(0, DB::table('job_outbox')->count());

        $tenancy->forTenant($tenantA, static function (): void {
            dispatch((new OutboxTenantUniqueJob('outbox-1'))->onConnection('outbox-redis'));
        });
        $this->assertSame(1, DB::table('job_outbox')->count());
    }

    public function testScheduledUniqueJobsRespectTenantScopeAndNotTenantAware(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $schedule = $this->app->make(Schedule::class);
        $tenantEvent = $schedule->job(new TenantUniqueLockJob('sched-1'));
        $centralEvent = $schedule->job(new CentralNotTenantAwareUniqueJob('sched-global'));

        $tenancy->forTenant($tenantA, fn () => $tenantEvent->run($this->app));
        $tenancy->forTenant($tenantA, fn () => $tenantEvent->run($this->app));
        $tenancy->forTenant($tenantB, fn () => $tenantEvent->run($this->app));

        $tenancy->forTenant($tenantA, fn () => $centralEvent->run($this->app));
        $tenancy->forTenant($tenantB, fn () => $centralEvent->run($this->app));

        // 2 tenant-scoped scheduled jobs (A + B) + 1 global scheduled job = 3.
        $this->assertSame(3, DB::table('jobs')->count());
    }

    /**
     * Process one queued database job.
     */
    protected function workDatabaseQueue(string $connection = 'database'): void
    {
        $this->artisan('queue:work', [
            'connection' => $connection,
            '--once' => true,
            '--tries' => 1,
            '--memory' => 1024,
        ])->assertExitCode(0);
    }

    /**
     * Create a persisted tenant fixture.
     */
    protected function tenant(string $slug): Tenant
    {
        $tenant = new Tenant;
        $tenant->id = (string) Str::uuid7();
        $tenant->name = ucfirst($slug);
        $tenant->slug = $slug;
        $tenant->status = TenantStatus::Active;
        $tenant->save();

        return $tenant;
    }
}

class TenantLockObservation
{
    /** @var list<string> */
    public static array $handled = [];

    /**
     * Reset captured lock-test observations.
     */
    public static function reset(): void
    {
        static::$handled = [];
        NonQueueableTenantUniqueJob::$store = null;
    }
}

class TenantUniqueLockJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct(
        public string $key,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->key;
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':' . $this->key;
    }
}

class NonQueueableTenantUniqueJob implements ShouldBeUnique, ShouldQueue
{
    public static ?CacheContract $store = null;

    public int $uniqueFor = 60;

    public function __construct(
        public string $key,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->key;
    }

    public function uniqueVia(): ?CacheContract
    {
        return static::$store;
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':' . $this->key;
    }
}

class CentralNotTenantAwareUniqueJob extends TenantUniqueLockJob implements NotTenantAware
{
}

class RoutedCentralUniqueJob extends TenantUniqueLockJob
{
}

class TenantCacheStoreUniqueJob extends TenantUniqueLockJob
{
    public function uniqueVia(): CacheContract
    {
        return Cache::store('tenant-array');
    }
}

class OutboxTenantUniqueJob extends TenantUniqueLockJob implements ShouldQueueViaOutbox
{
}

#[DebounceFor(60, maxWait: 120)]
class TenantDebouncedJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $key,
        public string $label,
    ) {
    }

    public function debounceId(): string
    {
        return $this->key;
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':' . $this->label;
    }
}

class TenantLockEvent
{
    public function __construct(
        public string $id,
    ) {
    }
}

class RoutedViaQueueUniqueListener implements ShouldBeUnique, ShouldQueue
{
    public function viaQueue(): string
    {
        return 'central-listener-queue';
    }

    public function uniqueId(TenantLockEvent $event): string
    {
        return $event->id;
    }

    public function handle(TenantLockEvent $event): void
    {
    }
}

class TenantScopedUniqueListener implements ShouldBeUnique, ShouldQueue
{
    public function uniqueId(TenantLockEvent $event): string
    {
        return $event->id;
    }

    public function handle(TenantLockEvent $event): void
    {
    }
}

class CentralUniqueBroadcastEvent implements ShouldBroadcast, ShouldBroadcastBeUnique
{
    public function __construct(
        public string $uniqueId,
    ) {
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('updates')];
    }
}

class TenantUniqueBroadcastEvent implements ShouldBroadcast, ShouldBroadcastBeUnique
{
    public function __construct(
        public string $uniqueId,
    ) {
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('updates')];
    }
}

class TenantOverlappingJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public string $key,
    ) {
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->key, lockSeconds: 180))->dontRelease()];
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':' . $this->key;
    }
}

class SharedOverlappingJobA implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public string $key,
    ) {
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->key, lockSeconds: 180))->shared()->dontRelease()];
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':shared-a:' . $this->key;
    }
}

class SharedOverlappingJobB implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public string $key,
    ) {
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->key, lockSeconds: 180))->shared()->dontRelease()];
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':shared-b:' . $this->key;
    }
}

class GlobalOverlappingJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public string $key,
    ) {
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->key, lockSeconds: 180))->globally()->dontRelease()];
    }

    public function handle(TenancyManager $tenancy): void
    {
        TenantLockObservation::$handled[] = ($tenancy->tenantKey() ?? 'central') . ':global:' . $this->key;
    }
}

class CentralOverlappingJob extends TenantOverlappingJob implements NotTenantAware
{
}

class TenantUniqueUntilProcessingJob extends TenantUniqueLockJob implements ShouldBeUniqueUntilProcessing
{
    public function handle(TenancyManager $tenancy): void
    {
        parent::handle($tenancy);

        if ($this->key === 'until-proc-1') {
            dispatch(new self('until-proc-1'));
        }
    }
}

#[DebounceFor(60, maxWait: 120)]
class RoutedViaQueueDebouncedListener implements ShouldQueue
{
    public function __construct(
        private TenancyManager $tenancy,
    ) {
    }

    public function viaQueue(): string
    {
        return 'central-debounce-queue';
    }

    public function debounceId(TenantLockEvent $event): string
    {
        return $event->id;
    }

    public function handle(TenantLockEvent $event): void
    {
        TenantLockObservation::$handled[] = ($this->tenancy->tenantKey() ?? 'central') . ':' . $event->id;
    }
}
