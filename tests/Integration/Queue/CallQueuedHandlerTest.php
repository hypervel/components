<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\CallQueuedHandlerTest;

use Hypervel\Bus\Batch;
use Hypervel\Bus\Batchable;
use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Dispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobDebounced;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\Jobs\Job as BaseJob;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

use function json_encode;
use function serialize;

class CallQueuedHandlerTest extends TestCase
{
    use VerifiesDoubles;

    public function testJobCanBeDispatched(): void
    {
        CallQueuedHandlerTestJob::$handled = false;

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerTestJob),
        ]);

        $this->assertTrue($job->isDeleted());

        $this->assertTrue(CallQueuedHandlerTestJob::$handled);
    }

    public function testJobCanBeDispatchedThroughMiddleware(): void
    {
        CallQueuedHandlerTestJobWithMiddleware::$handled = false;
        CallQueuedHandlerTestJobWithMiddleware::$middlewareCommand = null;

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize($command = new CallQueuedHandlerTestJobWithMiddleware),
        ]);

        $this->assertTrue($job->isDeleted());

        $this->assertInstanceOf(CallQueuedHandlerTestJobWithMiddleware::class, CallQueuedHandlerTestJobWithMiddleware::$middlewareCommand);
        $this->assertTrue(CallQueuedHandlerTestJobWithMiddleware::$handled);
    }

    public function testJobCanBeDispatchedThroughMiddlewareOnDispatch(): void
    {
        $_SERVER['__test.dispatchMiddleware'] = false;
        CallQueuedHandlerTestJobWithMiddleware::$handled = false;
        CallQueuedHandlerTestJobWithMiddleware::$middlewareCommand = null;

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $command = new CallQueuedHandlerTestJobWithMiddleware;
        $command->through([new TestJobMiddleware]);

        try {
            $instance->call($job, [
                'command' => serialize($command),
            ]);

            $this->assertTrue($job->isDeleted());

            $this->assertInstanceOf(CallQueuedHandlerTestJobWithMiddleware::class, CallQueuedHandlerTestJobWithMiddleware::$middlewareCommand);
            $this->assertTrue(CallQueuedHandlerTestJobWithMiddleware::$handled);
            $this->assertTrue($_SERVER['__test.dispatchMiddleware']);
        } finally {
            unset($_SERVER['__test.dispatchMiddleware']);
        }
    }

    public function testJobIsMarkedAsFailedIfModelNotFoundExceptionIsThrown(): void
    {
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = new FakeJob;

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerExceptionThrowerWithoutDelete),
        ]);

        $this->assertTrue($job->hasFailed());
        $this->assertInstanceOf(ModelNotFoundException::class, $job->failedWith);
        $this->assertFalse($job->isDeleted());
    }

    public function testJobIsDeletedIfHasDeleteProperty(): void
    {
        Event::fake();

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = Double::for(Job::class)->strict();
        $job->expects('payload')->returns(['deleteWhenMissingModels' => true]);
        $job->expects('resolveQueuedJobClass')->returns(CallQueuedHandlerExceptionThrower::class);
        $job->expects('markAsFailed')->never();
        $job->expects('delete');
        $job->expects('fail')->never();

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerExceptionThrower),
        ]);

        Event::assertNotDispatched(JobFailed::class);
    }

    public function testJobIsDeletedIfHasDeleteAttribute(): void
    {
        Event::fake();

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = Double::for(Job::class)->strict();
        $job->expects('payload')->returns(['deleteWhenMissingModels' => true]);
        $job->expects('resolveQueuedJobClass')->returns(CallQueuedHandlerAttributeExceptionThrower::class);
        $job->expects('markAsFailed')->never();
        $job->expects('delete');
        $job->expects('fail')->never();

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerAttributeExceptionThrower),
        ]);

        Event::assertNotDispatched(JobFailed::class);
    }

    #[TestWith([null])]
    #[TestWith(['position'])]
    public function testBatchJobIsRecordedWhenDeletedDueToMissingModel(?string $position): void
    {
        Event::fake();

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $batch = Double::for(Batch::class)->strict();
        $batch->expects('recordSuccessfulJob')->with($position ?? 'job-uuid');

        $repository = Double::for(BatchRepository::class)->strict();
        $repository->expects('find')->with('test-batch-id')->returns($batch);
        $this->app->instance(BatchRepository::class, $repository);

        $serialized = serialize((new CallQueuedHandlerBatchableExceptionThrower)->withBatchId('test-batch-id'));

        $job = Double::for(Job::class)->strict();
        $job->expects('resolveQueuedJobClass')->returns(CallQueuedHandlerBatchableExceptionThrower::class);
        $job->expects('markAsFailed')->never();
        $job->expects('delete');
        $job->expects('fail')->never();
        $job->expects('uuid')->times($position === null ? 1 : 0)->returns('job-uuid');
        $job->expects('payload')->times($position === null ? 2 : 1)->returns([
            'deleteWhenMissingModels' => true,
            'data' => [
                'batchId' => 'test-batch-id',
                'batchPositionId' => $position,
                'command' => $serialized,
            ],
        ]);

        $instance->call($job, [
            'command' => $serialized,
        ]);

        Event::assertNotDispatched(JobFailed::class);
    }

    #[TestWith([null, null])]
    #[TestWith(['position', null])]
    #[TestWith([null, 'original-id'])]
    #[TestWith(['position', 'original-id'])]
    public function testBatchJobIsRecordedAsFailedWhenModelIsMissing(?string $position, ?string $originalId): void
    {
        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $exception = new ModelNotFoundException('Foo');

        $batch = Double::for(Batch::class)->strict();
        $jobId = $position ?? $originalId ?? 'job-uuid';
        $batch->expects('recordFailedJob')->with($jobId, Argument::same($exception), $jobId === 'job-uuid' ? null : 'job-uuid');

        $repository = Double::for(BatchRepository::class)->strict();
        $repository->expects('find')->with('test-batch-id')->returns($batch);
        $this->app->instance(BatchRepository::class, $repository);

        $this->expectException(ModelNotFoundException::class);

        $instance->failed([
            'batchId' => 'test-batch-id',
            'batchPositionId' => $position,
            'command' => serialize((new CallQueuedHandlerBatchableExceptionThrower)->withBatchId('test-batch-id')),
        ], $exception, 'job-uuid', $originalId === null ? null : new FakeJob(['batchJobId' => $originalId]));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testListenerDeletionCompletesFromMetadataWhenRestorationIsImpossible(bool $missingClass): void
    {
        $cache = $this->app->make(CacheManager::class)->store('worker-array');
        $lock = $cache->lock('hypervel:queue:unique:TestJob:42', 60);
        $this->assertTrue($lock->get());
        $batch = Double::for(Batch::class)->strict();
        $batch->expects('recordSuccessfulJob')->with('position');
        $repository = Double::for(BatchRepository::class)->strict();
        $repository->expects('find')->with('batch')->returns($batch);
        $this->app->instance(BatchRepository::class, $repository);

        $payload = $this->missingModelPayload(CallQueuedHandlerBatchableExceptionThrower::class, $this->uniqueLockMetadata($lock->owner(), 'worker-array'));
        $payload['data']['batchId'] = 'batch';
        $payload['data']['batchPositionId'] = 'position';
        $payload['data']['command'] = serialize(new CallQueuedHandlerBatchableExceptionThrower);
        if ($missingClass) {
            $payload['data']['commandName'] = 'App\MissingJob';
            $payload['data']['command'] = 'O:14:"App\MissingJob":0:{}';
        }

        Event::listen(JobProcessing::class, static fn (JobProcessing $event) => $event->job->delete());
        $successful = null;
        Event::listen(JobAttempted::class, static function (JobAttempted $event) use (&$successful): void {
            $successful = $event->successful();
        });
        $this->app->make('queue')->connection('sync')->pushRaw(json_encode($payload, JSON_THROW_ON_ERROR));

        $this->assertTrue($successful);
        $this->assertFalse($lock->isOwnedByCurrentProcess());
    }

    public function testUniqueJobLockIsReleasedFromPayloadWhenDeletedForMissingModel(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('forceRelease');

        $cache = Double::for(Cache::class)->strict();
        $cache->allows('lock')->with('hypervel:queue:unique:TestJob:42')->returns($lock);

        $manager = Double::for(CacheManager::class)->strict();
        $manager->allows('store')->with('array')->returns($cache);
        $this->app->instance(CacheManager::class, $manager);

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = Double::for(Job::class)->strict();
        $job->allows('payload')->returns([
            'deleteWhenMissingModels' => true,
            'hypervel:log:context' => ['hidden' => $this->uniqueLockMetadata()],
        ]);
        $job->allows('attempts')->returns(1);
        $job->expects('resolveQueuedJobClass')->returns(CallQueuedHandlerExceptionThrower::class);
        $job->expects('delete');

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerExceptionThrower),
        ]);
    }

    public function testUniqueJobLockOwnerIsRestoredFromPayloadWhenDeletedForMissingModel(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('release');

        $cache = Double::for(Cache::class)->strict();
        $cache->allows('supportsLocks')->returns(true);
        $cache->expects('restoreLock')
            ->with('hypervel:queue:unique:TestJob:42', 'owner-token')
            ->returns($lock);
        $cache->expects('lock')->never();

        $manager = Double::for(CacheManager::class)->strict();
        $manager->allows('store')->with('array')->returns($cache);
        $this->app->instance(CacheManager::class, $manager);

        $instance = new CallQueuedHandler(new Dispatcher($this->app), $this->app);

        $job = Double::for(Job::class)->strict();
        $job->allows('payload')->returns([
            'deleteWhenMissingModels' => true,
            'hypervel:log:context' => ['hidden' => $this->uniqueLockMetadata('owner-token')],
        ]);
        $job->expects('resolveQueuedJobClass')->returns(CallQueuedHandlerExceptionThrower::class);
        $job->expects('delete');

        $instance->call($job, [
            'command' => serialize(new CallQueuedHandlerExceptionThrower),
        ]);
    }

    #[TestWith([true], 'payload metadata')]
    #[TestWith([false], 'no payload metadata')]
    public function testUniqueJobLockIsReleasedOnlyFromThePayloadWhenFailingWithMissingModel(bool $payloadHasLockMetadata): void
    {
        $cache = $this->app->make(CacheManager::class)->store('worker-array');
        $this->assertTrue($cache->lock('hypervel:queue:unique:TestJob:42')->acquire());
        $this->assertTrue($cache->lock('hypervel:queue:unique:Other:1')->acquire());

        // Another job's metadata in the ambient context, as in the worker's timeout monitor.
        ContextRepository::getInstance()->addHidden([
            'hypervel:queue:unique:cache-store' => 'worker-array',
            'hypervel:queue:unique:key' => 'hypervel:queue:unique:Other:1',
        ]);

        $job = new CallQueuedHandlerMissingModelQueueJob($this->app, $this->missingModelPayload(
            CallQueuedHandlerMissingModelUniqueJob::class,
            $payloadHasLockMetadata ? $this->uniqueLockMetadata(store: 'worker-array') : [],
        ));

        try {
            $this->app->make(CallQueuedHandler::class)->failed($job->payload()['data'], new RuntimeException, 'job-uuid', $job);
            $this->fail('The missing model was not reported.');
        } catch (ModelNotFoundException) {
        }

        $this->assertSame($payloadHasLockMetadata, $cache->lock('hypervel:queue:unique:TestJob:42')->acquire());
        $this->assertFalse($cache->lock('hypervel:queue:unique:Other:1')->acquire());
    }

    public function testOwnerlessUniqueUntilProcessingLockIsKeptWhenFailingWithMissingModelAfterProcessingMayHaveStarted(): void
    {
        $cache = $this->app->make(CacheManager::class)->store('worker-array');

        // A replacement dispatch holds the lock the failed job released when its attempt began processing.
        $this->assertTrue($cache->lock('hypervel:queue:unique:TestJob:42')->acquire());

        $job = new CallQueuedHandlerMissingModelQueueJob($this->app, $this->missingModelPayload(
            CallQueuedHandlerMissingModelUniqueUntilProcessingJob::class,
            $this->uniqueLockMetadata(store: 'worker-array'),
        ));

        try {
            $this->app->make(CallQueuedHandler::class)->failed($job->payload()['data'], new RuntimeException, 'job-uuid', $job);
            $this->fail('The missing model was not reported.');
        } catch (ModelNotFoundException) {
        }

        $this->assertFalse($cache->lock('hypervel:queue:unique:TestJob:42')->acquire());
    }

    public function testOwnerlessRegularUniqueListenerLockIsReleasedWhenFailingWithMissingModel(): void
    {
        $cache = $this->app->make(CacheManager::class)->store('worker-array');
        $this->assertTrue($cache->lock('hypervel:queue:unique:TestJob:42')->acquire());

        $payload = $this->missingModelPayload(CallQueuedListener::class, $this->uniqueLockMetadata(store: 'worker-array'));
        $payload['displayName'] = CallQueuedHandlerUniqueListener::class;

        $job = new CallQueuedHandlerMissingModelQueueJob($this->app, $payload);

        try {
            $this->app->make(CallQueuedHandler::class)->failed($payload['data'], new RuntimeException, 'job-uuid', $job);
            $this->fail('The missing model was not reported.');
        } catch (ModelNotFoundException) {
        }

        $this->assertTrue($cache->lock('hypervel:queue:unique:TestJob:42')->acquire());
    }

    #[TestWith([1, 1])]
    #[TestWith([2, 0])]
    public function testMissingModelFailureReleasesAnOwnerlessUniqueUntilProcessingLockOnceBeforeProcessing(int $attempts, int $releases): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('forceRelease')->times($releases);

        $cache = Double::for(Cache::class)->strict();
        $cache->allows('lock')->with('hypervel:queue:unique:TestJob:42')->returns($lock);

        $manager = Double::for(CacheManager::class)->strict();
        $manager->allows('store')->with('array')->returns($cache);
        $this->app->instance(CacheManager::class, $manager);

        $job = new CallQueuedHandlerMissingModelQueueJob($this->app, $this->missingModelPayload(
            CallQueuedHandlerMissingModelUniqueUntilProcessingJob::class,
            $this->uniqueLockMetadata(),
        ), $attempts);

        try {
            $this->app->make(CallQueuedHandler::class)->call($job, $job->payload()['data']);
            $this->fail('The missing model was not reported.');
        } catch (ModelNotFoundException) {
        }

        $this->assertTrue($job->hasFailed());
    }

    #[TestWith([CallQueuedHandlerMissingModelUniqueJob::class, '', true], 'ownerless unique job')]
    #[TestWith([CallQueuedHandlerMissingModelUniqueUntilProcessingJob::class, 'owner-token', true], 'owned unique until processing job')]
    #[TestWith([CallQueuedHandlerMissingModelUniqueUntilProcessingJob::class, '', false], 'ownerless unique until processing job')]
    public function testUniqueJobLockIsReleasedFromContextWhenFailingWithMissingModelWithoutAJob(string $commandName, string $owner, bool $released): void
    {
        config(['cache.stores.0' => ['driver' => 'worker-array']]);
        $cache = $this->app->make(CacheManager::class)->store('0');
        $this->assertTrue($cache->lock('hypervel:queue:unique:TestJob:42', 0, 'owner-token')->acquire());

        ContextRepository::getInstance()->addHidden([
            'hypervel:queue:unique:cache-store' => '0',
            'hypervel:queue:unique:key' => 'hypervel:queue:unique:TestJob:42',
            'hypervel:queue:unique:owner' => $owner,
        ]);

        try {
            $this->app->make(CallQueuedHandler::class)->failed([
                'commandName' => $commandName,
                'command' => serialize(new CallQueuedHandlerExceptionThrowerWithoutDelete),
            ], new RuntimeException, 'job-uuid');
            $this->fail('The missing model was not reported.');
        } catch (ModelNotFoundException) {
        }

        $this->assertSame($released, $cache->lock('hypervel:queue:unique:TestJob:42')->acquire());
    }

    public function testDebouncedJobEventIsSkippedWithoutListeners(): void
    {
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('hasListeners')->with(JobDebounced::class)->returns(false);
        $events->expects('dispatch')->never();
        $this->app->instance('events', $events);

        $job = Double::for(Job::class)->strict();
        $job->expects('getConnectionName')->never();
        $job->allows('hasLostReservation')->returns(false);
        $job->expects('delete');

        $handler = new TestableCallQueuedHandler(new Dispatcher($this->app), $this->app);
        $handler->deleteDebounced($job, new stdClass);
    }

    public function testDebouncedJobOwnerIsCheckedWithOneCacheRead(): void
    {
        $command = new class {
            public string $debounceOwner = 'old-owner';

            /**
             * Get the debounce identifier.
             */
            public function debounceId(): string
            {
                return 'entity-1';
            }
        };

        $cache = Double::for(Cache::class)->strict();
        $cache->expects('get')->with(DebounceLock::getKey($command))->returns('new-owner');
        $this->app->instance(CacheManager::class, CoordinationCache::using($cache));

        $handler = new TestableCallQueuedHandler(new Dispatcher($this->app), $this->app);

        $this->assertTrue($handler->shouldDebounce($command));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDebouncedJobEventRequiresConfirmedDeletion(bool $lostReservation): void
    {
        Event::fake([JobDebounced::class]);

        $job = Double::for(Job::class)->strict();
        $job->allows('hasLostReservation')->returns($lostReservation);
        $job->expects('getConnectionName')->times($lostReservation ? 0 : 1)->returns('database');
        $job->expects('delete');

        $command = new stdClass;
        $handler = new TestableCallQueuedHandler(new Dispatcher($this->app), $this->app);
        $handler->deleteDebounced($job, $command);

        if ($lostReservation) {
            Event::assertNotDispatched(JobDebounced::class);
            return;
        }

        Event::assertDispatched(JobDebounced::class, function (JobDebounced $event) use ($job, $command): bool {
            return $event->connectionName === 'database'
                && $event->job === $job
                && $event->command === $command;
        });
    }

    /**
     * Get the payload metadata of a unique job lock.
     *
     * @return array<string, string>
     */
    protected function uniqueLockMetadata(string $owner = '', string $store = 'array'): array
    {
        return [
            'hypervel:queue:unique:cache-store' => serialize($store),
            'hypervel:queue:unique:key' => serialize('hypervel:queue:unique:TestJob:42'),
            'hypervel:queue:unique:owner' => serialize($owner),
        ];
    }

    /**
     * Get the payload of a queued command whose model is missing.
     *
     * @param class-string $commandName
     * @param array<string, string> $hidden
     */
    protected function missingModelPayload(string $commandName, array $hidden): array
    {
        return [
            'job' => 'Hypervel\Queue\CallQueuedHandler@call',
            'uuid' => 'job-uuid',
            'displayName' => $commandName,
            'deleteWhenMissingModels' => false,
            'data' => [
                'commandName' => $commandName,
                'command' => serialize(new CallQueuedHandlerExceptionThrowerWithoutDelete),
            ],
            'hypervel:log:context' => ['hidden' => $hidden],
        ];
    }
}

class CallQueuedHandlerMissingModelQueueJob extends BaseJob
{
    /**
     * Create a new job instance.
     */
    public function __construct(ContainerContract $container, protected array $rawPayload, protected int $attemptCount = 1)
    {
        $this->container = $container;
        $this->connectionName = 'sync';
        $this->queue = 'default';
    }

    /**
     * Get the job identifier.
     */
    public function getJobId(): string
    {
        return 'job-id';
    }

    /**
     * Get the raw body of the job.
     */
    public function getRawBody(): string
    {
        return json_encode($this->rawPayload, JSON_THROW_ON_ERROR);
    }

    /**
     * Get the number of times the job has been attempted.
     */
    public function attempts(): int
    {
        return $this->attemptCount;
    }
}

class CallQueuedHandlerMissingModelUniqueJob implements ShouldBeUnique
{
}

class CallQueuedHandlerMissingModelUniqueUntilProcessingJob implements ShouldBeUniqueUntilProcessing
{
}

class CallQueuedHandlerUniqueListener implements ShouldBeUnique, ShouldQueue
{
    /**
     * Handle the event.
     */
    public function handle(): void
    {
    }
}

class TestableCallQueuedHandler extends CallQueuedHandler
{
    /**
     * Determine whether the command was superseded.
     */
    public function shouldDebounce(mixed $command): bool
    {
        return $this->commandShouldBeDebounced($command);
    }

    /**
     * Delete a superseded job.
     */
    public function deleteDebounced(Job $job, mixed $command): void
    {
        $this->deleteDebouncedJob($job, $command);
    }
}

class CallQueuedHandlerTestJob
{
    use InteractsWithQueue;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }
}

/** This exists to test that middleware can also be defined in base classes */
abstract class AbstractCallQueuedHandlerTestJobWithMiddleware
{
    public static mixed $middlewareCommand = null;

    /**
     * Get the job middleware.
     */
    public function middleware(): array
    {
        return [
            new class {
                /**
                 * Record and pass the command to the next middleware.
                 */
                public function handle(object $command, callable $next): mixed
                {
                    AbstractCallQueuedHandlerTestJobWithMiddleware::$middlewareCommand = $command;

                    return $next($command);
                }
            },
        ];
    }
}

class CallQueuedHandlerTestJobWithMiddleware extends AbstractCallQueuedHandlerTestJobWithMiddleware
{
    use InteractsWithQueue;
    use Queueable;

    public static bool $handled = false;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
        static::$handled = true;
    }
}

class CallQueuedHandlerExceptionThrower
{
    public bool $deleteWhenMissingModels = true;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }

    /**
     * Fail to restore a missing model.
     */
    public function __wakeup(): void
    {
        throw new ModelNotFoundException('Foo');
    }
}

class CallQueuedHandlerExceptionThrowerWithoutDelete
{
    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }

    /**
     * Fail to restore a missing model.
     */
    public function __wakeup(): void
    {
        throw new ModelNotFoundException('Foo');
    }
}

#[DeleteWhenMissingModels]
class CallQueuedHandlerAttributeExceptionThrower
{
    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }

    /**
     * Fail to restore a missing model.
     */
    public function __wakeup(): void
    {
        throw new ModelNotFoundException('Foo');
    }
}

#[DeleteWhenMissingModels]
class CallQueuedHandlerBatchableExceptionThrower
{
    use Batchable;
    use InteractsWithQueue;

    /**
     * Handle the job.
     */
    public function handle(): void
    {
    }

    /**
     * Fail to restore a missing model.
     */
    public function __wakeup(): void
    {
        throw new ModelNotFoundException('Foo');
    }
}

class TestJobMiddleware
{
    /**
     * Record and pass the command to the next middleware.
     */
    public function handle(object $command, callable $next): mixed
    {
        $_SERVER['__test.dispatchMiddleware'] = true;

        return $next($command);
    }
}
