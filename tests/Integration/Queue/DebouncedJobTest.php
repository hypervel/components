<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\DebouncedJobTest;

use Exception;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Queueable;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\CacheManager;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Events\JobDebounced;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Cache as CacheFacade;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Integration\Queue\QueueTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

use function serialize;
use function unserialize;

#[WithMigration]
#[WithMigration('cache')]
#[WithMigration('queue')]
class DebouncedJobTest extends QueueTestCase
{
    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('cache.coordination_store', 'database');
        $config->set('queue.default', env('QUEUE_CONNECTION', 'database'));
    }

    public function testDebouncedJobDispatchesAndExecutes(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        DebouncedTestJob::resetState();

        dispatch(new DebouncedTestJob('entity-1'));
        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true]);

        $this->assertTrue(DebouncedTestJob::$handled);
    }

    public function testSupersededDebouncedJobIsSkipped(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        DebouncedTestJob::resetState();

        // Dispatch two jobs with the same debounce identity.
        // The second dispatch supersedes the first.
        dispatch(new DebouncedTestJob('entity-1'));
        dispatch(new DebouncedTestJob('entity-1'));

        // Advance time past the debounce window so jobs become available.
        $this->travelTo(CarbonImmutable::now()->addSeconds(31));

        // Process both jobs from the queue.
        $this->runQueueWorkerCommand(['--once' => true], 2);

        // Only the second (latest) dispatch should have executed.
        $this->assertSame(1, DebouncedTestJob::$handleCount);
    }

    public function testTokenPersistsAfterSuccessfulExecution(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        DebouncedTestJob::resetState();

        dispatch($job = new DebouncedTestJob('entity-1'));
        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true]);

        $this->assertTrue($job::$handled);

        // Debounce token persists after execution (cleaned up by GC TTL)
        // to prevent a race where a superseded job sees an empty cache
        // and executes via fail-open.
        $this->assertNotNull(
            $this->app->make(CacheManager::class)->coordinationStore()->get(DebounceLock::getKey($job))
        );
    }

    public function testFailedDebouncedJobStillCallsHandler(): void
    {
        DebouncedTestFailJob::resetState();

        $this->expectException(Exception::class);

        try {
            dispatch_sync(new DebouncedTestFailJob('entity-1'));
        } finally {
            $this->assertTrue(DebouncedTestFailJob::$handled);
        }
    }

    public function testJobDebouncedEventFiresForSupersededJob(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        $firedCount = 0;

        Event::listen(JobDebounced::class, function () use (&$firedCount): void {
            ++$firedCount;
        });

        dispatch(new DebouncedTestJob('entity-1'));
        dispatch(new DebouncedTestJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true], 2);

        $this->assertSame(1, $firedCount);
    }

    public function testDebouncedAndUniqueThrowsLogicException(): void
    {
        $this->expectExceptionObject(new LogicException('debounced job cannot also implement ShouldBeUnique'));

        DebouncedAndUniqueTestJob::dispatch('entity-1');
    }

    public function testDebouncedAndUniqueDoesNotAcquireUniqueLockBeforeThrowing(): void
    {
        $job = new DebouncedAndUniqueTestJob('entity-1');

        try {
            $pending = dispatch($job);
            unset($pending);

            $this->fail('Expected a LogicException to be thrown.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('debounced job cannot also implement ShouldBeUnique', $exception->getMessage());
        }

        $cache = $this->app->make(CacheManager::class)->coordinationStore();
        $uniqueLock = $cache->lock(UniqueLock::getKey($job), 10);

        $this->assertTrue($uniqueLock->get());

        $uniqueLock->forceRelease();
    }

    public function testDebounceOwnerSurvivesSerialization(): void
    {
        $job = new DebouncedTestJob('entity-1');
        $job->debounceOwner = 'test-owner-token-123';

        $restored = unserialize(serialize($job));

        $this->assertSame('test-owner-token-123', $restored->debounceOwner);
    }

    public function testDifferentDebounceIdsDoNotInterfere(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        DebouncedTestJob::resetState();

        dispatch(new DebouncedTestJob('entity-1'));
        dispatch(new DebouncedTestJob('entity-2'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true], 2);

        // Both should execute — different identities.
        $this->assertSame(2, DebouncedTestJob::$handleCount);
    }

    public function testDebounceLockKeyFormat(): void
    {
        $job = new DebouncedTestJob('entity-1');

        $key = DebounceLock::getKey($job);

        $this->assertStringStartsWith('hypervel:queue:debounce:', $key);
        $this->assertStringEndsWith(':entity-1', $key);
    }

    public function testQueueFakeCapturesDebouncedJob(): void
    {
        Queue::fake();

        DebouncedTestJob::dispatch('entity-1');

        Queue::assertPushed(DebouncedTestJob::class);
    }

    public function testScopedQueueFakeReleasesDebounceState(): void
    {
        $job = new DebouncedWithMaxWaitJob('entity-1');
        $cache = $this->app->make(CacheManager::class)->coordinationStore();
        $key = DebounceLock::getKey($job);

        Queue::fakeFor(function () use ($job, $cache, $key): void {
            dispatch($job);

            $this->assertTrue($cache->has($key));
            $this->assertTrue($cache->has($key . ':first_dispatched_at'));
        });

        $this->assertNull($cache->get($key));
        $this->assertNull($cache->get($key . ':first_dispatched_at'));
    }

    public function testBusFakeRetainsDebounceMaximumWaitState(): void
    {
        Bus::fake();

        $pending = dispatch(new DebouncedWithMaxWaitJob('entity-1'));
        unset($pending);

        $this->travelTo(CarbonImmutable::now()->addSeconds(61));

        $job = new DebouncedWithMaxWaitJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        $this->assertSame(0, $job->delay);
        Bus::assertDispatchedTimes(DebouncedWithMaxWaitJob::class, 2);
    }

    public function testJobExecutesWhenCacheTokenIsEvicted(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        DebouncedTestJob::resetState();

        dispatch($job = new DebouncedTestJob('entity-1'));

        // Simulate cache eviction by manually removing the debounce token.
        $this->app->make(CacheManager::class)->coordinationStore()->forget(DebounceLock::getKey($job));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true]);

        // Job should execute (fail-open) even though token was evicted.
        $this->assertTrue(DebouncedTestJob::$handled);
    }

    public function testOwnerAwareReleaseDoesNotWipeNewerLock(): void
    {
        $lock = new DebounceLock($this->app->make(CacheManager::class));

        $jobA = new DebouncedTestJob('entity-1');
        $jobB = new DebouncedTestJob('entity-1');

        $ownerA = $lock->acquire($jobA)['owner'];
        $ownerB = $lock->acquire($jobB)['owner'];

        // Releasing with A's owner should not wipe B's token.
        $lock->release($jobA, $ownerA);

        // B should still be the current owner.
        $this->assertSame($ownerB, $lock->getCurrentOwner($jobB));
    }

    public function testReleaseClearsMaxWaitTimestamp(): void
    {
        $lock = new DebounceLock($this->app->make(CacheManager::class));
        $job = new DebouncedWithMaxWaitJob('entity-1');

        $first = $lock->acquire($job);

        $this->assertFalse($first['maxWaitExceeded']);

        // Simulate rollback cleanup.
        $lock->release($job, $first['owner']);

        $this->assertNull($this->app->make(CacheManager::class)->coordinationStore()->get(DebounceLock::getKey($job) . ':first_dispatched_at'));

        // If timestamp cleanup worked, max wait should not appear exceeded.
        $this->travelTo(CarbonImmutable::now()->addSeconds(61));

        $second = $lock->acquire($job);

        $this->assertFalse($second['maxWaitExceeded']);
    }

    public function testSupersededDebouncedJobDoesNotDispatchChain(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        DebouncedTestJob::resetState();
        ChainReceiverJob::resetState();

        // First dispatch with a chain — will be superseded.
        dispatch(new DebouncedTestJob('entity-1'))->chain([new ChainReceiverJob]);

        // Second dispatch supersedes the first (no chain).
        dispatch(new DebouncedTestJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true], 2);

        // Only the second dispatch should have executed.
        $this->assertSame(1, DebouncedTestJob::$handleCount);

        // Chain from superseded job should not have been dispatched.
        $this->assertFalse(ChainReceiverJob::$handled);
        $this->assertSame(0, Queue::size());
    }

    public function testDebounceViaUsesCustomCacheStore(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        DebouncedWithCustomCacheJob::resetState();

        dispatch(new DebouncedWithCustomCacheJob('entity-1'));

        $key = DebounceLock::getKey(new DebouncedWithCustomCacheJob('entity-1'));

        // Token should exist in the custom 'array' store.
        $this->assertNotNull(CacheFacade::store('array')->get($key));

        // Token should not exist in the default 'database' store.
        $this->assertNull(CacheFacade::store('database')->get($key));
    }

    public function testMaxDebounceWaitForcesImmediateExecution(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        DebouncedWithMaxWaitJob::resetState();

        // First dispatch at t=0.
        dispatch(new DebouncedWithMaxWaitJob('entity-1'));

        // Second dispatch at t=50 (within maxWait of 60s).
        $this->travelTo(CarbonImmutable::now()->addSeconds(50));
        dispatch(new DebouncedWithMaxWaitJob('entity-1'));

        // Third dispatch at t=61 — exceeds maxWait.
        $this->travelTo(CarbonImmutable::now()->addSeconds(11));
        $job = new DebouncedWithMaxWaitJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        // The job should be queued with delay=0 since max wait was exceeded.
        $this->assertSame(0, $job->delay);
    }

    public function testMaxDebounceWaitCanBeSetWithAProperty(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        dispatch(new DebouncedWithMaxWaitPropertyJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(61));
        $job = new DebouncedWithMaxWaitPropertyJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        $this->assertSame(0, $job->delay);
    }

    public function testMaxDebounceWaitPropertyTakesPrecedenceOverTheAttribute(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        dispatch(new DebouncedWithMaxWaitPropertyAndAttributeJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(61));
        $job = new DebouncedWithMaxWaitPropertyAndAttributeJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        $this->assertSame(0, $job->delay);
    }

    public function testLongMaxDebounceWaitTakesEffectUnderSustainedDispatch(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        // Keep dispatching up to the 300-second floor until a 295-second cap fires.
        for ($elapsed = 0; $elapsed <= 300; $elapsed += 20) {
            if ($elapsed > 0) {
                $this->travelTo(CarbonImmutable::now()->addSeconds(20));
            }

            $job = new DebouncedWithMaxWaitPropertyJob('entity-295');
            $job->debounceMaxWait = 295;
            dispatch($job);

            $this->assertSame($elapsed >= 295 ? 0 : 30, $job->delay);
        }

        // Keep dispatching past the 300-second default floor until the 600-second cap fires.
        foreach ([30, 30, 30, 0] as $index => $expectedDelay) {
            if ($index > 0) {
                $this->travelTo(CarbonImmutable::now()->addSeconds(200));
            }

            $job = new DebouncedWithMaxWaitPropertyJob('entity-1');
            $job->debounceMaxWait = 600;
            dispatch($job);

            $this->assertSame($expectedDelay, $job->delay);
        }
    }

    public function testMaxDebounceWaitExpiresWithAnAbandonedOwnerToken(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        $job = new DebouncedWithMaxWaitJob('entity-abandoned');
        dispatch($job);

        $this->assertSame(30, $job->delay);

        // Once the 300-second owner token expires, a fresh burst starts debouncing again.
        $this->travelTo(CarbonImmutable::now()->addSeconds(310));

        $fresh = new DebouncedWithMaxWaitJob('entity-abandoned');
        dispatch($fresh);

        $this->assertSame(30, $fresh->delay);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMaxDebounceWaitStartsOverAfterTheDebouncedJobCompletes(bool $skip): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        DebouncedWithMaxWaitJob::resetState();
        if ($skip) {
            $this->app->make('events')->listen(JobProcessing::class, static fn (JobProcessing $event) => $event->job->delete());
        }

        dispatch($first = new DebouncedWithMaxWaitJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true]);

        $this->assertSame($skip ? 0 : 1, DebouncedWithMaxWaitJob::$handleCount);
        $this->assertNotNull($this->app->make(CacheManager::class)->coordinationStore()->get(DebounceLock::getKey($first)));

        // Second dispatch at t=92, long after the first job stopped waiting.
        $this->travelTo(CarbonImmutable::now()->addSeconds(61));

        $job = new DebouncedWithMaxWaitJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        // The job should be debounced again rather than forced to run immediately.
        $this->assertSame(30, $job->delay);
    }

    public function testMaxDebounceWaitIsNotReleasedWhenMiddlewareReleasesTheJob(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        dispatch(new DebouncedWithReleasingMiddlewareJob('entity-1'));

        $this->travelTo(CarbonImmutable::now()->addSeconds(31));
        $this->runQueueWorkerCommand(['--once' => true]);

        $this->travelTo(CarbonImmutable::now()->addSeconds(30));

        $job = new DebouncedWithReleasingMiddlewareJob('entity-1');
        $pending = dispatch($job);
        unset($pending);

        $this->assertSame(0, $job->delay);
    }

    public function testDebounceWithoutMaxWaitAllowsIndefiniteDelay(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        // Regular debounced job (no maxWait) — delay should always be the debounce value.
        $job1 = new DebouncedTestJob('entity-1');
        $pending = dispatch($job1);
        unset($pending);

        $this->assertSame(30, $job1->delay);

        // Dispatch again much later — still gets the full delay.
        $this->travelTo(CarbonImmutable::now()->addMinutes(10));
        $job2 = new DebouncedTestJob('entity-1');
        $pending2 = dispatch($job2);
        unset($pending2);

        $this->assertSame(30, $job2->delay);
    }

    public function testDebounceLockReadsMaxWaitFromAttribute(): void
    {
        $lock = new DebounceLock($this->app->make(CacheManager::class));

        $this->assertSame(60, $lock->getMaxDebounceWait(new DebouncedWithMaxWaitJob('entity-1')));
    }

    public function testChildDebouncedJobInheritsFromParent(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['sync', 'beanstalkd']);

        ChildOfDebouncedTestJob::resetState();

        // Dispatch two jobs with the same debounce identity.
        // The second dispatch supersedes the first.
        dispatch(new ChildOfDebouncedTestJob('entity-1'));
        dispatch(new ChildOfDebouncedTestJob('entity-1'));

        // Advance time past the debounce window so jobs become available.
        $this->travelTo(CarbonImmutable::now()->addSeconds(31));

        // Process both jobs from the queue.
        $this->runQueueWorkerCommand(['--once' => true], 2);

        // Only the second (latest) dispatch should have executed.
        $this->assertSame(1, ChildOfDebouncedTestJob::$handleCount);
    }
}

#[DebounceFor(30)]
class DebouncedTestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    public static int $handleCount = 0;

    public function __construct(public string $entityId)
    {
    }

    public static function resetState(): void
    {
        static::$handled = false;
        static::$handleCount = 0;
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
        static::$handled = true;
        ++static::$handleCount;
    }
}

#[DebounceFor(30)]
class DebouncedTestFailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public static bool $handled = false;

    public function __construct(public string $entityId)
    {
    }

    public static function resetState(): void
    {
        static::$handled = false;
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
        static::$handled = true;

        throw new Exception;
    }
}

#[DebounceFor(30)]
class DebouncedAndUniqueTestJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $entityId)
    {
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
    }
}

class ChainReceiverJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    public static function resetState(): void
    {
        static::$handled = false;
    }

    public function handle(): void
    {
        static::$handled = true;
    }
}

#[DebounceFor(30)]
class DebouncedWithCustomCacheJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    public function __construct(public string $entityId)
    {
    }

    public static function resetState(): void
    {
        static::$handled = false;
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function debounceVia(): Cache
    {
        return Container::getInstance()
            ->make(CacheFactory::class)
            ->store('array');
    }

    public function handle(): void
    {
        static::$handled = true;
    }
}

#[DebounceFor(30, maxWait: 60)]
class DebouncedWithMaxWaitJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static int $handleCount = 0;

    public function __construct(public string $entityId)
    {
    }

    public static function resetState(): void
    {
        static::$handleCount = 0;
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
        ++static::$handleCount;
    }
}

class DebouncedWithMaxWaitPropertyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $debounceFor = 30;

    public int $debounceMaxWait = 60;

    public function __construct(public string $entityId)
    {
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30, maxWait: 600)]
class DebouncedWithMaxWaitPropertyAndAttributeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $debounceMaxWait = 60;

    public function __construct(public string $entityId)
    {
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
    }
}

#[DebounceFor(30, maxWait: 60)]
class DebouncedWithReleasingMiddlewareJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $entityId)
    {
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function middleware(): array
    {
        return [new ReleaseDebouncedJobMiddleware];
    }

    public function handle(): void
    {
    }
}

class ReleaseDebouncedJobMiddleware
{
    public function handle(mixed $job, mixed $next): void
    {
        $job->release();
    }
}

class ChildOfDebouncedTestJob extends DebouncedTestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public static int $handleCount = 0;

    public function __construct(public string $entityId)
    {
    }

    public static function resetState(): void
    {
        static::$handleCount = 0;
    }

    public function debounceId(): string
    {
        return $this->entityId;
    }

    public function handle(): void
    {
        ++static::$handleCount;
    }
}
