<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use ArrayObject;
use Closure;
use DateInterval;
use DateTimeInterface;
use ErrorException;
use Exception;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Repository as CacheContract;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Database\LostConnectionDetector;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\IndexAwareQueue;
use Hypervel\Contracts\Queue\Interruptible;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\JobLifecycleCallbacks;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\Timer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\WaitConcurrent;
use Hypervel\Coroutine\Waiter;
use Hypervel\Database\LostConnectionException;
use Hypervel\Database\QueryException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Http\Request;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobFailed;
use Hypervel\Queue\Events\JobInterrupted;
use Hypervel\Queue\Events\JobPopped;
use Hypervel\Queue\Events\JobPopping;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobReleased;
use Hypervel\Queue\Events\JobReleasedAfterException;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\Events\Looping;
use Hypervel\Queue\Events\WorkerIdle;
use Hypervel\Queue\Events\WorkerInterrupted;
use Hypervel\Queue\Events\WorkerPausing;
use Hypervel\Queue\Events\WorkerQueuePaused;
use Hypervel\Queue\Events\WorkerQueueResumed;
use Hypervel\Queue\Events\WorkerResuming;
use Hypervel\Queue\Events\WorkerStarting;
use Hypervel\Queue\Events\WorkerStopping;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Queue\Jobs\Job as BaseJob;
use Hypervel\Queue\MaxAttemptsExceededException;
use Hypervel\Queue\Middleware\ThrottlesExceptions;
use Hypervel\Queue\Queue as BaseQueue;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\TimeoutExceededException;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Queue\WorkerStopReason;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\LimitResult;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Event;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnitEnum;
use WeakReference;

use function array_intersect;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function Hypervel\Support\enum_value;
use function in_array;
use function ini_set;
use function is_float;
use function is_numeric;
use function json_encode;
use function substr_count;
use function time;

class QueueWorkerTest extends TestCase
{
    use VerifiesDoubles;

    protected EventDispatcher $events;

    protected ExceptionHandlerContract $exceptionHandler;

    protected ContainerContract $container;

    private CacheManager $cache;

    /** @var list<array{Channel, int}> */
    protected array $registeredJobs = [];

    private ?string $errorLogDirectory = null;

    private string|false $previousErrorLog = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = CoordinationCache::make();
        $this->events = new EventFake(new EventsDispatcher);

        Container::setInstance($this->container = new Container);

        $this->exceptionHandler = new ExceptionHandlerFake(new Handler($this->container));

        $this->container->instance(EventDispatcher::class, $this->events);
        $this->container->instance(ExceptionHandlerContract::class, $this->exceptionHandler);
    }

    /**
     * End synthetic running-job coroutines even when an assertion fails.
     */
    protected function tearDownInCoroutine(): void
    {
        try {
            foreach ($this->registeredJobs as [$gate, $coroutineId]) {
                $gate->close();
                Coroutine::join([$coroutineId], 1);
            }
        } finally {
            if ($this->errorLogDirectory !== null) {
                if ($this->previousErrorLog !== false) {
                    ini_set('error_log', $this->previousErrorLog);
                }

                (new Filesystem)->deleteDirectory($this->errorLogDirectory);
            }
        }
    }

    public function testJobCanBeFired(): void
    {
        $worker = $this->getWorker('default', ['queue' => [$job = new WorkerFakeJob]]);
        $worker->runNextJob('default', 'queue', new WorkerOptions);
        $this->assertTrue($job->fired);
        $this->events->assertDispatchedOnce(JobPopping::class);
        $this->events->assertDispatchedOnce(JobPopped::class);
        $this->events->assertDispatchedOnce(JobProcessing::class);
        $this->events->assertDispatchedOnce(JobProcessed::class);
        $this->events->assertDispatched(fn (JobProcessed $event): bool => is_float($event->duration));
    }

    public function testJobLifecycleEventsAreNotDispatchedWithoutListeners(): void
    {
        $this->spyEvents();
        $this->events->allows('hasListeners')->returns(false);
        $job = new WorkerFakeJob(static function (WorkerFakeJob $job): void {
            $job->release(10);
        });

        $this->getWorker()->process('default', $job, new WorkerOptions);

        $this->assertTrue($job->fired);
        $this->events->received('hasListeners')->with(JobProcessing::class)->times(1);
        $this->events->received('hasListeners')->with(JobProcessed::class)->times(1);
        $this->events->received('hasListeners')->with(JobReleased::class)->times(1);
        $this->events->received('hasListeners')->with(JobAttempted::class)->times(1);
        $this->events->received('dispatch')->never();
    }

    public function testProcessingAndAttemptedEventsSurroundSuccessfulJobExecution(): void
    {
        $this->spyEvents();
        $order = [];
        $attemptedEvent = null;
        $this->events->expects('dispatch')->times(3)->resolves(
            function (object $event) use (&$order, &$attemptedEvent): void {
                if ($event instanceof JobProcessing) {
                    $order[] = 'processing';
                }

                if ($event instanceof JobAttempted) {
                    $order[] = 'attempted';
                    $attemptedEvent = $event;
                }
            }
        );

        $job = new WorkerFakeJob(function () use (&$order): void {
            $order[] = 'fire';
        });

        $this->getWorker()->process('default', $job, new WorkerOptions);

        $this->assertSame(['processing', 'fire', 'attempted'], $order);
        $this->assertSame($job, $attemptedEvent->job);
        $this->assertNull($attemptedEvent->exception);
        $this->assertTrue($attemptedEvent->successful());
    }

    public function testAttemptedEventRunsAfterThrownJobExecution(): void
    {
        $this->spyEvents();
        $order = [];
        $attemptedEvent = null;
        $exception = new RuntimeException('Job failed.');
        $this->events->expects('dispatch')->times(4)->resolves(
            function (object $event) use (&$order, &$attemptedEvent): void {
                if ($event instanceof JobProcessing) {
                    $order[] = 'processing';
                }

                if ($event instanceof JobAttempted) {
                    $order[] = 'attempted';
                    $attemptedEvent = $event;
                }
            }
        );

        $job = new WorkerFakeJob(function () use (&$order, $exception): never {
            $order[] = 'fire';

            throw $exception;
        });

        try {
            $this->getWorker()->process('default', $job, new WorkerOptions);
            $this->fail('Expected job exception was not thrown.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($exception, $thrown);
        }

        $this->assertSame(['processing', 'fire', 'attempted'], $order);
        $this->assertSame($job, $attemptedEvent->job);
        $this->assertSame($exception, $attemptedEvent->exception);
        $this->assertFalse($attemptedEvent->successful());
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function testCancellationDuringJobExecutionEscapesWithACanceledAttemptAndNoFailureOrCompletion(bool $killOnTimeout, bool $cleanupThrows): void
    {
        Worker::$killOnTimeout = $killOnTimeout;
        Worker::$pausable = false;
        $gate = $this->armCurrentCoroutineCancellation();
        $cleanupException = new RuntimeException('Job cleanup failed.');
        $job = new WorkerFakeJob(static function () use ($gate, $cleanupThrows, $cleanupException): never {
            try {
                $gate->push(true);

                throw new RuntimeException('Cancellation was not delivered.');
            } finally {
                if ($cleanupThrows) {
                    throw $cleanupException;
                }
            }
        });
        $job->payload = ['countCrashesAsExceptions' => true];
        $job->attempts = 1;
        $job->maxExceptions = 2;
        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $cache = $this->cache->coordinationStore();

        $caught = null;
        try {
            $worker->runNextJob('default', 'queue', new WorkerOptions);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        if ($cleanupThrows) {
            $this->assertSame($cleanupException, $caught);
            $this->assertInstanceOf(CanceledException::class, $caught->getPrevious());
        } else {
            $this->assertInstanceOf(CanceledException::class, $caught);
        }
        $this->assertTrue($job->fired);
        $this->assertFalse($job->isDeleted());
        $this->assertFalse($job->isReleased());
        $this->assertFalse($job->hasFailed());
        $this->assertSame([], $worker->runningJobsForTest());
        $this->exceptionHandler->assertNothingReported();
        $this->events->assertNotDispatched(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
        $this->events->assertDispatched(
            JobAttempted::class,
            static fn (JobAttempted $event): bool => $event->canceled && $event->exception === $caught && ! $event->successful() && $event->memoryUsage > 0,
        );
        $this->assertTrue($cache->get('job-processing:' . $job->uuid . '::1'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationDuringFailureObservationStopsReleaseAndPublishesACanceledAttempt(bool $cleanupThrows): void
    {
        $this->spyEvents();
        $this->events->allows('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => ! $event instanceof JobExceptionOccurred,
        ));
        $gate = $this->armCurrentCoroutineCancellation();
        $cleanupException = new RuntimeException('Observer cleanup failed.');
        $this->events->expects('dispatch')
            ->with(Argument::type(JobExceptionOccurred::class))
            ->times(1)
            ->resolves(static function () use ($gate, $cleanupThrows, $cleanupException): never {
                try {
                    $gate->push(true);

                    throw new RuntimeException('Cancellation was not delivered.');
                } finally {
                    if ($cleanupThrows) {
                        Coroutine::sleep(0.001);
                        throw $cleanupException;
                    }
                }
            });
        $jobFailure = new RuntimeException('Job failed.');
        $job = new WorkerFakeJob(static function () use ($jobFailure): never {
            throw $jobFailure;
        });
        $worker = $this->getWorker('default', ['queue' => [$job]]);

        $caught = null;
        try {
            $worker->runNextJob('default', 'queue', new WorkerOptions(maxTries: 0));
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertFalse($job->isDeleted());
        $this->assertFalse($job->isReleased());
        $this->assertFalse($job->hasFailed());
        $this->assertSame([], $worker->runningJobsForTest());
        if ($cleanupThrows) {
            $this->assertSame($cleanupException, $caught);
            $this->assertInstanceOf(CanceledException::class, $cleanupException->getPrevious());
        } else {
            $this->assertInstanceOf(CanceledException::class, $caught);
        }
        $this->exceptionHandler->assertReportedCount(1);
        $this->exceptionHandler->assertReported(static fn (RuntimeException $reported): bool => $reported === $jobFailure);
        $this->events->received('dispatch')->with(Argument::type(JobReleasedAfterException::class))->never();
        $this->events->received('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof JobAttempted && $event->canceled && $event->exception === $jobFailure,
        ))->times(1);
    }

    public function testInvalidPayloadTerminatesBeforeProcessingAndIsReportedOnce(): void
    {
        $this->spyEvents();
        $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
        $order = [];
        $attemptedEvent = null;
        $exception = new InvalidPayloadException('Invalid queue payload.', '{invalid');
        $this->events->expects('dispatch')->times(4)->resolves(
            function (object $event) use (&$order, &$attemptedEvent): void {
                if ($event instanceof JobExceptionOccurred) {
                    $order[] = 'exception';
                }

                if ($event instanceof JobAttempted) {
                    $order[] = 'attempted';
                    $attemptedEvent = $event;
                }
            }
        );
        $this->exceptionHandler->expects('report')
            ->times(1)
            ->with(Argument::same($exception))
            ->resolves(function () use (&$order): void {
                $order[] = 'reported';
            });

        $job = new WorkerInvalidPayloadJob($exception);
        $worker = $this->getWorker('default', ['queue' => [$job]]);

        $worker->runNextJob('default', 'queue', new WorkerOptions);

        $this->assertSame(['exception', 'attempted', 'reported'], $order);
        $this->assertTrue($job->hasFailed());
        $this->assertTrue($job->isDeleted());
        $this->assertFalse($job->fired);
        $this->assertFalse($job->isReleased());
        $this->assertSame($exception, $job->failedWith);
        $this->assertSame($exception, $attemptedEvent->exception);
        $this->events->received('dispatch')->with(Argument::type(JobProcessing::class))->never();
        $this->events->received('dispatch')->with(Argument::type(JobProcessed::class))->never();
    }

    public function testInvalidPayloadIsNotReportedWhenJobExceptionReportingIsDisabled(): void
    {
        $exception = new InvalidPayloadException('Invalid queue payload.', '{invalid');
        $job = new WorkerInvalidPayloadJob($exception);

        Worker::$reportJobExceptions = false;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', new WorkerOptions);

        $this->exceptionHandler->assertNothingReported();
        $this->assertTrue($job->hasFailed());
        $this->assertTrue($job->isDeleted());
    }

    public function testWorkerOptionsCoroutineContextIsScopedToJob(): void
    {
        $this->spyEvents();
        CoroutineContext::set('queue.worker.test.previous', 'previous');

        $seen = [];
        $options = new WorkerOptions;
        $options->coroutineContext = [
            'queue.worker.test.previous' => 'seeded',
            'queue.worker.test.new' => 'fresh',
        ];

        $seenDuringPop = [];
        $this->events->allows('dispatch')->resolves(function (object $event) use (&$seenDuringPop): void {
            if ($event instanceof JobPopping || $event instanceof JobPopped) {
                $seenDuringPop[$event::class] = [
                    CoroutineContext::get('queue.worker.test.previous'),
                    CoroutineContext::get('queue.worker.test.new'),
                ];
            }
        });

        $worker = $this->getWorker('default', ['queue' => [
            new WorkerFakeJob(function () use (&$seen) {
                $seen = [
                    CoroutineContext::get('queue.worker.test.previous'),
                    CoroutineContext::get('queue.worker.test.new'),
                ];
            }),
        ]]);

        $worker->runNextJob('default', 'queue', $options);

        $this->assertSame(['seeded', 'fresh'], $seen);
        $this->assertSame([
            JobPopping::class => ['seeded', 'fresh'],
            JobPopped::class => ['seeded', 'fresh'],
        ], $seenDuringPop);
        $this->assertSame('previous', CoroutineContext::get('queue.worker.test.previous'));
        $this->assertFalse(CoroutineContext::has('queue.worker.test.new'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testInvalidCoordinationPreventsTakingJobsEvenWithoutPolling(bool $once): void
    {
        Worker::$restartable = false;
        Worker::$pausable = false;
        $cache = Double::for(CacheManager::class)->strict();
        $failure = new RuntimeException('Invalid coordination store.');
        $cache->expects('coordinationStore')->throws($failure);
        $manager = Double::for(QueueManager::class)->strict();
        $manager->expects('connection')->never();
        $worker = new InsomniacWorker($manager, $this->events, $this->exceptionHandler, static fn (): bool => false, $cache);

        $this->expectExceptionObject($failure);
        if ($once) {
            $worker->runNextJob('default', 'queue', new WorkerOptions);
        } else {
            $worker->daemon('default', 'queue', new WorkerOptions);
        }
    }

    public function testDaemonLifecycleCallbacksRunInOwnedCoroutinesWithConfiguredContext(): void
    {
        $this->spyEvents();
        $ownerCoroutineId = EngineCoroutine::id();
        $seen = [];
        $options = new WorkerOptions(stopWhenEmpty: true, memory: 1024);
        $options->coroutineContext = ['queue.worker.test' => 'configured'];
        CoroutineContext::set('queue.worker.test', 'owner');

        $this->events->expects('until')
            ->times(1)
            ->with(Argument::type(Looping::class))
            ->resolves(function () use (&$seen): null {
                $seen[Looping::class] = [
                    EngineCoroutine::id(),
                    CoroutineContext::get('queue.worker.test'),
                ];

                return null;
            });
        $this->events->allows('dispatch')->resolves(
            function (object $event) use (&$seen): void {
                if (in_array($event::class, [
                    WorkerStarting::class,
                    JobPopping::class,
                    WorkerIdle::class,
                    WorkerStopping::class,
                ], true)) {
                    $seen[$event::class] = [
                        EngineCoroutine::id(),
                        CoroutineContext::get('queue.worker.test'),
                    ];
                }
            },
        );

        $worker = new LoopAwareWorker(...$this->workerDependencies('default', ['queue' => []]));

        $this->assertSame(Worker::EXIT_SUCCESS, $worker->daemon('default', 'queue', $options));

        foreach ([WorkerStarting::class, Looping::class, JobPopping::class, WorkerIdle::class] as $event) {
            $this->assertNotSame($ownerCoroutineId, $seen[$event][0]);
            $this->assertSame('configured', $seen[$event][1]);
        }

        $this->assertSame([$ownerCoroutineId, 'owner'], $seen[WorkerStopping::class]);
        $this->assertSame('owner', CoroutineContext::get('queue.worker.test'));
    }

    public function testPausedWorkerPreservesProtectedPauseDispatchInASeparateOwnedCoroutine(): void
    {
        $ownerCoroutineId = EngineCoroutine::id();
        $options = new WorkerOptions;
        $options->coroutineContext = ['queue.worker.test' => 'configured'];
        $worker = new PauseBoundaryWorker(...$this->workerDependencies());

        try {
            $worker->daemon('default', 'queue', $options);
            $this->fail('Expected the pause extension point to stop the test loop.');
        } catch (LoopBreakerException) {
            $this->assertNotSame($ownerCoroutineId, $worker->preflightCoroutineId);
            $this->assertNotSame($ownerCoroutineId, $worker->pauseCoroutineId);
            $this->assertNotSame($worker->preflightCoroutineId, $worker->pauseCoroutineId);
            $this->assertSame(['configured', 'configured'], $worker->contextValues);
        }
    }

    public function testPostPopStopCheckRunsInAnOwnedCoroutineWithWorkerContext(): void
    {
        $ownerCoroutineId = EngineCoroutine::id();
        $options = new WorkerOptions(maxJobs: 1);
        $options->coroutineContext = ['queue.worker.test' => 'configured'];
        $worker = new StopBoundaryWorker(
            ...$this->workerDependencies('default', ['queue' => [new WorkerFakeJob]]),
        );

        $this->assertSame(Worker::EXIT_SUCCESS, $worker->daemon('default', 'queue', $options));
        $this->assertNotSame($ownerCoroutineId, $worker->stopCheckCoroutineId);
        $this->assertSame('configured', $worker->stopCheckContextValue);
    }

    public function testJobPoppingEvent(): void
    {
        $worker = $this->getWorker('default', ['queue' => [$job = new WorkerFakeJob]]);
        $worker->runNextJob('default', 'queue', new WorkerOptions);
        $this->assertTrue($job->fired);

        $this->events->assertDispatchedOnce(JobPopping::class);
        $this->events->assertDispatched(JobPopping::class, function (JobPopping $event): bool {
            return $event->connectionName === 'default'
                && $event->queue === 'queue';
        });
    }

    public function testJobPopEventsAreSkippedWhenNoListenersAreRegistered(): void
    {
        $this->spyEvents();
        $this->events->allows('dispatch');
        $this->events->allows('hasListeners')->with(JobPopping::class)->returns(false);
        $this->events->allows('hasListeners')->with(JobPopped::class)->returns(false);

        $worker = $this->getWorker('default', ['queue' => [$job = new WorkerFakeJob]]);
        $worker->runNextJob('default', 'queue', new WorkerOptions);

        $this->assertTrue($job->fired);
        $this->events->received('dispatch')->with(Argument::type(JobPopping::class))->never();
        $this->events->received('dispatch')->with(Argument::type(JobPopped::class))->never();
        $this->events->received('dispatch')->with(Argument::type(JobProcessing::class))->times(1);
        $this->events->received('dispatch')->with(Argument::type(JobProcessed::class))->times(1);
    }

    public function testWorkerCanMonitorTimeoutJobs(): void
    {
        $workerOptions = new WorkerOptions;
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->monitorInterval = 5;

        $timer = new QueueWorkerTimer;
        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob,
        ]], timer: $timer);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame([1], $timer->registered);
        $this->assertSame([5.0], $timer->timeouts);
        $this->assertSame([1], $timer->cleared);

        $this->assertTrue($firstJob->fired);

        $this->assertSame(0, $status);

        $this->events->assertDispatchedOnce(JobProcessing::class);
    }

    public function testCompletedJobIsReleasedBeforeTheNextPollFinishes(): void
    {
        $this->events = new EventsDispatcher;
        $job = new WorkerFakeJob(static fn () => null);
        $reference = WeakReference::create($job);
        $worker = $this->getWorker('default', ['queue' => [$job]]);
        unset($job);

        $released = false;
        $this->events->listen(WorkerIdle::class, static function () use ($reference, &$released): void {
            $released = $reference->get() === null;
        });

        $worker->daemon('default', 'queue', new WorkerOptions(stopWhenEmpty: true));

        $this->assertTrue($released);
    }

    public function testDefaultPopWaiterIsUnbounded(): void
    {
        $waiter = $this->getWorker()->createPopWaiterForTest();
        $timeout = new ReflectionProperty(Waiter::class, 'timeout');

        $this->assertSame(-1.0, $timeout->getValue($waiter));
    }

    public function testTimeoutZeroDoesNotCreateADeadline(): void
    {
        $worker = $this->getWorker();
        $worker->currentTime = 100;

        $jobId = $worker->registerCoroutineJobForTest(
            new WorkerContractOnlyJob,
            new WorkerOptions(timeout: 0),
        );

        $this->assertNull($worker->runningJobExpiryForTest($jobId));
    }

    public function testOverlappingAttemptsStayDistinctWhenUuidsAreFrozen(): void
    {
        $worker = $this->getWorker();
        $options = new WorkerOptions;

        Str::freezeUuids(function () use ($worker, $options): void {
            $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);
            $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);

            $this->assertCount(2, $worker->runningJobsForTest());
        });
    }

    public function testTimeoutDeadlinesUseTheMonotonicWorkerClock(): void
    {
        $worker = $this->getWorker();
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 5);

        $jobId = $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);

        $this->assertSame(105.0, $worker->runningJobExpiryForTest($jobId));

        $worker->currentTime = 104;
        $worker->terminateTimeoutJobsForTest($options);
        $this->assertFalse($worker->hasTimeoutJobsForTest());

        $worker->currentTime = 105;
        $worker->terminateTimeoutJobsForTest($options);
        $this->assertTrue($worker->hasTimeoutJobsForTest());
    }

    #[TestWith([null, 5])]
    #[TestWith([3, 3])]
    public function testTimeoutMonitorUsesTheDefaultErrorExitAndTimedOutReason(?int $jobTimeout, int $expectedTimeout): void
    {
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 5);
        $job = Double::for(WorkerContractOnlyJob::class)->passthru(new WorkerContractOnlyJob);
        $job->allows('timeout')->returns($jobTimeout);
        $this->registerRunningJob($worker, $job, $options);
        $worker->startMonitorForTest($options);
        $worker->currentTime = 100 + $expectedTimeout;

        try {
            $timer->fire(1);
            $this->fail('Expected the timeout monitor to terminate the worker.');
        } catch (WorkerKilledException $exception) {
            $this->assertSame(Worker::EXIT_ERROR, $exception->status);
        }

        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(
            WorkerStopping::class,
            static fn (WorkerStopping $event): bool => $event->reason === WorkerStopReason::TimedOut
                && $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->terminatesImmediately
        );
        $this->events->assertDispatchedOnce(JobTimedOut::class);
        $this->events->assertDispatched(
            JobTimedOut::class,
            static fn (JobTimedOut $event): bool => $event->job === $job
                && $event->timeout === $expectedTimeout
        );
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testNonKillingTimeoutUnwindsAndRetriesOnlyTheExpiredJob(bool $listenerThrows, bool $catchCancellation): void
    {
        $this->spyEvents();
        $this->events->allows('dispatch');
        Worker::$killOnTimeout = false;
        Worker::$pausable = false;
        $timer = new QueueWorkerTimer;
        $expiredGate = new Channel(1);
        $otherGate = new Channel(1);
        $unwound = false;
        $cancellation = null;
        $expired = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($expiredGate, &$unwound, &$cancellation, $catchCancellation): void {
            try {
                $expiredGate->pop();
            } catch (CanceledException $exception) {
                $cancellation = $exception;

                if (! $catchCancellation) {
                    throw $exception;
                }
            } finally {
                $unwound = true;
            }
        }));
        $expired->allows('timeout')->returns(5);
        $expired->maxExceptions = 2;
        $expired->payload = ['countCrashesAsExceptions' => true];
        $expired->attempts = 1;
        $expired->maxTries = 2;
        $expired->backoff = 7;
        $other = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static fn (): mixed => $otherGate->pop()));
        $other->allows('timeout')->returns(0);
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$expired, $other]], timer: $timer));
        $cache = $this->cache->coordinationStore();
        $worker->currentTime = 100;
        $options = new WorkerOptions;
        $worker->startMonitorForTest($options);
        $listenerException = new RuntimeException('Timeout listener failed.');

        if ($listenerThrows) {
            $this->events->allows('dispatch')->with(Argument::type(JobTimedOut::class))->throws($listenerException);
        }

        $coroutines = [];

        try {
            $coroutines[] = Coroutine::create(static fn (): null => $worker->runNextJob('default', 'queue', $options));
            $coroutines[] = Coroutine::create(static fn (): null => $worker->runNextJob('default', 'queue', $options));
            $worker->currentTime = 105;
            $monitorException = null;

            try {
                $timer->fire(1);
            } catch (RuntimeException $exception) {
                $monitorException = $exception;
            }

            Coroutine::join([$coroutines[0]], 5);
            $this->assertNull($monitorException);
            $this->assertTrue($unwound);
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $reason = $cancellation->getReason();
            $this->assertInstanceOf(TimeoutExceededException::class, $reason);
            $this->assertSame($expired, $reason->job);
            $this->assertTrue($expired->released);
            $this->assertSame(7, $expired->releaseAfter);
            $this->assertFalse($expired->failed);
            $this->assertSame(1, $cache->get('job-exceptions:' . $expired->uuid));
            $this->assertNull($cache->get('job-processing:' . $expired->uuid . '::1'));
            $this->assertFalse($worker->shouldQuit);
            $this->assertFalse($worker->hasTimeoutJobsForTest());
            $this->assertCount(1, $worker->runningJobsForTest());
            $this->assertTrue(EngineCoroutine::exists($coroutines[1]));
            $otherGate->push(true);
            Coroutine::join($coroutines, 5);
            $this->assertSame([], $worker->runningJobsForTest());

            $this->events->received('dispatch')->with(Argument::satisfies(
                static fn (object $event): bool => $event instanceof JobAttempted
                    && $event->job === $expired && $event->exception instanceof TimeoutExceededException
            ))->times(1);
            $this->events->received('dispatch')->with(Argument::satisfies(
                static fn (object $event): bool => $event instanceof JobProcessed && $event->job === $other
            ))->times(1);
            $this->events->received('dispatch')->with(Argument::type(WorkerStopping::class))->never();
            $this->exceptionHandler->assertReportedCount($listenerThrows ? 2 : 1);
            $this->exceptionHandler->assertReported(TimeoutExceededException::class);
            if ($listenerThrows) {
                $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $listenerException);
            }
        } finally {
            $expiredGate->close();
            $otherGate->close();
            Coroutine::join($coroutines, 5);
        }
    }

    #[TestWith([true], 'body returned')]
    #[TestWith([false], 'cancellation unwinding')]
    public function testKilledAttemptListenerFailurePropagatesOnlyWhenNothingIsUnwinding(bool $bodyReturns): void
    {
        Worker::$killOnTimeout = true;
        Worker::$pausable = false;
        $this->spyEvents();
        $this->events->allows('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => ! $event instanceof JobAttempted,
        ));
        $listenerFailure = new RuntimeException('Attempt listener failed.');
        $this->events->expects('dispatch')
            ->with(Argument::satisfies(static fn (object $event): bool => $event instanceof JobAttempted
                && $event->canceled
                && $event->exception instanceof TimeoutExceededException))
            ->times(1)
            ->throws($listenerFailure);
        $timer = new QueueWorkerTimer;
        $gate = new Channel(1);
        $job = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($gate, $bodyReturns): void {
            try {
                $gate->pop(5);
            } catch (CanceledException $cancellation) {
                if (! $bodyReturns) {
                    throw $cancellation;
                }
            }
        }));
        $job->allows('timeout')->returns(5);
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$job]], timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions;
        $worker->startMonitorForTest($options);
        $caught = null;
        $coroutineId = Coroutine::create(static function () use ($worker, $job, $options, &$caught): void {
            try {
                $worker->process('default', $job, $options);
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });

        try {
            $worker->currentTime = 105;

            try {
                $timer->fire(1);
                $this->fail('Expected the timed-out worker to be killed.');
            } catch (WorkerKilledException) {
            }

            Coroutine::join([$coroutineId], 5);

            if ($bodyReturns) {
                $this->assertSame($listenerFailure, $caught);
                $this->exceptionHandler->assertNotReported(static fn (RuntimeException $exception): bool => $exception === $listenerFailure);
            } else {
                $this->assertInstanceOf(CanceledException::class, $caught);
                $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $listenerFailure);
            }
        } finally {
            $gate->close();
            Coroutine::join([$coroutineId], 5);
        }
    }

    #[TestWith([false, 'normal'])]
    #[TestWith([true, 'normal'])]
    #[TestWith([true, 'original'])]
    #[TestWith([true, 'ordinary'])]
    #[TestWith([true, 'cancellation'])]
    public function testNonKillingTimeoutHandlesCleanupAndReportingFailures(bool $reportExceptions, string $reportingMode): void
    {
        Worker::$killOnTimeout = false;
        Worker::$reportJobExceptions = $reportExceptions;
        Worker::$pausable = false;
        $timer = new QueueWorkerTimer;
        $gate = new Channel(1);
        $cleanupException = new RuntimeException('Job cleanup failed.');
        $reportingFailure = new RuntimeException('Reporting failed.');
        $caught = null;
        $errorLog = null;
        if ($reportingMode !== 'normal') {
            $errorLog = $this->captureErrorLog();
            $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
            $this->exceptionHandler->allows('shouldStopRetries')->returns(false);
            $report = $this->exceptionHandler->expects('report')->with(Argument::same($cleanupException));
            if ($reportingMode === 'cancellation') {
                $report->resolves(function () use ($reportingFailure): never {
                    try {
                        $this->armCurrentCoroutineCancellation()->push(true);

                        throw new RuntimeException('Cancellation was not delivered.');
                    } finally {
                        throw $reportingFailure;
                    }
                });
            } else {
                $report->throws($reportingMode === 'original' ? $cleanupException : $reportingFailure);
                $this->exceptionHandler->expects('report')->with(Argument::type(TimeoutExceededException::class));
            }
        }
        $command = new class {
            use InteractsWithQueue;
        };
        $limiter = Double::for(Limiter::class)->strict();
        $limiter->expects('inspect')->with(Argument::type(Limit::class))->returns(new LimitResult(true, 10, 10, 0, 0));
        $limiter->expects('consume')->never();
        $limiter->expects('clear')->never();
        $rateLimiter = Double::for(RateLimiter::class, override: true)->strict();
        $rateLimiter->expects('store')->with(null)->returns($limiter);
        $this->container->instance(RateLimiter::class, $rateLimiter->instance());
        $job = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($command, $gate, $cleanupException): void {
            (new ThrottlesExceptions)->handle($command, static function () use ($gate, $cleanupException): void {
                try {
                    $gate->pop(5);
                } finally {
                    Coroutine::sleep(0.001);
                    throw $cleanupException;
                }
            });
        }));
        $command->setJob($job);
        $job->allows('timeout')->returns(5);
        $job->shouldFailOnTimeout = true;
        $job->maxExceptions = 3;
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$job]], timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions;
        $worker->startMonitorForTest($options);
        $coroutineId = Coroutine::create(static function () use ($worker, $options, &$caught): void {
            try {
                $worker->runNextJob('default', 'queue', $options);
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });

        try {
            $worker->currentTime = 105;
            $timer->fire(1);
            Coroutine::join([$coroutineId], 5);

            $this->assertFalse(Coroutine::exists($coroutineId));
            if ($reportingMode === 'cancellation') {
                $this->assertSame($reportingFailure, $caught);
                $this->assertInstanceOf(CanceledException::class, $caught->getPrevious());
                $this->assertFalse($job->failed);
                $this->assertFalse($job->released);
                $this->events->assertDispatched(
                    JobAttempted::class,
                    static fn (JobAttempted $event): bool => $event->canceled && $event->exception instanceof TimeoutExceededException,
                );
                $this->assertStringContainsString('Job cleanup failed.', file_get_contents($errorLog));

                return;
            }

            $this->assertNull($caught);
            $this->assertTrue($job->failed);
            $this->assertFalse($job->released);
            $this->assertInstanceOf(TimeoutExceededException::class, $job->failedWith);
            $this->assertInstanceOf(CanceledException::class, $cleanupException->getPrevious());
            $this->events->assertDispatchedOnce(JobTimedOut::class);
            $this->events->assertDispatchedOnce(JobAttempted::class);
            $this->events->assertDispatched(JobAttempted::class, static fn (JobAttempted $event): bool => ! $event->successful());
            $this->events->assertNotDispatched(JobProcessed::class);
            $this->assertFalse($worker->hasTimeoutJobsForTest());
            $this->assertSame([], $worker->runningJobsForTest());
            if ($reportingMode === 'normal') {
                $this->exceptionHandler->assertReportedCount($reportExceptions ? 2 : 0);
                if ($reportExceptions) {
                    $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $cleanupException);
                    $this->exceptionHandler->assertReported(TimeoutExceededException::class);
                }
            } else {
                $contents = file_get_contents($errorLog);
                $this->assertSame(1, substr_count($contents, 'Job cleanup failed.'));
                if ($reportingMode === 'ordinary') {
                    $this->assertStringContainsString('Reporting failed.', $contents);
                }
            }
        } finally {
            $gate->close();
            Coroutine::join([$coroutineId], 5);
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testNonKillingTimeoutDoesNotInterruptPostExecutionListeners(bool $throws, bool $failOnTimeout): void
    {
        Worker::$killOnTimeout = false;
        Worker::$pausable = false;
        $events = new EventsDispatcher($this->container);
        $this->events = $events;
        $this->container->instance(EventDispatcher::class, $events);
        $listenerStarted = new Channel(1);
        $listenerGate = new Channel(1);
        $listenerFinished = false;
        $attempted = [];
        $timedOut = [];
        $failure = new RuntimeException('The job failed before its deadline.');
        $events->listen($throws ? JobExceptionOccurred::class : JobProcessed::class, static function () use ($listenerStarted, $listenerGate, &$listenerFinished): void {
            $listenerStarted->push(true);
            $listenerGate->pop(5);
            $listenerFinished = true;
        });
        $events->listen(JobAttempted::class, static function (JobAttempted $event) use (&$attempted): void {
            $attempted[] = $event;
        });
        $events->listen(JobTimedOut::class, static function (JobTimedOut $event) use (&$timedOut): void {
            $timedOut[] = $event;
        });
        $job = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($throws, $failure): void {
            if ($throws) {
                throw $failure;
            }
        }));
        $job->allows('timeout')->returns(5);
        $job->shouldFailOnTimeout = $failOnTimeout;
        $job->attempts = 1;
        $job->maxExceptions = 3;
        $job->payload = ['countCrashesAsExceptions' => true];
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$job]], timer: $timer));
        $cache = $this->cache->coordinationStore();
        $worker->currentTime = 100;
        $options = new WorkerOptions(maxTries: 3, backoff: 7);
        $worker->startMonitorForTest($options);
        $coroutineId = Coroutine::create(static fn () => $worker->runNextJob('default', 'queue', $options));

        try {
            $this->assertTrue($listenerStarted->pop(1));
            $worker->currentTime = 106;
            $timer->fire(1);
            $this->assertTrue(Coroutine::exists($coroutineId));
            $this->assertFalse($listenerFinished);
            $this->assertSame([], $timedOut);
            $listenerGate->push(true);
            Coroutine::join([$coroutineId], 5);

            $this->assertTrue($listenerFinished);
            $this->assertFalse($job->failed);
            $this->assertSame($throws, $job->released);
            $this->assertSame($throws ? 7 : null, $job->releaseAfter);
            $this->assertSame($throws ? 1 : null, $cache->get('job-exceptions:' . $job->uuid));
            $this->assertNull($cache->get('job-processing:' . $job->uuid . '::1'));
            $this->assertCount(1, $attempted);
            $this->assertSame($throws ? $failure : null, $attempted[0]->exception);
            $this->assertSame(! $throws, $attempted[0]->successful());
            $this->assertSame([], $timedOut);
            $this->exceptionHandler->assertReportedCount($throws ? 1 : 0);
            if ($throws) {
                $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $failure);
            }
        } finally {
            $listenerGate->close();
            Coroutine::join([$coroutineId], 5);
        }
    }

    public function testTimeoutScanDoesNotCancelCompletedCleanupOrTimeoutAnotherFinishedJob(): void
    {
        $this->spyEvents();
        $this->events->allows('dispatch');
        Worker::$killOnTimeout = false;
        $timer = new QueueWorkerTimer;
        $firstGate = new Channel(1);
        $secondGate = new Channel(1);
        $cleanupGate = new Channel(1);
        $cleanupStarted = false;
        $cleanupFinished = false;
        $first = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function (WorkerFakeJob $job) use ($firstGate, $cleanupGate, &$cleanupStarted, &$cleanupFinished): void {
            Coroutine::defer(static function () use ($cleanupGate, &$cleanupStarted, &$cleanupFinished): void {
                $cleanupStarted = true;
                $cleanupGate->pop();
                $cleanupFinished = true;
            });
            $firstGate->pop();
            $job->delete();
        }));
        $first->allows('timeout')->returns(5);
        $second = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static fn (): mixed => $secondGate->pop()));
        $second->allows('timeout')->returns(5);
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$first, $second]], timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions;
        $worker->startMonitorForTest($options);
        $interruptible = Double::for(Interruptible::class)->strict();
        $interruptible->expects('interrupted')->with(SIGALRM)->resolves(
            static function () use ($firstGate, $secondGate): void {
                $firstGate->push(true);
                $secondGate->push(true);
            }
        );
        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($interruptible);
        $first->resolvedJob = $handler;
        $coroutines = [];

        try {
            $coroutines[] = Coroutine::create(static fn (): null => $worker->runNextJob('default', 'queue', $options));
            $coroutines[] = Coroutine::create(static fn (): null => $worker->runNextJob('default', 'queue', $options));
            $worker->currentTime = 105;
            $timer->fire(1);

            $this->assertTrue($cleanupStarted);
            $this->assertFalse($cleanupFinished);
            $this->assertTrue(EngineCoroutine::exists($coroutines[0]));
            $this->assertSame([], $worker->runningJobsForTest());
            $this->assertFalse($worker->hasTimeoutJobsForTest());
            $this->assertFalse($first->released);
            $this->assertFalse($second->failed);
            $cleanupGate->push(true);
            Coroutine::join($coroutines, 5);
            $this->assertTrue($cleanupFinished);
            $this->events->received('dispatch')->with(Argument::satisfies(
                static fn (object $event): bool => $event instanceof JobProcessed && $event->job === $second
            ))->times(1);
            $this->events->received('dispatch')->with(Argument::satisfies(
                static fn (object $event): bool => $event instanceof JobAttempted && $event->job === $first
                    && $event->exception instanceof TimeoutExceededException && ! $event->successful()
            ))->times(1);
            $this->events->received('dispatch')->with(Argument::satisfies(
                static fn (object $event): bool => $event instanceof JobAttempted && $event->job === $second
                    && $event->successful()
            ))->times(1);
            $this->exceptionHandler->assertNothingReported();
        } finally {
            $firstGate->close();
            $secondGate->close();
            $cleanupGate->close();
            Coroutine::join($coroutines, 5);
        }
    }

    public function testTimeoutMonitorRunsInAnOwnedCoroutineWithWorkerContextAndStoppingDetails(): void
    {
        $this->spyEvents();
        $ownerCoroutineId = EngineCoroutine::id();
        $callbackCoroutineIds = [];
        $contextValues = [];
        $completed = new Channel(1);
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('error')->times(1)->resolves(
            static fn (string $message): bool => $completed->push($message),
        );
        $timer = new Timer($logger);
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 5, monitorInterval: 0);
        $options->coroutineContext = ['queue.worker.test' => 'configured'];
        $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);
        $worker->currentTime = 105;

        $this->events->allows('dispatch')->resolves(
            function (object $event) use (&$callbackCoroutineIds, &$contextValues): void {
                if ($event instanceof JobTimedOut || $event instanceof WorkerStopping) {
                    $callbackCoroutineIds[] = EngineCoroutine::id();
                    $contextValues[] = CoroutineContext::get('queue.worker.test');
                }
            },
        );

        try {
            $worker->startMonitorForTest($options, 'default', 'queue');
            $message = $completed->pop(1.0);
            $this->assertIsString($message);
            $this->assertStringContainsString(WorkerKilledException::class, $message);
        } finally {
            $timer->clearAll();
        }

        $this->assertCount(2, $callbackCoroutineIds);
        $this->assertSame($callbackCoroutineIds[0], $callbackCoroutineIds[1]);
        $this->assertNotSame($ownerCoroutineId, $callbackCoroutineIds[0]);
        $this->assertSame(['configured', 'configured'], $contextValues);
        $this->events->received('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof WorkerStopping
                && $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->status === Worker::EXIT_ERROR
                && $event->terminatesImmediately
        ))->times(1);
    }

    public function testTimeoutLifecycleEventsAreNotDispatchedWithoutListeners(): void
    {
        $this->spyEvents();
        $this->events->allows('hasListeners')->returns(false);
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 5);
        $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);
        $worker->startMonitorForTest($options);
        $worker->currentTime = 105;

        try {
            $timer->fire(1);
            $this->fail('Expected the timeout monitor to terminate the worker.');
        } catch (WorkerKilledException $exception) {
            $this->assertSame(Worker::EXIT_ERROR, $exception->status);
        }

        $this->events->received('hasListeners')->with(JobTimedOut::class)->times(1);
        $this->events->received('hasListeners')->with(WorkerStopping::class)->times(1);
        $this->events->received('dispatch')->never();
    }

    #[TestWith(['failed callback', false])]
    #[TestWith(['marker clear', false])]
    #[TestWith(['failed callback', true])]
    public function testTimeoutHandlingErrorsDoNotAbandonOtherAttempts(string $failurePhase, bool $reportingThrows): void
    {
        $this->container->instance('config', new ConfigRepository(['queue' => ['failed' => ['driver' => 'null']]]));
        $this->events = new EventsDispatcher($this->container);
        $this->container->instance(EventDispatcher::class, $this->events);
        $failedJobs = [];
        $timedOutJobs = [];
        $this->events->listen(JobFailed::class, static function (JobFailed $event) use (&$failedJobs): void {
            $failedJobs[] = $event->job;
        });
        $this->events->listen(JobTimedOut::class, static function (JobTimedOut $event) use (&$timedOutJobs): void {
            $timedOutJobs[] = $event->job;
        });
        $error = new RuntimeException('Timeout handling failed.');
        $errorLog = null;
        if ($reportingThrows) {
            $errorLog = $this->captureErrorLog();
            $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
            $this->exceptionHandler->expects('report')->with(Argument::same($error))->throws(new RuntimeException('Reporting failed.'));
        }
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $cache = $this->cache->coordinationStore();
        if ($failurePhase === 'marker clear') {
            $cache->setEventDispatcher($cacheEvents = new EventsDispatcher($this->container));
            $cacheEvents->listen(ForgettingKey::class, static function (ForgettingKey $event) use ($error): void {
                if ($event->key === 'job-processing:first::1') {
                    throw $error;
                }
            });
        }
        $options = new WorkerOptions(maxTries: 0);
        $jobs = [];
        $coroutines = [];
        $gates = [];
        $unexpected = [];

        try {
            foreach (['first', 'second'] as $name) {
                $gates[] = $gate = new Channel(1);
                $job = Double::for(WorkerLifecycleJob::class)->passthru(new WorkerLifecycleJob(
                    $this->container,
                    static fn (): mixed => $gate->pop(5),
                    5,
                ));
                $job->allows('uuid')->returns($name);
                $job->allows('getResolvedJob')->returns(null);
                $job->allows('shouldFailOnTimeout')->returns($name === 'second' || $failurePhase === 'failed callback');
                if ($name === 'first' && $failurePhase === 'failed callback') {
                    $job->expects('failed')->throws($error);
                }
                $jobs[] = $job;
                $coroutines[] = Coroutine::create(static function () use ($worker, $job, $options, &$unexpected): void {
                    try {
                        $worker->process('default', $job, $options);
                    } catch (CanceledException) {
                        // The monitor owns these attempts after their bodies finish.
                    } catch (Throwable $exception) {
                        $unexpected[] = $exception;
                    }
                });
            }
            $worker->startMonitorForTest($options);
            $worker->currentTime = 105;

            try {
                $timer->fire(1);
                $this->fail('Expected termination on this monitor tick.');
            } catch (WorkerKilledException $exception) {
                $this->assertSame(Worker::EXIT_ERROR, $exception->status);
            }

            $this->assertSame([], $unexpected);
            $this->assertSame($failurePhase === 'failed callback' ? $jobs : [$jobs[1]], $failedJobs);
            $this->assertSame($jobs, $timedOutJobs);
            $this->assertSame($failurePhase === 'marker clear', $cache->has('job-processing:first::1'));
            $this->assertFalse($cache->has('job-processing:second::1'));
            if ($reportingThrows) {
                $contents = file_get_contents($errorLog);
                $this->assertStringContainsString('Timeout handling failed.', $contents);
                $this->assertStringContainsString('Reporting failed.', $contents);
            } else {
                $this->exceptionHandler->assertReportedCount(1);
                $this->exceptionHandler->assertReported(static fn (RuntimeException $reported): bool => $reported === $error);
            }
        } finally {
            foreach ($gates as $gate) {
                $gate->close();
            }
            Coroutine::join($coroutines, 1);
        }
    }

    public function testTimeoutMonitorUsesTheConfiguredExitCode(): void
    {
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 5);
        $this->registerRunningJob($worker, new WorkerContractOnlyJob, $options);
        $worker->startMonitorForTest($options);
        $worker->currentTime = 105;

        Worker::$timedOutExitCode = 17;

        try {
            $timer->fire(1);
            $this->fail('Expected the timeout monitor to terminate the worker.');
        } catch (WorkerKilledException $exception) {
            $this->assertSame(17, $exception->status);
        }
    }

    public function testDaemonClearsItsMonitorWhenTheLoopThrows(): void
    {
        $timer = new QueueWorkerTimer;
        $failure = new LoopBreakerException;
        $worker = $this->getWorker(
            'default',
            ['queue' => []],
            static fn (): never => throw $failure,
            $timer,
        );

        try {
            $worker->daemon('default', 'queue', new WorkerOptions);
            $this->fail('Expected the daemon loop to fail.');
        } catch (LoopBreakerException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([1], $timer->registered);
        $this->assertSame([1], $timer->cleared);
    }

    public function testDaemonFinishesRunningJobsBeforePropagatingARestartReadFailure(): void
    {
        $timer = new QueueWorkerTimer;
        $gate = new Channel(1);
        $job = new WorkerFakeJob(static fn () => $gate->pop(1));
        $failure = new RuntimeException('Restart store unavailable');
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('get')->with('hypervel:queue:restart')->times(2)->resolves(static function () use ($job, $gate, $failure): null {
            if (! $job->fired) {
                return null;
            }

            // A direct push would finish the job before the restart read throws.
            Event::defer(static fn () => $gate->push(true));
            throw $failure;
        });
        $worker = $this->getWorker('default', ['queue' => [$job]], timer: $timer, cache: $cache);

        try {
            $worker->daemon('default', 'queue', new WorkerOptions(maxJobs: 1));
            $this->fail('Expected the restart read to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->events->assertDispatchedOnce(JobProcessed::class);
            $this->events->assertDispatched(JobAttempted::class, static fn (JobAttempted $event): bool => $event->successful());
        } finally {
            $gate->close();
        }

        $this->assertSame([], $worker->runningJobsForTest());
        $this->assertSame([1], $timer->cleared);
        $this->exceptionHandler->assertNothingReported();
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testCancellationDuringGracefulShutdownCancelsRunningJobs(bool $cleanupThrows, bool $reportExceptions): void
    {
        Worker::$reportJobExceptions = $reportExceptions;
        $cancelOwner = $this->armCurrentCoroutineCancellation();
        $blocker = new Channel(1);
        $jobUnwound = false;
        $cleanupException = new RuntimeException('Job cleanup failed.');
        $job = new WorkerFakeJob(static function () use ($blocker, &$jobUnwound, $cleanupThrows, $cleanupException): void {
            try {
                $blocker->pop();
            } finally {
                $jobUnwound = true;
                if ($cleanupThrows) {
                    throw $cleanupException;
                }
            }
        });
        $worker = new ShutdownCancellationWorker(
            ...$this->workerDependencies('default', ['queue' => [$job]]),
        );
        $worker->cancelOwnerBeforeShutdownWait = $cancelOwner;

        try {
            $worker->daemon('default', 'queue', new WorkerOptions(maxJobs: 1));
            $this->fail('Expected graceful shutdown cancellation to escape.');
        } catch (CanceledException) {
            $this->assertTrue($jobUnwound);
            $this->assertSame([], $worker->runningJobsForTest());
        } finally {
            $blocker->close();
        }

        $this->assertFalse($job->isDeleted());
        $this->assertFalse($job->isReleased());
        $this->assertFalse($job->hasFailed());
        $this->events->assertNotDispatched(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
        $this->events->assertDispatched(
            JobAttempted::class,
            static fn (JobAttempted $event): bool => $event->canceled
                && ($cleanupThrows ? $event->exception === $cleanupException : $event->exception instanceof CanceledException),
        );
        $this->exceptionHandler->assertReportedCount($cleanupThrows && $reportExceptions ? 1 : 0);
        if ($cleanupThrows && $reportExceptions) {
            $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $cleanupException);
        }
        $this->events->assertNotDispatched(WorkerStopping::class);
    }

    public function testTimeoutMonitorScansAgainAfterAnEarlierScanThrows(): void
    {
        $timer = new QueueWorkerTimer;
        $worker = new MonitorFailureWorker(
            ...$this->workerDependencies(timer: $timer),
        );
        $worker->startMonitorForTest(new WorkerOptions);

        try {
            $timer->fire(1);
            $this->fail('Expected timeout scanning to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('timeout scan failed', $exception->getMessage());
        }

        $timer->fire(1);
        $this->assertSame(2, $worker->scanCount);
    }

    public function testKillDoesNotWaitForUnrelatedActiveJobs(): void
    {
        $worker = new KillTestWorker(...$this->workerDependencies());
        $worker->registerCoroutineJobForTest(new WorkerFakeJob, new WorkerOptions);

        try {
            $worker->kill('default', 'queue', Worker::EXIT_SUCCESS, new WorkerOptions);
            $this->fail('Expected the process termination seam to throw.');
        } catch (WorkerKilledException $exception) {
            $this->assertSame(Worker::EXIT_SUCCESS, $exception->status);
        }

        $this->assertNull($worker->sleptFor);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(
            WorkerStopping::class,
            static fn (WorkerStopping $event): bool => $event->terminatesImmediately
        );
    }

    public function testWorkerCanWorkUntilQueueIsEmpty(): void
    {
        $workerOptions = new WorkerOptions;
        $workerOptions->stopWhenEmpty = true;

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob,
            $secondJob = new WorkerFakeJob,
        ]]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertTrue($secondJob->fired);

        $this->assertSame(0, $status);

        $this->events->assertDispatchedTimes(JobProcessing::class, 2);

        $this->events->assertDispatchedTimes(JobProcessed::class, 2);
    }

    public function testWorkerStopsWhenQueueIsEmptyForConfiguredSeconds(): void
    {
        $workerOptions = new WorkerOptions(stopWhenEmptyFor: 5);

        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->currentTime = 0;

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertSame(6.0, $worker->currentTime);
        $this->events->assertDispatchedTimes(WorkerIdle::class, 2);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event) use ($workerOptions): bool {
            return $event->status === Worker::EXIT_SUCCESS
                && $event->workerOptions === $workerOptions
                && $event->reason === WorkerStopReason::QueueEmptyFor;
        });
    }

    public function testWorkerResetsQueueEmptyTimerAfterProcessingJob(): void
    {
        $workerOptions = new WorkerOptions(stopWhenEmptyFor: 5);
        $worker = $this->getWorker('default', ['queue' => [
            $job = new WorkerFakeJob(function () use (&$worker): void {
                $worker->currentTime = 10;
            }),
        ]]);
        $worker->currentTime = 0;

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($job->fired);
        $this->assertSame(16.0, $worker->currentTime);
        $this->events->assertDispatchedTimes(WorkerIdle::class, 2);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event) use ($workerOptions): bool {
            return $event->status === Worker::EXIT_SUCCESS
                && $event->workerOptions === $workerOptions
                && $event->reason === WorkerStopReason::QueueEmptyFor;
        });
    }

    public function testWorkerDoesNotStopForAnEmptyQueueWhileAJobIsRunning(): void
    {
        $worker = $this->getWorker();
        $worker->currentTime = 10;
        $options = new WorkerOptions(stopWhenEmptyFor: 5);

        $this->assertNull($worker->stopIfNecessaryForTest(
            $options,
            startTime: 0,
            hasRunningJobs: true,
        ));
        $this->assertSame(
            [Worker::EXIT_SUCCESS, WorkerStopReason::QueueEmptyFor],
            $worker->stopIfNecessaryForTest(
                $options,
                startTime: 0,
                hasRunningJobs: false,
            ),
        );
    }

    public function testWorkerWaitsForConcurrencySlotWithoutPollingDelay(): void
    {
        $jobCompleted = false;
        $job = new WorkerFakeJob(function () use (&$jobCompleted): void {
            Coroutine::sleep(0.001);
            $jobCompleted = true;
        });
        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $options = new WorkerOptions;
        $options->concurrency = 1;
        $options->sleep = 3;
        $options->stopWhenEmpty = true;

        $status = $worker->daemon('default', 'queue', $options);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($job->fired);
        $this->exceptionHandler->assertNothingReported();
        $this->assertTrue($jobCompleted);
        $this->assertNull($worker->sleptFor);
    }

    public function testTimeoutWaitsWithoutPollingAndWinsOverNormalShutdown(): void
    {
        $timer = new QueueWorkerTimer;
        $gate = new Channel(1);
        $started = new Channel(1);
        $job = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($gate, $started): void {
            $started->push(true);
            $gate->pop(5);
        }));
        $job->allows('timeout')->returns(1);
        $worker = new class(...$this->workerDependencies('default', ['queue' => [$job]], timer: $timer)) extends KillTestWorker {
            /**
             * Keep real yielding waits while recording the pending-timeout delay.
             */
            public function sleep(float|int $seconds): void
            {
                $this->sleptFor = $seconds;
                Coroutine::sleep($seconds);
            }
        };
        $worker->currentTime = 100;
        $options = new WorkerOptions(timeout: 1, sleep: 0, maxTries: 1, maxJobs: 1);
        $job->attempts = 1;
        $daemonFinished = false;
        $daemon = Coroutine::create(static function () use ($worker, $options, &$daemonFinished): void {
            try {
                $worker->daemon('default', 'queue', $options);
                $daemonFinished = true;
            } catch (CanceledException) {
                // A real kill ends the process; this test cleans up its fake daemon.
            }
        });

        try {
            $this->assertTrue($started->pop(1));
            $worker->currentTime = 101;

            try {
                $timer->fire(1);
                $this->fail('Expected timeout termination.');
            } catch (WorkerKilledException $exception) {
                $this->assertSame(Worker::EXIT_ERROR, $exception->status);
            }

            $this->assertFalse($daemonFinished);
            $this->assertSame(0.1, $worker->sleptFor);
            $this->assertInstanceOf(TimeoutExceededException::class, $job->failedWith);
            $this->events->assertDispatchedOnce(WorkerStopping::class);
            $this->events->assertDispatched(WorkerStopping::class, static fn (WorkerStopping $event): bool => $event->reason === WorkerStopReason::TimedOut);
        } finally {
            $gate->close();
            EngineCoroutine::cancelById($daemon, throwException: true);
            Coroutine::join([$daemon], 1);
        }
    }

    public function testDaemonStopsImmediatelyWhenQueueIsEmptyAtStartup(): void
    {
        $workerOptions = new WorkerOptions;
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->sleep = 5;

        $worker = $this->getWorker('default', ['queue' => []]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertNull($worker->sleptFor);
        $this->assertSame(Worker::EXIT_SUCCESS, $status);
    }

    public function testPausedWorkerUsesItsActualStartTimeForMaxTime(): void
    {
        $worker = $this->getWorker(
            'default',
            ['queue' => []],
            static fn (): bool => true,
        );
        $worker->currentTime = 10;

        $status = $worker->daemon(
            'default',
            'queue',
            new WorkerOptions(sleep: 3, maxTime: 5),
        );

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertSame(16.0, $worker->currentTime);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(
            WorkerStopping::class,
            static fn (WorkerStopping $event): bool => $event->reason === WorkerStopReason::MaxTimeExceeded
        );
    }

    public function testWorkerStopsWhenMemoryExceeded(): void
    {
        $workerOptions = new WorkerOptions;

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob,
            $secondJob = new WorkerFakeJob,
        ]]);
        $worker->stopOnMemoryExceeded = true;

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertFalse($secondJob->fired);
        $this->assertSame(12, $status);

        $this->events->assertDispatchedOnce(JobProcessing::class);

        $this->events->assertDispatchedOnce(JobProcessed::class);
    }

    public function testWorkerMemoryExceededWhenMemoryIsZero(): void
    {
        $worker = new Worker(...$this->workerDependencies());
        $this->assertFalse($worker->memoryExceeded(0));
    }

    public function testWorkerMemoryExceededWhenMemoryGreaterThanZero(): void
    {
        $worker = new Worker(...$this->workerDependencies());
        $this->assertTrue($worker->memoryExceeded(1));
    }

    public function testWorkerMemoryExceededWhenMemoryIsNegative(): void
    {
        $worker = new Worker(...$this->workerDependencies());
        $this->assertFalse($worker->memoryExceeded(-1));
    }

    public function testWorkerMemoryExceededWhenMemoryIsAPercentage(): void
    {
        $worker = new class(...$this->workerDependencies()) extends Worker {
            /**
             * Get the current memory usage in megabytes.
             */
            protected function currentMemoryUsage(): int
            {
                return 512;
            }
        };

        $original = ini_set('memory_limit', '1G');

        try {
            $this->assertTrue($worker->memoryExceeded('50%'));
            $this->assertFalse($worker->memoryExceeded('51%'));
            $this->assertFalse($worker->memoryExceeded('512.5'));

            ini_set('memory_limit', '-1');

            $this->assertFalse($worker->memoryExceeded('50%'));
            $this->assertTrue($worker->memoryExceeded(512));
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    public function testDaemonShouldRunSkipsLoopingEventWhenNoListenersAreRegistered(): void
    {
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('hasListeners')->times(1)->with(Looping::class)->returns(false);
        $events->expects('until')->never();

        $worker = new LoopAwareWorker(
            new WorkerFakeManager('default', new WorkerFakeConnection('default', [])),
            $events,
            $this->exceptionHandler,
            fn () => false,
            $this->cache,
        );

        $this->assertTrue($worker->daemonShouldRunForTest(new WorkerOptions, 'default', 'queue'));
    }

    public function testLoopingEventCarriesWorkerOptions(): void
    {
        $options = new WorkerOptions;
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('hasListeners')->times(1)->with(Looping::class)->returns(true);
        $events->expects('until')->times(1)->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof Looping
                && $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->workerOptions === $options
        ))->returns(false);

        $worker = new LoopAwareWorker(
            new WorkerFakeManager('default', new WorkerFakeConnection('default', [])),
            $events,
            $this->exceptionHandler,
            static fn (): bool => false,
            $this->cache,
        );

        $this->assertFalse($worker->daemonShouldRunForTest($options, 'default', 'queue'));
    }

    public function testForcedWorkerDoesNotCheckMaintenanceMode(): void
    {
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('hasListeners')->times(1)->with(Looping::class)->returns(false);

        $worker = new LoopAwareWorker(
            new WorkerFakeManager('default', new WorkerFakeConnection('default', [])),
            $events,
            $this->exceptionHandler,
            fn (): never => $this->fail('A forced worker should not check maintenance mode.'),
            $this->cache,
        );

        $this->assertTrue($worker->daemonShouldRunForTest(new WorkerOptions(force: true), 'default', 'queue'));
    }

    public function testQueuePauseEventsTrackOnlyTheCurrentSelection(): void
    {
        $this->spyEvents();
        $paused = ['emails'];
        $manager = Double::for(QueueManager::class)->strict();
        $manager->allows('connection')->with('first')->returns(
            new WorkerFakeConnection('first', ['emails' => [], 'default' => []]),
        );
        $manager->allows('connection')->with('second')->returns(
            new WorkerFakeConnection('second', ['emails' => []]),
        );
        $manager->allows('getPausedQueues')->resolves(
            static function (array $queues, string $connection) use (&$paused): array {
                return $connection === 'first'
                    ? array_values(array_intersect($queues, $paused))
                    : [];
            },
        );
        $worker = new InsomniacWorker($manager, $this->events, $this->exceptionHandler, static fn (): bool => false, CoordinationCache::using(Double::for(CacheContract::class)->strict()));
        $options = new WorkerOptions(sleep: 0);
        $observed = [];
        $this->events->allows('dispatch')->resolves(function (object $event) use (&$observed): void {
            if ($event instanceof WorkerQueuePaused || $event instanceof WorkerQueueResumed) {
                $observed[] = [$event::class, $event->connectionName, $event->queue];
            }
        });

        $worker->runNextJob('first', 'emails', $options);
        $worker->runNextJob('first', 'emails', $options);
        $worker->runNextJob('second', 'emails', $options);
        $worker->runNextJob('first', 'emails', $options);
        $worker->runNextJob('first', 'default', $options);
        $worker->runNextJob('first', 'emails', $options);

        // Returning to a selection reports its current pause state without retaining other selections.
        $this->assertSame([
            [WorkerQueuePaused::class, 'first', 'emails'],
            [WorkerQueuePaused::class, 'first', 'emails'],
            [WorkerQueuePaused::class, 'first', 'emails'],
        ], $observed);

        $paused = [];
        $worker->runNextJob('first', 'emails', $options);
        $worker->runNextJob('first', 'emails', $options);

        $this->assertCount(4, $observed);
        $this->assertSame([WorkerQueueResumed::class, 'first', 'emails'], $observed[3]);
    }

    public function testPauseHistoryIsRetainedWithoutEventListeners(): void
    {
        $this->spyEvents();
        $manager = Double::for(QueueManager::class)->strict();
        $manager->allows('connection')->with('default')->returns(
            new WorkerFakeConnection('default', ['queue' => []]),
        );
        $manager->allows('getPausedQueues')->with(['queue'], 'default')->returns(['queue'], []);
        $listening = false;
        $dispatched = [];
        $this->events->allows('dispatch')->resolves(static function (object $event) use (&$dispatched): void {
            $dispatched[] = $event;
        });
        $this->events->allows('hasListeners')->resolves(
            static function (string $event) use (&$listening): bool {
                return $listening && $event === WorkerQueueResumed::class;
            },
        );
        $worker = new InsomniacWorker($manager, $this->events, $this->exceptionHandler, static fn (): bool => false, CoordinationCache::using(Double::for(CacheContract::class)->strict()));

        $worker->runNextJob('default', 'queue', new WorkerOptions(sleep: 0));
        $this->assertSame([], $dispatched);

        $listening = true;
        $worker->runNextJob('default', 'queue', new WorkerOptions(sleep: 0));

        $this->events->received('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof WorkerQueueResumed
                && $event->connectionName === 'default'
                && $event->queue === 'queue',
        ))->times(1);
    }

    public function testEachDaemonRunReportsInitiallyPausedQueues(): void
    {
        $manager = Double::for(QueueManager::class)->strict();
        $manager->allows('connection')->with('default')->returns(
            new WorkerFakeConnection('default', ['queue' => []]),
        );
        $manager->allows('getPausedQueues')->with(['queue'], 'default')->returns(['queue']);
        $cache = Double::for(CacheContract::class)->strict();
        $cache->allows('get')->with('hypervel:queue:restart')->returns(null);
        $worker = new InsomniacWorker($manager, $this->events, $this->exceptionHandler, static fn (): bool => false, CoordinationCache::using($cache));
        $options = new WorkerOptions(sleep: 0, stopWhenEmpty: true, memory: 1024);

        $this->assertSame(Worker::EXIT_SUCCESS, $worker->daemon('default', 'queue', $options));
        $this->assertSame(Worker::EXIT_SUCCESS, $worker->daemon('default', 'queue', $options));

        $this->assertCount(2, $this->events->dispatched(
            WorkerQueuePaused::class,
            static fn (WorkerQueuePaused $event): bool => $event->connectionName === 'default'
                && $event->queue === 'queue',
        ));
        $this->events->assertNotDispatched(WorkerQueueResumed::class);
    }

    public function testJobCanBeFiredBasedOnPriority(): void
    {
        $worker = $this->getWorker('default', [
            'high' => [$highJob = new WorkerFakeJob, $secondHighJob = new WorkerFakeJob],
            'low' => [$lowJob = new WorkerFakeJob],
        ]);

        $worker->runNextJob('default', 'high,low', new WorkerOptions);
        $this->assertTrue($highJob->fired);
        $this->assertFalse($secondHighJob->fired);
        $this->assertFalse($lowJob->fired);

        $worker->runNextJob('default', 'high,low', new WorkerOptions);
        $this->assertTrue($secondHighJob->fired);
        $this->assertFalse($lowJob->fired);

        $worker->runNextJob('default', 'high,low', new WorkerOptions);
        $this->assertTrue($lowJob->fired);
    }

    public function testWorkerPassesQueuePriorityIndexesToAwareConnections(): void
    {
        $connection = new WorkerFakeIndexAwareConnection('default', [
            'high' => [],
            'low' => [],
        ]);
        $worker = new InsomniacWorker(
            new WorkerFakeManager('default', $connection),
            $this->events,
            $this->exceptionHandler,
            fn () => false,
            $this->cache,
        );

        $worker->runNextJob('default', 'high,low', new WorkerOptions);

        $this->assertSame([
            ['high', 0],
            ['low', 1],
        ], $connection->pops);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExceptionIsReportedIfConnectionThrowsExceptionOnJobPop(bool $reportingThrows): void
    {
        $e = new RuntimeException('Pop failed.');
        if ($reportingThrows) {
            $this->captureErrorLog();
            $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
            $this->exceptionHandler->expects('report')->with(Argument::same($e))->throws(new RuntimeException('Reporting failed.'));
        }
        $worker = new InsomniacWorker(
            new WorkerFakeManager('default', new BrokenQueueConnection('default', $e)),
            $this->events,
            $this->exceptionHandler,
            static fn (): bool => false,
            $this->cache,
        );

        $worker->runNextJob('default', 'queue', $this->workerOptions());

        if (! $reportingThrows) {
            $this->exceptionHandler->assertReported(fn (RuntimeException $reported): bool => $reported === $e);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationDuringJobPopEscapesWithoutReportingOrSleeping(bool $cleanupThrows): void
    {
        $gate = $this->armCurrentCoroutineCancellation();
        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->setName('cancel-pop');
        $cleanupException = new RuntimeException('Pop cleanup failed.');
        Worker::popUsing('cancel-pop', static function () use ($gate, $cleanupThrows, $cleanupException): never {
            try {
                $gate->push(true);

                throw new RuntimeException('Cancellation was not delivered.');
            } finally {
                if ($cleanupThrows) {
                    throw $cleanupException;
                }
            }
        });

        $caught = null;
        try {
            $worker->runNextJob('default', 'queue', new WorkerOptions(sleep: 5));
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            Worker::popUsing('cancel-pop', null);
        }

        if ($cleanupThrows) {
            $this->assertSame($cleanupException, $caught);
            $this->assertInstanceOf(CanceledException::class, $caught->getPrevious());
        } else {
            $this->assertInstanceOf(CanceledException::class, $caught);
        }
        $this->assertNull($worker->sleptFor);
        $this->exceptionHandler->assertNothingReported();
        $this->events->assertNotDispatched(JobPopped::class);
    }

    public function testWorkerSleepsWhenQueueIsEmpty(): void
    {
        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['sleep' => 5]));
        $this->assertEquals(5, $worker->sleptFor);
    }

    public function testJobIsReleasedOnException(): void
    {
        $e = new RuntimeException;

        $job = new WorkerFakeJob(function () use ($e) {
            throw $e;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->assertEquals(10, $job->releaseAfter);
        $this->assertFalse($job->deleted);
        $this->exceptionHandler->assertReported(fn (RuntimeException $reported): bool => $reported === $e);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testIndependentChildCancellationUsesNormalJobFailureHandling(bool $lastAttempt): void
    {
        $cleanupException = new RuntimeException('Child cleanup failed.');
        $job = new WorkerFakeJob(static function () use ($cleanupException): void {
            (new Waiter)->wait(static function () use ($cleanupException): void {
                try {
                    EngineCoroutine::cancelById(Coroutine::id(), throwException: true);
                } finally {
                    Coroutine::sleep(0.001);
                    throw $cleanupException;
                }
            });
        });
        $job->attempts = 1;
        $worker = $this->getWorker('default', ['queue' => [$job]]);

        $worker->runNextJob('default', 'queue', new WorkerOptions(maxTries: $lastAttempt ? 1 : 3, backoff: 10));

        $this->assertSame($lastAttempt, $job->failed);
        $this->assertSame(! $lastAttempt, $job->released);
        if ($lastAttempt) {
            $this->assertInstanceOf(ChildCancellationException::class, $job->failedWith);
            $this->assertSame($cleanupException, $job->failedWith->getPrevious());
        } else {
            $this->assertSame(10, $job->releaseAfter);
        }
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertDispatchedOnce(JobAttempted::class);
        $this->events->assertNotDispatched(JobProcessed::class);
        $this->exceptionHandler->assertReportedCount(1);
        $this->exceptionHandler->assertReported(static fn (ChildCancellationException $exception): bool => $exception->getPrevious() === $cleanupException);
    }

    #[TestWith(['last attempt'])]
    #[TestWith(['exception limit'])]
    #[TestWith(['do not retry'])]
    #[TestWith(['release error'])]
    public function testReleasedAttemptReportsItsErrorWithoutAnotherOutcome(string $scenario): void
    {
        Worker::$pausable = false;
        $exception = new RuntimeException('The attempt relinquished its reservation.');
        $job = new WorkerLifecycleJob($this->container, static function (WorkerLifecycleJob $job) use ($exception): never {
            $job->release(30);

            throw $exception;
        });
        $releases = 0;
        $job->onReleased = static function () use (&$releases, $scenario, $exception): void {
            ++$releases;

            if ($scenario === 'release error') {
                throw $exception;
            }
        };
        if ($scenario === 'do not retry') {
            $this->exceptionHandler = Double::for(ShouldntRetryExceptionHandler::class)->passthru(new ShouldntRetryExceptionHandler);
            $this->exceptionHandler->expects('report')->with(Argument::same($exception));
            $this->exceptionHandler->expects('shouldStopRetries')->never();
        }
        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $cache = $this->cache->coordinationStore();
        $cache->put('job-exceptions:uuid', 2, 60);

        $worker->runNextJob('default', 'queue', new WorkerOptions(
            maxTries: $scenario === 'last attempt' ? 1 : 0,
            backoff: 60,
        ));

        $this->assertSame(1, $releases);
        $this->assertTrue($job->isReleased());
        $this->assertFalse($job->hasFailed());
        $this->assertFalse($job->isDeleted());
        $this->assertSame(2, $cache->get('job-exceptions:uuid'));
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobReleasedAfterException::class);
        $this->events->assertNotDispatched(JobFailed::class);
        if ($scenario !== 'do not retry') {
            $this->exceptionHandler->assertReportedCount(1);
            $this->exceptionHandler->assertReported(static fn (RuntimeException $reported): bool => $reported === $exception);
        }
    }

    public function testJobAttemptedEventIsDispatched(): void
    {
        $e = new RuntimeException;

        $job = new WorkerFakeJob(function () use ($e) {
            throw $e;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->events->assertDispatchedOnce(JobAttempted::class);
        $this->events->assertDispatched(JobAttempted::class, function (JobAttempted $event) use ($job, $e): bool {
            return $event->connectionName === 'default'
                && $event->job === $job
                && $event->exception === $e
                && ! $event->successful()
                && is_float($event->duration)
                && is_numeric($event->memoryUsage)
                && $event->memoryUsage > 0;
        });
    }

    public function testJobIsFailedIfExceptionHandlerSaysItShouldntRetry(): void
    {
        $exception = new RuntimeException;
        $job = new WorkerFakeJob(static function () use ($exception): never {
            throw $exception;
        });
        $this->exceptionHandler = new ShouldntRetryExceptionHandler;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertSame($exception, $job->failedWith);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertDispatched(
            JobExceptionOccurred::class,
            static fn (JobExceptionOccurred $event): bool => $event->job === $job
                && $event->exception === $exception
                && $event->job->hasFailed(),
        );
        $this->events->assertNotDispatched(JobReleasedAfterException::class);
    }

    public function testExceptionFakeKeepsTheHandlersRetryPolicyWhenACounterWriteIsRefused(): void
    {
        Worker::$pausable = false;
        $exception = new RuntimeException;
        $job = new WorkerFakeJob(static function () use ($exception): never {
            throw $exception;
        });
        $job->maxExceptions = 2;
        $this->exceptionHandler = new ExceptionHandlerFake(new ShouldntRetryExceptionHandler);

        $worker = $this->getWorker('default', ['queue' => [$job]], cache: new Repository(new NullStore));
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->assertNull($job->releaseAfter);
        $this->assertSame($exception, $job->failedWith);
    }

    public function testExceptionIsNotReportedIfReportJobExceptionsIsDisabled(): void
    {
        $exception = new RuntimeException;
        $job = new WorkerFakeJob(static function () use ($exception): never {
            throw $exception;
        });

        Worker::$reportJobExceptions = false;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->exceptionHandler->assertNothingReported();
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
    }

    public function testJobExceptionsCanBeReportedUsingCustomCallback(): void
    {
        $exception = new RuntimeException;
        $job = new WorkerFakeJob(static fn () => throw $exception);
        $reported = [];
        Worker::reportUsing(static function (Throwable $exception, Job $job) use (&$reported): void {
            $reported[] = [$exception, $job];
        });

        try {
            $this->getWorker('default', ['queue' => [$job]])->runNextJob('default', 'queue', $this->workerOptions());
            $this->assertSame([[$exception, $job]], $reported);
            $this->exceptionHandler->assertNothingReported();
        } finally {
            Worker::reportUsing(null);
        }
    }

    public function testCanceledCrashCountDoesNotReportAnUnconfirmedFailure(): void
    {
        $job = new WorkerFakeJob;
        $job->payload = ['countCrashesAsExceptions' => true];
        $job->attempts = 2;
        $job->maxTries = 0;
        $job->maxExceptions = 2;
        $cancellation = new CanceledException;
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('has')->with('job-processing:fake-uu-id::1')->returns(true);
        $cache->expects('forget')->with('job-processing:fake-uu-id::1');
        $cache->allows('add')->returns(false);
        $cache->expects('increment')->throws($cancellation);

        try {
            $this->getWorker(cache: $cache)->process('default', $job, $this->workerOptions());
            $this->fail('Expected counter cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->exceptionHandler->assertNothingReported();
    }

    public function testFailedReleaseReportsTheJobAndReleaseErrorsOnce(): void
    {
        $failure = new RuntimeException('job');
        $release = new RuntimeException('release');
        $job = new WorkerFakeJob(static fn () => throw $failure);
        $job->beforeReleasing(static fn () => throw $release);
        $reported = [];
        Worker::reportUsing(static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $this->getWorker('default', ['queue' => [$job]])->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertSame([$failure, $release], $reported);
    }

    public function testCancellationWhileReportingCounterFailurePreservesTheJobError(): void
    {
        $failure = new RuntimeException('job');
        $job = new WorkerFakeJob(static fn () => throw $failure);
        $job->maxExceptions = 2;
        $cancellation = new CanceledException;
        $cache = Double::for(CacheContract::class)->strict();
        $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();

        $this->captureErrorLog();
        $counterFailure = new RuntimeException('Counter write failed.');
        $cache->expects('add')->throws($counterFailure);
        $this->exceptionHandler->expects('report')->with(Argument::same($counterFailure))->throws($cancellation);

        $reported = [];
        Worker::reportUsing(static function (Throwable $exception, Job $job) use (&$reported): void {
            $reported[] = [$exception, $job];
        });

        try {
            $this->getWorker(cache: $cache)->process('default', $job, $this->workerOptions());
            $this->fail('Expected counter cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame([[$failure, $job]], $reported);
    }

    public function testFailedCustomReporterDoesNotReportAnInvalidPayloadTwice(): void
    {
        $log = $this->captureErrorLog();
        $exception = new InvalidPayloadException('Invalid queue payload.', '{invalid');
        $job = new WorkerInvalidPayloadJob($exception);
        $reported = [];
        Worker::$reportJobExceptions = false;
        Worker::reportUsing(static function (Throwable $exception, Job $job) use (&$reported): never {
            $reported[] = [$exception, $job];
            throw new RuntimeException('Custom reporter failed.');
        });

        $this->getWorker('default', ['queue' => [$job]])->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertSame([[$exception, $job]], $reported);
        $this->assertTrue($job->hasFailed());
        $this->assertStringContainsString('Custom reporter failed.', file_get_contents($log));
        $this->exceptionHandler->assertNothingReported();
    }

    public function testJobIsNotReleasedIfItHasExceededMaxAttempts(): void
    {
        Worker::$pausable = false;
        $e = new RuntimeException;

        $job = new WorkerFakeJob(function ($job) use ($e) {
            // In normal use this would be incremented by being popped off the queue
            ++$job->attempts;

            throw $e;
        });

        $job->attempts = 1;
        $job->maxExceptions = 4;
        $cache = new Repository(new WorkerArrayStore);
        $cache->put('job-exceptions:' . $job->uuid, 1, 60);

        $worker = $this->getWorker('default', ['queue' => [$job]], cache: $cache);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['maxTries' => 1]));

        $this->assertNull($cache->get('job-exceptions:' . $job->uuid));
        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertEquals($e, $job->failedWith);
        $this->exceptionHandler->assertReported(fn (RuntimeException $reported): bool => $reported === $e);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
    }

    public function testJobIsNotReleasedIfItHasExpired(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::create(2026, 1, 1, 0, 0, 0));

        $e = new RuntimeException;

        $job = new WorkerFakeJob(function ($job) use ($e) {
            // In normal use this would be incremented by being popped off the queue
            ++$job->attempts;

            throw $e;
        });

        $job->retryUntil = $now->addSecond()->getTimestamp();

        $job->attempts = 0;

        CarbonImmutable::setTestNow($now->addSecond());

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertEquals($e, $job->failedWith);
        $this->exceptionHandler->assertReported(fn (RuntimeException $reported): bool => $reported === $e);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
    }

    public function testJobIsFailedIfItHasAlreadyExceededMaxAttempts(): void
    {
        $job = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });

        $job->attempts = 2;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['maxTries' => 1]));

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $job->failedWith);
        $this->exceptionHandler->assertReported(MaxAttemptsExceededException::class);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
    }

    public function testCrashesAreNotCountedUnlessTheJobCountsCrashesAsExceptions(): void
    {
        $worker = $this->getWorker();
        $cache = $this->cache->coordinationStore();

        $job = new WorkerFakeJob;
        $job->uuid = 'uuid';
        $job->maxExceptions = 1;

        $job->attempts = 2;
        $cache->put('job-processing:uuid::1', true, ttl: null);
        $worker->process('default', $job, new WorkerOptions(maxTries: 0));

        $this->assertTrue($job->fired);
        $this->assertFalse($job->hasFailed());
        $this->assertNull($cache->get('job-exceptions:uuid'));
    }

    public function testJobIsFailedIfTheWorkerDiedWhileProcessingItAndItHasExceededMaxExceptions(): void
    {
        $worker = $this->getWorker();
        $cache = $this->cache->coordinationStore();

        $first = new WorkerFakeJob;
        $second = new WorkerFakeJob;
        $first->uuid = $second->uuid = 'uuid';
        $first->maxExceptions = $second->maxExceptions = 2;
        $first->payload = $second->payload = ['countCrashesAsExceptions' => true];
        $first->attempts = 2;
        $second->attempts = 3;
        $options = new WorkerOptions(maxTries: 0);

        // Simulate the worker dying during the previous attempt by leaving its marker behind...
        $cache->put('job-processing:uuid::1', true, ttl: null);
        $worker->process('default', $first, $options);

        $this->assertTrue($first->fired);
        $this->assertFalse($first->hasFailed());
        $this->assertSame(1, $cache->get('job-exceptions:uuid'));

        $cache->put('job-processing:uuid::2', true, ttl: null);

        try {
            $worker->process('default', $second, $options);
        } catch (MaxAttemptsExceededException) {
        }

        $this->assertFalse($second->fired);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $second->failedWith);
        $this->assertNull($cache->get('job-processing:uuid::2'));
        $this->assertNull($cache->get('job-processing:uuid::3'));
    }

    public function testExpiredAttemptCannotClearTheNextWorkersCrashMarker(): void
    {
        $worker = $this->getWorker(cache: $cache = new Repository(new WorkerArrayStore));
        $options = new WorkerOptions(maxTries: 0);
        $interrupted = new CanceledException;
        $second = new WorkerFakeJob(static function () use ($interrupted): never {
            throw $interrupted;
        });
        $first = new WorkerFakeJob(function (WorkerFakeJob $job) use ($worker, $options, $second, $interrupted): void {
            try {
                $worker->process('default', $second, $options);
            } catch (CanceledException $exception) {
                $this->assertSame($interrupted, $exception);
            }

            $job->release();
        });
        $third = new WorkerFakeJob;
        foreach ([$first, $second, $third] as $index => $attempt) {
            $attempt->attempts = $index + 1;
            $attempt->payload = ['countCrashesAsExceptions' => true];
            $attempt->maxExceptions = 3;
        }

        $worker->process('default', $first, $options);
        $worker->process('default', $third, $options);
        $this->assertSame(2, $cache->get('job-exceptions:' . $third->uuid()));
    }

    public function testAttemptsThatFinishDoNotLeaveTheirMarkerBehind(): void
    {
        $worker = $this->getWorker();
        $cache = $this->cache->coordinationStore();

        $released = new WorkerFakeJob(static fn (WorkerFakeJob $job) => $job->release());
        $thrown = new WorkerFakeJob(static fn () => throw new RuntimeException);
        $released->uuid = $thrown->uuid = 'uuid';
        $released->maxExceptions = $thrown->maxExceptions = 2;
        $released->payload = $thrown->payload = ['countCrashesAsExceptions' => true];
        $released->attempts = $thrown->attempts = 1;
        $released->maxTries = $thrown->maxTries = 2;

        $worker->process('default', $released, $this->workerOptions());

        $this->assertNull($cache->get('job-exceptions:uuid'));
        $this->assertNull($cache->get('job-processing:uuid::1'));

        try {
            $worker->process('default', $thrown, $this->workerOptions());
        } catch (RuntimeException) {
        }

        $this->assertFalse($thrown->hasFailed());
        $this->assertSame(1, $cache->get('job-exceptions:uuid'));
        $this->assertNull($cache->get('job-processing:uuid::1'));
    }

    #[TestWith(['release'])]
    #[TestWith(['exception'])]
    #[TestWith(['fail'])]
    #[TestWith(['fail-before-fire'])]
    #[TestWith(['release-before-fire'])]
    public function testHandoffsDoNotCountFalseCrashesOrClearTheNextAttemptsMarker(string $handoff): void
    {
        $this->events = new EventsDispatcher($this->container);
        $this->container->instance(EventDispatcher::class, $this->events);
        $cache = new Repository(new WorkerArrayStore);
        $worker = $this->getWorker(cache: $cache);
        $started = new Channel(1);
        $finish = new Channel(1);
        $nextCoroutine = null;
        $failures = [];
        $failure = new RuntimeException('Retry this attempt.');

        $next = new WorkerLifecycleJob($this->container, static function () use ($started, $finish): void {
            $started->push(true);
            if (! $finish->pop(5)) {
                throw new RuntimeException('The next attempt was not allowed to finish.');
            }
        });
        $next->attempt = in_array($handoff, ['fail', 'fail-before-fire'], true) ? 1 : 2;
        $startNext = function () use ($cache, $worker, $next, &$nextCoroutine, &$failures): void {
            $this->assertNull($cache->get('job-processing:uuid::1'));
            $nextCoroutine = Coroutine::create(static function () use ($worker, $next, &$failures): void {
                try {
                    $worker->process('default', $next, new WorkerOptions(maxTries: 2));
                } catch (Throwable $exception) {
                    $failures[] = $exception;
                }
            });
        };

        $first = new WorkerLifecycleJob($this->container, static function (WorkerLifecycleJob $job) use ($handoff, $failure): void {
            if ($handoff === 'release-before-fire' || $handoff === 'fail-before-fire') {
                throw new RuntimeException('The listener already finished this attempt.');
            }

            if ($handoff === 'exception') {
                throw $failure;
            }

            if ($handoff === 'fail') {
                $job->fail($failure);
            } else {
                $job->release();
            }
        });
        $first->onReleased = $startNext;
        $this->events->listen(JobFailed::class, static function (JobFailed $event) use ($first, $startNext): void {
            if ($event->job === $first) {
                $startNext();
            }
        });
        if (in_array($handoff, ['fail-before-fire', 'release-before-fire'], true)) {
            $this->events->listen(JobProcessing::class, static function (JobProcessing $event) use ($first, $failure, $handoff): void {
                if ($event->job === $first) {
                    if ($handoff === 'fail-before-fire') {
                        $event->job->fail($failure);
                    } else {
                        $event->job->release();
                    }
                }
            });
        }

        try {
            try {
                $worker->process('default', $first, new WorkerOptions(maxTries: 2));
                $this->assertNotSame('exception', $handoff);
            } catch (RuntimeException $exception) {
                $this->assertSame('exception', $handoff);
                $this->assertSame($failure, $exception);
            }

            $this->assertTrue($started->pop(5));
            $this->assertSame($handoff === 'exception' ? 1 : null, $cache->get('job-exceptions:uuid'));
            $this->assertTrue($cache->get('job-processing:uuid::' . $next->attempt));
        } finally {
            $finish->push(true, 1);
            if ($nextCoroutine !== null) {
                Coroutine::join([$nextCoroutine], 5);
            }
        }

        $this->assertSame([], $failures);
        $this->assertNull($cache->get('job-processing:uuid::' . $next->attempt));
    }

    public function testFailedMarkerCleanupDoesNotPreventTheWorkersReleaseRetry(): void
    {
        $this->events = new EventsDispatcher($this->container);
        $this->container->instance(EventDispatcher::class, $this->events);
        $cache = new Repository(new WorkerArrayStore);
        $cache->setEventDispatcher($this->events);
        $worker = $this->getWorker(cache: $cache);
        $failure = new RuntimeException('Marker deletion failed.');
        $forgetCalls = 0;
        $failedEvents = [];

        $this->events->listen(ForgettingKey::class, static function (ForgettingKey $event) use (&$forgetCalls, $failure): void {
            if ($event->key === 'job-processing:uuid::1' && ++$forgetCalls === 1) {
                throw $failure;
            }
        });
        $this->events->listen(JobFailed::class, static function (JobFailed $event) use (&$failedEvents): void {
            $failedEvents[] = $event;
        });
        $job = new WorkerLifecycleJob($this->container, static function (WorkerLifecycleJob $job): void {
            $job->fail(new RuntimeException('Fail this job.'));
        });

        try {
            $worker->process('default', $job, new WorkerOptions(maxTries: 0));
            $this->fail('The cleanup exception must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse($job->hasFailed());
        $this->assertTrue($job->isReleased());
        $this->assertSame([], $failedEvents);
        $this->assertSame(2, $forgetCalls);
        $this->assertNull($cache->get('job-processing:uuid::1'));
    }

    #[TestWith([false, 'release', null])]
    #[TestWith([true, 'release', null])]
    #[TestWith([false, 'delete', null])]
    #[TestWith([true, 'delete', null])]
    #[TestWith([false, 'release', true])]
    #[TestWith([false, 'release', false])]
    public function testTimeoutPoliciesWaitForTheInterruptionHandlerOutcome(bool $bodyThrows, string $outcome, ?bool $throwCancellation): void
    {
        Worker::$killOnTimeout = false;
        Worker::$pausable = false;
        $timer = new QueueWorkerTimer;
        $bodyGate = new Channel(1);
        $notificationGate = new Channel(1);
        $bodyFailure = new RuntimeException('Body failed during notification.');
        $caught = null;
        $notificationStarted = false;
        $job = Double::for(WorkerFakeJob::class)->passthru(new WorkerFakeJob(static function () use ($bodyGate, $bodyThrows, $bodyFailure): void {
            $bodyGate->pop();
            if ($bodyThrows) {
                throw $bodyFailure;
            }
        }));
        $job->allows('timeout')->returns(5);
        $job->expects($outcome === 'release' ? 'delete' : 'release')->never();
        $job->shouldFailOnTimeout = true;
        $job->maxExceptions = 2;
        $interruptible = Double::for(Interruptible::class)->strict();
        $interruptible->expects('interrupted')->with(SIGALRM)->resolves(
            static function () use ($notificationGate, &$notificationStarted, $job, $outcome): void {
                $notificationStarted = true;
                $notificationGate->pop();
                $job->{$outcome}();
            }
        );
        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($interruptible);
        $job->resolvedJob = $handler;
        $worker = new KillTestWorker(...$this->workerDependencies('default', ['queue' => [$job]], timer: $timer));
        $cache = $this->cache->coordinationStore();
        $worker->currentTime = 100;
        $options = new WorkerOptions(maxTries: 0);
        $worker->startMonitorForTest($options);
        $bodyId = Coroutine::create(static function () use ($worker, $options, &$caught): void {
            try {
                $worker->runNextJob('default', 'queue', $options);
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });
        $worker->currentTime = 105;
        $monitorId = Coroutine::create(static fn () => $timer->fire(1));

        try {
            $this->assertTrue($notificationStarted);
            $bodyGate->push(true);
            $this->assertTrue(Coroutine::exists($bodyId));
            $this->assertFalse($job->isDeletedOrReleased());
            $this->assertFalse($job->hasFailed());
            $this->exceptionHandler->assertNothingReported();

            if ($throwCancellation !== null) {
                EngineCoroutine::cancelById($bodyId, throwException: $throwCancellation);
                Coroutine::join([$bodyId], 5);
                $this->assertInstanceOf(CanceledException::class, $caught);
                $this->assertFalse($job->isDeletedOrReleased());
                $this->assertFalse($job->hasFailed());
                $this->events->assertDispatched(
                    JobAttempted::class,
                    static fn (JobAttempted $event): bool => $event->canceled && $event->exception instanceof TimeoutExceededException,
                );
            }

            $notificationGate->push(true);
            Coroutine::join([$bodyId, $monitorId], 5);
            $job->received($outcome)->times(1);
            $this->assertSame($outcome === 'release', $job->isReleased());
            $this->assertSame($outcome === 'delete', $job->isDeleted());
            $this->assertFalse($job->hasFailed());
            $this->assertNull($cache->get('job-exceptions:' . $job->uuid));
            $this->events->assertNotDispatched(JobReleasedAfterException::class);
            $this->events->assertNotDispatched(JobFailed::class);
            $this->exceptionHandler->assertReportedCount($bodyThrows ? 2 : 0);
            if ($bodyThrows) {
                $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $bodyFailure);
                $this->exceptionHandler->assertReported(TimeoutExceededException::class);
            }
            if ($throwCancellation === null) {
                $this->assertNull($caught);
            }
        } finally {
            $bodyGate->close();
            $notificationGate->close();
            Coroutine::join([$bodyId, $monitorId], 5);
        }
    }

    public function testInterruptedReleaseSerializesMarkerCleanupWithTheFinishingBody(): void
    {
        Worker::$killOnTimeout = false;
        $timer = new QueueWorkerTimer;
        $worker = new KillTestWorker(...$this->workerDependencies(timer: $timer));
        $worker->currentTime = 100;
        $cache = $this->cache->coordinationStore();
        $cache->setEventDispatcher($cacheEvents = new EventsDispatcher($this->container));
        $forgetEntered = new Channel(1);
        $allowForget = new Channel(1);
        $releaseGate = new Channel(1);
        $releaseStarted = new Channel(1);
        $nextStarted = new Channel(1);
        $nextFinish = new Channel(1);
        $forgetCalls = 0;
        $handedOff = false;
        $monitorException = null;
        $failures = [];
        $coroutines = [];

        $cacheEvents->listen(ForgettingKey::class, static function (ForgettingKey $event) use (&$forgetCalls, $forgetEntered, $allowForget): void {
            if ($event->key !== 'job-processing:uuid::1' || ++$forgetCalls !== 1) {
                return;
            }

            $forgetEntered->push(true);
            if (! $allowForget->pop(5)) {
                throw new RuntimeException('Marker deletion was not allowed to finish.');
            }
        });

        $next = new WorkerLifecycleJob($this->container, static function () use ($nextStarted, $nextFinish): void {
            $nextStarted->push(true);
            if (! $nextFinish->pop(5)) {
                throw new RuntimeException('The next attempt was not allowed to finish.');
            }
        });
        $next->attempt = 2;
        $first = Double::for(WorkerLifecycleJob::class)->passthru(new WorkerLifecycleJob($this->container, static function () use ($releaseGate, $releaseStarted): void {
            if (! $releaseGate->pop(5)) {
                throw new RuntimeException('The first attempt was not allowed to release.');
            }
            $releaseStarted->push(true);
        }, 5));
        $interruptible = Double::for(Interruptible::class)->strict();
        $interruptible->expects('interrupted')->with(SIGALRM)->resolves(static fn (): mixed => $first->release());
        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($interruptible);
        $first->allows('getResolvedJob')->returns($handler);
        $first->onReleased = static function () use (&$handedOff, &$coroutines, &$failures, $worker, $next): void {
            $handedOff = true;
            $coroutines[] = Coroutine::create(static function () use ($worker, $next, &$failures): void {
                try {
                    $worker->process('default', $next, new WorkerOptions(maxTries: 2));
                } catch (Throwable $exception) {
                    $failures[] = $exception;
                }
            });
        };
        $worker->startMonitorForTest(new WorkerOptions(maxTries: 0));

        try {
            $coroutines[] = Coroutine::create(static function () use ($worker, $first, &$failures): void {
                try {
                    $worker->process('default', $first, new WorkerOptions);
                } catch (Throwable $exception) {
                    $failures[] = $exception;
                }
            });
            $worker->currentTime = 105;
            $coroutines[] = Coroutine::create(static function () use ($timer, &$monitorException): void {
                try {
                    $timer->fire(1);
                } catch (Throwable $exception) {
                    $monitorException = $exception;
                }
            });

            $this->assertTrue($forgetEntered->pop(5));
            $releaseGate->push(true);
            $this->assertTrue($releaseStarted->pop(5));
            $this->assertFalse($handedOff);
            $allowForget->push(true);
            $this->assertTrue($nextStarted->pop(5));
            Coroutine::join(array_slice($coroutines, 0, 2), 5);

            $this->assertTrue($handedOff);
            $this->assertSame(1, $forgetCalls);
            $this->assertNull($monitorException);
            $this->assertNull($cache->get('job-exceptions:uuid'));
            $this->assertNull($cache->get('job-processing:uuid::1'));
            $this->assertTrue($cache->get('job-processing:uuid::2'));
        } finally {
            $releaseGate->push(true, 0.01);
            $allowForget->push(true, 0.01);
            $nextFinish->push(true, 0.01);
            Coroutine::join($coroutines, 5);
        }

        $this->assertSame([], $failures);
        $this->assertNull($cache->get('job-processing:uuid::2'));
    }

    public function testCrashCountingRejectsJobsWithoutLifecycleCallbacksBeforeExecution(): void
    {
        $job = Double::for(WorkerContractOnlyJob::class)->passthru(new WorkerContractOnlyJob);
        $job->allows('payload')->returns(['countCrashesAsExceptions' => true]);
        $job->allows('uuid')->returns('unsupported');
        $job->allows('maxExceptions')->returns(2);
        $job->expects('fire')->never();
        $job->expects('release')->never();

        $worker = $this->getWorker();
        $cache = $this->cache->coordinationStore();

        try {
            $worker->process('default', $job, $this->workerOptions());
            $this->fail('An unsupported job must fail before execution.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(JobLifecycleCallbacks::class, $exception->getMessage());
            $job->received('fail')->with(Argument::same($exception))->times(1);
        }

        $this->assertNull($cache->get('job-processing:unsupported::0'));
    }

    public function testJobIsFailedIfItHasAlreadyExpired(): void
    {
        $job = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });

        $job->retryUntil = CarbonImmutable::now()->addSeconds(2)->getTimestamp();

        $job->attempts = 1;

        CarbonImmutable::setTestNow(
            CarbonImmutable::now()->addSeconds(3)
        );

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $job->failedWith);
        $this->exceptionHandler->assertReported(MaxAttemptsExceededException::class);
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
        $this->events->assertNotDispatched(JobProcessed::class);
    }

    public function testJobIsFailedWhenTheMaxExceptionsCounterReachesTheLimit(): void
    {
        $exception = new RuntimeException('Job failed.');
        $job = new WorkerFakeJob;
        $job->maxExceptions = 3;
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('add')->with('job-exceptions:' . $job->uuid, 1, 86_400)->returns(false);
        $cache->expects('increment')->with('job-exceptions:' . $job->uuid)->returns(3);
        $cache->expects('forget')->with('job-exceptions:' . $job->uuid);
        $worker = $this->getWorker(cache: $cache);

        $worker->markJobAsFailedIfWillExceedMaxExceptionsForTest($job, $exception);

        $this->assertSame($exception, $job->failedWith);
    }

    public function testRefusedCounterDeletionStillFailsTheJobAtItsFirstException(): void
    {
        Worker::$pausable = false;
        $failure = new RuntimeException('job');
        $job = new WorkerFakeJob(static fn () => throw $failure);
        $job->maxExceptions = 1;
        $cache = new Repository(new class extends WorkerArrayStore {
            public function forget(string $key): bool
            {
                return false;
            }
        }, ['store' => 'blocked']);
        $worker = $this->getWorker('default', ['queue' => [$job]], cache: $cache);

        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertSame($failure, $job->failedWith);
        $this->exceptionHandler->assertReported(fn (RuntimeException $error): bool => $error === $failure);
        $this->exceptionHandler->assertReported(fn (RuntimeException $error): bool => $error->getMessage() === 'Cache store [blocked] rejected forget().');
        $this->events->assertDispatchedOnce(JobExceptionOccurred::class);
    }

    public function testRejectedCounterIncrementDoesNotFailTheJobEvenAtAZeroLimit(): void
    {
        $job = new WorkerFakeJob;
        $job->maxExceptions = 0;
        $failure = new RuntimeException('Counter write failed.');
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('add')->with('job-exceptions:' . $job->uuid, 1, 86_400)->returns(false);
        $cache->expects('increment')->with('job-exceptions:' . $job->uuid)->throws($failure);
        $cache->expects('forget')->never();
        $worker = $this->getWorker(cache: $cache);

        $worker->markJobAsFailedIfWillExceedMaxExceptionsForTest($job, new RuntimeException('Job failed.'));

        $this->assertNull($job->failedWith);
        $this->exceptionHandler->assertReported(fn (RuntimeException $error): bool => $error === $failure);
    }

    public function testJobBasedMaxRetries(): void
    {
        $job = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });
        $job->attempts = 2;

        $job->maxTries = 10;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['maxTries' => 1]));

        $this->assertFalse($job->deleted);
        $this->assertNull($job->failedWith);
    }

    public function testJobBasedFailedDelay(): void
    {
        $job = new WorkerFakeJob(function ($job) {
            throw new Exception('Something went wrong.');
        });

        $job->attempts = 1;
        $job->backoff = 10;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 3, 'maxTries' => 0]));

        $this->assertEquals(10, $job->releaseAfter);
    }

    #[TestWith([[10, 20, 30], null])]
    #[TestWith([3, '10,20,30'])]
    #[TestWith([3, [10, 20, 30]])]
    public function testBackoffScheduleUsesTheDelayForTheCurrentAttempt(array|int $workerBackoff, array|string|null $jobBackoff): void
    {
        $job = new WorkerFakeJob(function () {
            throw new Exception('Something went wrong.');
        });

        $job->attempts = 2;
        $job->backoff = $jobBackoff;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => $workerBackoff, 'maxTries' => 0]));

        $this->assertSame(20, $job->releaseAfter);
    }

    public function testJobRunsIfAppIsNotInMaintenanceMode(): void
    {
        $firstJob = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });

        $secondJob = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });

        $maintenanceFlags = [false, true];

        $maintenanceModeChecker = function () use (&$maintenanceFlags) {
            if ($maintenanceFlags) {
                return array_shift($maintenanceFlags);
            }

            throw new LoopBreakerException;
        };

        $worker = $this->getWorker('default', ['queue' => [$firstJob, $secondJob]], $maintenanceModeChecker);

        try {
            $worker->daemon('default', 'queue', $this->workerOptions());

            $this->fail('Expected LoopBreakerException to be thrown');
        } catch (LoopBreakerException) {
            $this->assertSame(1, $firstJob->attempts);

            $this->assertSame(0, $secondJob->attempts);
        }
    }

    public function testJobDoesNotFireIfDeleted(): void
    {
        $job = new WorkerFakeJob(function () {
            return true;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $job->delete();
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->events->assertDispatchedOnce(JobProcessed::class);
        $this->assertFalse($job->hasFailed());
        $this->assertFalse($job->isReleased());
        $this->assertTrue($job->isDeleted());
    }

    public function testJobReleasedEventIsRaisedWhenJobReleasesItself(): void
    {
        $job = new WorkerFakeJob(static function (WorkerFakeJob $job): void {
            $job->release(10);
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertTrue($job->isReleased());
        $this->assertFalse($job->isDeleted());
        $this->events->assertDispatchedOnce(JobReleased::class);
        $this->events->assertDispatched(
            JobReleased::class,
            static fn (JobReleased $event): bool => $event->connectionName === 'default'
                && $event->job === $job,
        );
    }

    public function testWorkerPicksJobUsingCustomCallbacks(): void
    {
        $worker = $this->getWorker('default', [
            'default' => [$defaultJob = new WorkerFakeJob],
            'custom' => [$customJob = new WorkerFakeJob],
        ]);

        $worker->runNextJob('default', 'default', new WorkerOptions);
        $worker->runNextJob('default', 'default', new WorkerOptions);

        $this->assertTrue($defaultJob->fired);
        $this->assertFalse($customJob->fired);

        $worker2 = $this->getWorker('default', [
            'default' => [$defaultJob = new WorkerFakeJob],
            'custom' => [$customJob = new WorkerFakeJob],
        ]);

        $worker2->setName('myworker');

        Worker::popUsing('myworker', function ($pop) {
            return $pop('custom');
        });

        $worker2->runNextJob('default', 'default', new WorkerOptions);
        $worker2->runNextJob('default', 'default', new WorkerOptions);

        $this->assertFalse($defaultJob->fired);
        $this->assertTrue($customJob->fired);

        $this->events->assertDispatchedTimes(JobPopped::class, 2);
        $this->exceptionHandler->assertNothingReported();

        Worker::popUsing('myworker', null);
    }

    public function testFlushStateResetsWorkerStaticState(): void
    {
        Worker::popUsing('myworker', function ($pop) {
            return $pop('custom');
        });
        Worker::$memoryExceededExitCode = 99;
        Worker::$timedOutExitCode = 98;
        Worker::$reportJobExceptions = false;
        Worker::$stopOnLostConnection = false;
        Worker::$restartable = false;
        Worker::$pausable = false;
        Worker::killUsing(static fn (): never => throw new RuntimeException('Stale kill callback.'));
        Worker::reportUsing(static fn (): never => throw new RuntimeException('Stale report callback.'));

        Worker::flushState();

        $this->assertNull(Worker::$memoryExceededExitCode);
        $this->assertNull(Worker::$timedOutExitCode);
        $this->assertTrue(Worker::$reportJobExceptions);
        $this->assertTrue(Worker::$stopOnLostConnection);
        $this->assertTrue(Worker::$restartable);
        $this->assertTrue(Worker::$pausable);

        $worker = $this->getWorker('default', [
            'default' => [$defaultJob = new WorkerFakeJob(static fn () => throw new RuntimeException('Job failed.'))],
            'custom' => [$customJob = new WorkerFakeJob],
        ]);
        $worker->setName('myworker');

        $worker->runNextJob('default', 'default', new WorkerOptions);

        $this->assertTrue($defaultJob->fired);
        $this->assertFalse($customJob->fired);
        $this->exceptionHandler->assertReported(RuntimeException::class);

        $this->expectException(WorkerKilledException::class);

        (new KillTestWorker(...$this->workerDependencies()))->kill('default', 'queue');
    }

    public function testWorkerCanBeKilledUsingCustomCallback(): void
    {
        $failure = new RuntimeException('The kill callback failed.');
        $callbackStatus = null;
        Worker::killUsing(function (int $status) use ($failure, &$callbackStatus): never {
            $callbackStatus = $status;

            throw $failure;
        });

        try {
            (new KillTestWorker(...$this->workerDependencies('default', ['queue' => []])))
                ->kill('default', 'default', 124, new WorkerOptions, WorkerStopReason::TimedOut);
        } catch (WorkerKilledException $exception) {
            $this->assertSame(124, $exception->status);
        }

        $this->assertSame(124, $callbackStatus);
        $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $failure);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event): bool {
            return $event->status === 124
                && $event->reason === WorkerStopReason::TimedOut;
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStoppingListenerFailureCannotPreventTheKillCallbackOrTermination(bool $reportingThrows): void
    {
        $failure = new RuntimeException('The stopping listener failed.');
        $this->spyEvents();
        $this->events->expects('dispatch')->times(1)->with(Argument::type(WorkerStopping::class))->throws($failure);
        $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
        $report = $this->exceptionHandler->expects('report')->times(1)->with(Argument::same($failure));
        if ($reportingThrows) {
            $this->captureErrorLog();
            $report->throws(new RuntimeException('Reporting failed.'));
        }

        $callbackStatus = null;
        Worker::killUsing(function (int $status) use (&$callbackStatus): void {
            $callbackStatus = $status;
        });

        try {
            (new KillTestWorker(...$this->workerDependencies()))
                ->kill('default', 'queue', 124, new WorkerOptions, WorkerStopReason::TimedOut);
        } catch (WorkerKilledException $exception) {
            $this->assertSame(124, $exception->status);
        }

        $this->assertSame(124, $callbackStatus);
    }

    public function testWorkerStartingIsDispatched(): void
    {
        $workerOptions = new WorkerOptions;
        $workerOptions->stopWhenEmpty = true;

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob,
            $secondJob = new WorkerFakeJob,
        ]]);

        $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertTrue($secondJob->fired);

        $this->events->assertDispatchedOnce(WorkerStarting::class);
    }

    public function testWorkerIdleIsDispatched(): void
    {
        $workerOptions = new WorkerOptions(stopWhenEmpty: true);
        $worker = $this->getWorker('default', ['queue' => []]);

        $worker->daemon('default', 'queue', $workerOptions);

        $this->events->assertDispatchedOnce(WorkerIdle::class);
        $this->events->assertDispatched(WorkerIdle::class, function (WorkerIdle $event) use ($workerOptions): bool {
            return $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->workerOptions === $workerOptions;
        });
    }

    public function testWorkerStoppingIsDispatched(): void
    {
        $workerOptions = new WorkerOptions;
        $workerOptions->stopWhenEmpty = true;

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob,
            $secondJob = new WorkerFakeJob,
        ]]);

        $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertTrue($secondJob->fired);

        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event) use ($workerOptions): bool {
            return $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->status === 0
                && $event->workerOptions === $workerOptions
                && $event->reason === WorkerStopReason::QueueEmpty
                && $event->jobsProcessed === 2
                && $event->lastJobProcessedAt !== null
                && $event->memoryUsage > 0
                && ! $event->terminatesImmediately;
        });
    }

    #[DataProvider('lostDatabaseConnections')]
    public function testWorkerStopsWithLostConnectionReason(Throwable $failure, bool $reportingThrows = false): void
    {
        if ($reportingThrows) {
            $this->captureErrorLog();
            $this->exceptionHandler = Double::for(ExceptionHandlerContract::class)->strict();
            $this->exceptionHandler->allows('shouldStopRetries')->returns(false);
            $this->exceptionHandler->expects('report')->with(Argument::same($failure))->throws(new RuntimeException('Reporting failed.'));
        }
        $workerOptions = new WorkerOptions(stopWhenEmpty: true);
        $worker = $this->getWorker('default', ['queue' => [
            $job = new WorkerFakeJob(static fn (): never => throw $failure),
        ]]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($job->fired);
        $this->assertTrue($worker->lostConnection);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event) use ($workerOptions): bool {
            return $event->status === 0
                && $event->workerOptions === $workerOptions
                && $event->reason === WorkerStopReason::LostConnection;
        });
    }

    /**
     * @return iterable<string, array{0: Throwable, 1?: bool}>
     */
    public static function lostDatabaseConnections(): iterable
    {
        yield 'query' => [self::queryException('select 1', [], 'server has gone away')];
        yield 'query with failing reporter' => [self::queryException('select 1', [], 'server has gone away'), true];
        yield 'no reconnector' => [new LostConnectionException('Lost connection and no reconnector available.')];
        yield 'wrapped by the job' => [new RuntimeException('The import failed.', previous: self::queryException('select 1', [], 'server has gone away'))];
        yield 'wrapped driver failure' => [new QueryException('test', 'select 1', [], new RuntimeException('The driver failed.', previous: new PDOException('server has gone away')))];
        yield 'mysqlnd warning' => [new QueryException('test', 'select 1', [], new ErrorException('Error while sending QUERY packet. PID=1234', 0, E_WARNING))];
    }

    #[DataProvider('failuresForBoundDetector')]
    public function testWorkerUsesTheBoundDetectorOnlyForDatabaseFailures(Throwable $failure, bool $shouldStop): void
    {
        $this->container->instance(LostConnectionDetector::class, new class implements LostConnectionDetector {
            public function causedByLostConnection(Throwable $e): bool
            {
                return $e->getMessage() === 'the proxy closed the session';
            }
        });
        $worker = $this->getWorker('default', ['queue' => [
            new WorkerFakeJob(static fn (): never => throw $failure),
            $next = new WorkerFakeJob,
        ]]);

        $worker->daemon('default', 'queue', new WorkerOptions(stopWhenEmpty: true));

        $this->assertSame($shouldStop, $worker->lostConnection);
        $this->assertSame(! $shouldStop, $next->fired);
    }

    /**
     * Provide failures whose messages an application detector recognizes.
     *
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function failuresForBoundDetector(): iterable
    {
        yield 'PDO driver' => [new QueryException('test', 'select 1', [], new PDOException('the proxy closed the session')), true];
        yield 'custom driver' => [new QueryException('test', 'select 1', [], new RuntimeException('the proxy closed the session')), true];
        yield 'unrelated transport' => [new RuntimeException('the proxy closed the session'), false];
    }

    #[DataProvider('failuresThatOnlyReadLikeALostConnection')]
    public function testWorkerKeepsRunningAfterAFailureThatOnlyReadsLikeALostConnection(Throwable $failure): void
    {
        $workerOptions = new WorkerOptions(stopWhenEmpty: true);
        $worker = $this->getWorker('default', ['queue' => [
            $failing = new WorkerFakeJob(static fn (): never => throw $failure),
            $next = new WorkerFakeJob,
        ]]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($failing->fired);
        $this->assertTrue($next->fired);
        $this->assertFalse($worker->lostConnection);
        $this->exceptionHandler->assertReported(fn (QueryException $reported): bool => $reported === $failure);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(
            WorkerStopping::class,
            static fn (WorkerStopping $event): bool => $event->reason === WorkerStopReason::QueueEmpty
        );
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failuresThatOnlyReadLikeALostConnection(): iterable
    {
        yield 'listener transport failure' => [new QueryException('test', 'select 1', [], new RuntimeException('Redis server went away'))];
        yield 'listener filesystem warning' => [new QueryException('test', 'select 1', [], new ErrorException('fopen(missing): Failed to open stream: No such file or directory', 0, E_WARNING))];
        yield 'query binding' => [self::queryException('insert into logs (message) values (?)', ['Connection reset by peer'], 'SQLSTATE[23505]: Unique violation')];
        yield 'nested query binding' => [new QueryException('test', 'select 1', [], self::queryException('insert into logs (message) values (?)', ['Connection reset by peer'], 'SQLSTATE[23505]: Unique violation'))];
    }

    public function testAPopFailureThatOnlyReadsLikeALostConnectionDoesNotStopTheWorker(): void
    {
        $worker = new InsomniacWorker(
            new WorkerFakeManager('default', new BrokenQueueConnection('default', new RuntimeException('Redis server went away'))),
            $this->events,
            $this->exceptionHandler,
            static fn (): bool => false,
            $this->cache,
        );

        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertFalse($worker->lostConnection);
    }

    public function testWorkerDoesNotStopOnLostConnectionWhenDisabled(): void
    {
        $workerOptions = new WorkerOptions(stopWhenEmpty: true);
        $worker = $this->getWorker('default', ['queue' => [
            $job = new WorkerFakeJob(static fn (): never => throw self::queryException('select 1', [], 'server has gone away')),
        ]]);

        Worker::$stopOnLostConnection = false;

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($job->fired);
        $this->assertFalse($worker->lostConnection);
        $this->events->assertDispatchedOnce(WorkerStopping::class);
        $this->events->assertDispatched(WorkerStopping::class, function (WorkerStopping $event) use ($workerOptions): bool {
            return $event->status === Worker::EXIT_SUCCESS
                && $event->workerOptions === $workerOptions
                && $event->reason === WorkerStopReason::QueueEmpty;
        });
    }

    public function testWorkerInterruptionSignalDispatchesEventAndNotifiesRunningJobs(): void
    {
        $workerOptions = new WorkerOptions;
        $interruptible = new class implements Interruptible {
            public array $signals = [];

            public function interrupted(int $signal): void
            {
                $this->signals[] = $signal;
            }
        };

        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($interruptible);

        $job = new WorkerFakeJob;
        $job->resolvedJob = $handler;

        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest($job, $workerOptions);
        $worker->handleInterruptionSignalForTest(SIGTERM, 'default', 'queue', $workerOptions);

        $this->assertTrue($worker->shouldQuit);
        $this->assertSame([], $interruptible->signals);
        $this->events->assertNotDispatched(WorkerInterrupted::class);

        $worker->drainPendingSignalsForTest();

        $this->assertSame([SIGTERM], $interruptible->signals);
        $this->events->assertDispatchedOnce(WorkerInterrupted::class);
        $this->events->assertDispatched(WorkerInterrupted::class, function (WorkerInterrupted $event) use ($workerOptions): bool {
            return $event->signal === SIGTERM
                && $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->workerOptions === $workerOptions;
        });
        $this->events->assertDispatchedOnce(JobInterrupted::class);
        $this->events->assertDispatched(
            JobInterrupted::class,
            static fn (JobInterrupted $event): bool => $event->connectionName === ''
                && $event->job === $job
                && $event->signal === SIGTERM
        );
    }

    public function testGracefulShutdownDrainsInterruptionBeforeWaitingForRunningJob(): void
    {
        $this->spyEvents();
        $order = new ArrayObject;
        $releaseJob = new Channel(1);
        $options = new WorkerOptions(maxJobs: 1);
        $worker = null;
        $interruptible = new class($releaseJob, $order) implements Interruptible {
            public function __construct(
                protected Channel $releaseJob,
                protected ArrayObject $order,
            ) {
            }

            public function interrupted(int $signal): void
            {
                $this->order[] = 'job-interrupted';
                $this->releaseJob->push(true);
            }
        };
        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($interruptible);
        $job = new WorkerFakeJob(function () use (&$worker, $options, $releaseJob): void {
            $worker->handleInterruptionSignalForTest(SIGTERM, 'default', 'queue', $options);
            $releaseJob->pop();
        });
        $job->connectionName = 'default';
        $job->queue = 'queue';
        $job->resolvedJob = $handler;
        $worker = $this->getWorker('default', ['queue' => [$job]]);

        $failure = new RuntimeException('Shutdown listener failed');
        $this->events->allows('dispatch')->resolves(
            function (object $event) use ($order, $failure): void {
                if ($event instanceof WorkerInterrupted) {
                    $order[] = 'worker-interrupted';

                    throw $failure;
                }
                if ($event instanceof JobInterrupted) {
                    $order[] = 'job-event';
                } elseif ($event instanceof WorkerStopping) {
                    $order[] = 'worker-stopping';
                }
            },
        );

        try {
            $this->assertSame(Worker::EXIT_SUCCESS, $worker->daemon('default', 'queue', $options));
            $this->assertTrue($job->fired);
            $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $failure);
            $this->assertSame([
                'worker-interrupted',
                'job-interrupted',
                'job-event',
                'worker-stopping',
            ], $order->getArrayCopy());
        } finally {
            $releaseJob->close();
        }
    }

    public function testSignalAndStopEventsAreNotDispatchedWithoutListeners(): void
    {
        $this->spyEvents();
        $this->events->allows('hasListeners')->returns(false);
        $workerOptions = new WorkerOptions;
        $worker = $this->getWorker('default', ['queue' => []]);

        $worker->handlePauseSignalForTest('default', 'queue', $workerOptions);
        $worker->handleResumeSignalForTest('default', 'queue', $workerOptions);
        $worker->handleInterruptionSignalForTest(SIGTERM, 'default', 'queue', $workerOptions);
        $worker->drainPendingSignalsForTest();
        $status = $worker->stop('default', 'queue', 7, $workerOptions, WorkerStopReason::QueueEmpty);

        $this->assertSame(7, $status);
        $this->assertFalse($worker->paused);
        $this->assertTrue($worker->shouldQuit);
        $this->events->received('hasListeners')->with(WorkerPausing::class)->times(1);
        $this->events->received('hasListeners')->with(WorkerResuming::class)->times(1);
        $this->events->received('hasListeners')->with(WorkerInterrupted::class)->times(1);
        $this->events->received('hasListeners')->with(WorkerStopping::class)->times(1);
        $this->events->received('dispatch')->never();
    }

    public function testInterruptibleJobIsNotifiedOnSignal(): void
    {
        $workerOptions = new WorkerOptions;
        $failure = new RuntimeException('Could not save progress');
        $throwing = Double::for(Interruptible::class)->strict();
        $throwing->expects('interrupted')->with(SIGINT)->throws($failure);
        $firstInterruptible = new WorkerInterruptibleJob;
        $secondInterruptible = new WorkerInterruptibleJob;

        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest($this->workerJobWithRunningCommand($throwing), $workerOptions);
        $worker->registerCoroutineJobForTest($this->workerJobWithRunningCommand($firstInterruptible), $workerOptions);
        $worker->registerCoroutineJobForTest($this->workerJobWithRunningCommand($secondInterruptible), $workerOptions);

        $worker->notifyJobsOfSignalForTest(SIGINT);

        $this->exceptionHandler->assertReported(static fn (RuntimeException $exception): bool => $exception === $failure);
        $this->assertSame([SIGINT], $firstInterruptible->signals);
        $this->assertSame([SIGINT], $secondInterruptible->signals);
        $this->events->assertDispatchedTimes(JobInterrupted::class, 2);
    }

    public function testJobInterruptedEventIsDispatchedForInterruptibleJobs(): void
    {
        $job = $this->workerJobWithRunningCommand(new WorkerInterruptibleJob);
        $job->connectionName = 'default';
        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest($job, new WorkerOptions);

        $worker->notifyJobsOfSignalForTest(SIGTERM);

        $this->events->assertDispatchedOnce(JobInterrupted::class);
        $this->events->assertDispatched(JobInterrupted::class, function (JobInterrupted $event) use ($job): bool {
            return $event->connectionName === 'default'
                && $event->job === $job
                && $event->signal === SIGTERM;
        });
    }

    public function testInterruptibleJobIsNotifiedWhenTheJobTimesOut(): void
    {
        $interruptible = new WorkerInterruptibleJob;

        $worker = $this->getWorker('default', ['queue' => []]);
        $this->timeOutJob($worker, $this->workerJobWithRunningCommand($interruptible));

        $this->assertSame([SIGALRM], $interruptible->signals);
    }

    public function testTimeoutIsStillHandledWhenNotifyingTheJobFails(): void
    {
        $exception = new Exception('Failed to interrupt.');
        $interruptible = new class($exception) implements Interruptible {
            /**
             * Create a new interruptible job instance.
             */
            public function __construct(
                protected Exception $exception,
            ) {
            }

            /**
             * Handle the job being interrupted by the given signal.
             */
            public function interrupted(int $signal): void
            {
                throw $this->exception;
            }
        };

        $worker = $this->getWorker('default', ['queue' => []]);
        $this->timeOutJob($worker, $this->workerJobWithRunningCommand($interruptible));

        $this->exceptionHandler->assertReportedCount(1);
        $this->exceptionHandler->assertReported(fn (Exception $reported): bool => $reported === $exception);

        $this->events->assertDispatchedOnce(JobTimedOut::class);
    }

    public function testJobInterruptedEventIsSkippedWithoutListenersButTheJobIsStillNotified(): void
    {
        $this->spyEvents();
        $this->events->allows('hasListeners')->returns(false);
        $interruptible = new WorkerInterruptibleJob;
        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest(
            $this->workerJobWithRunningCommand($interruptible),
            new WorkerOptions,
        );

        $worker->notifyJobsOfSignalForTest(SIGINT);

        $this->assertSame([SIGINT], $interruptible->signals);
        $this->events->received('hasListeners')->with(JobInterrupted::class)->times(1);
        $this->events->received('dispatch')->never();
    }

    public function testNotifyJobsOfSignalIgnoresNonInterruptibleCommandsAndOtherHandlers(): void
    {
        $workerOptions = new WorkerOptions;
        $nonInterruptible = new WorkerNonInterruptibleJob;

        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest($this->workerJobWithRunningCommand($nonInterruptible), $workerOptions);

        $otherHandlerJob = new WorkerFakeJob;
        $otherHandlerJob->resolvedJob = new class {
        };
        $worker->registerCoroutineJobForTest($otherHandlerJob, $workerOptions);

        $worker->notifyJobsOfSignalForTest(SIGQUIT);

        $this->assertSame([], $nonInterruptible->signals);
    }

    public function testNotifyJobsOfSignalIgnoresJobsWithoutResolvedHandlers(): void
    {
        $workerOptions = new WorkerOptions;
        $interruptible = new WorkerInterruptibleJob;

        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->registerCoroutineJobForTest(new WorkerContractOnlyJob, $workerOptions);
        $worker->registerCoroutineJobForTest($this->workerJobWithRunningCommand($interruptible), $workerOptions);

        $worker->notifyJobsOfSignalForTest(SIGQUIT);

        $this->assertSame([SIGQUIT], $interruptible->signals);
    }

    public function testWorkerPauseAndResumeSignalEventsCarryWorkerContext(): void
    {
        $workerOptions = new WorkerOptions;
        $worker = $this->getWorker('default', ['queue' => []]);

        $worker->handlePauseSignalForTest('default', 'queue', $workerOptions);
        $this->assertTrue($worker->paused);

        $worker->handleResumeSignalForTest('default', 'queue', $workerOptions);
        $this->assertFalse($worker->paused);

        $this->events->assertNotDispatched(WorkerPausing::class);
        $this->events->assertNotDispatched(WorkerResuming::class);

        $worker->drainPendingSignalsForTest();

        $this->events->assertDispatchedOnce(WorkerPausing::class);
        $this->events->assertDispatched(WorkerPausing::class, function (WorkerPausing $event) use ($workerOptions): bool {
            return $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->workerOptions === $workerOptions;
        });
        $this->events->assertDispatchedOnce(WorkerResuming::class);
        $this->events->assertDispatched(WorkerResuming::class, function (WorkerResuming $event) use ($workerOptions): bool {
            return $event->connectionName === 'default'
                && $event->queue === 'queue'
                && $event->workerOptions === $workerOptions;
        });
    }

    public function testJobReleasedEvent(): void
    {
        $e = new RuntimeException;

        $job = new WorkerFakeJob(function () use ($e) {
            throw $e;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->events->assertDispatchedOnce(JobReleasedAfterException::class);
        $this->events->assertDispatched(JobReleasedAfterException::class, function (JobReleasedAfterException $event) use ($job, $e): bool {
            return $event->connectionName === 'default'
                && $event->job === $job
                && $event->backoff === 10
                && $event->exception === $e;
        });
    }

    public function testFailureLifecycleEventsAreNotDispatchedWithoutListeners(): void
    {
        $this->spyEvents();
        $this->events->allows('hasListeners')->returns(false);
        $exception = new RuntimeException;
        $job = new WorkerFakeJob(static function () use ($exception): never {
            throw $exception;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->assertTrue($job->released);
        $this->assertSame(10, $job->releaseAfter);
        $this->events->received('hasListeners')->with(JobExceptionOccurred::class)->times(1);
        $this->events->received('hasListeners')->with(JobReleasedAfterException::class)->times(1);
        $this->events->received('hasListeners')->with(JobAttempted::class)->times(1);
        $this->events->received('dispatch')->never();
    }

    public function testProcessEntersJobContextBeforeJobProcessingRestoresAfterJobAttemptedAndPropagatesRestorerFailure(): void
    {
        $events = new EventsDispatcher;
        $order = [];
        $events->listen(JobProcessing::class, static function () use (&$order): void {
            $order[] = 'processing';
        });
        $events->listen(JobAttempted::class, static function () use (&$order): void {
            $order[] = 'attempted';
        });

        $restorerFailure = null;
        BaseQueue::establishJobContextUsing(static function () use (&$order, &$restorerFailure): Closure {
            $order[] = 'enter';

            return static function () use (&$order, &$restorerFailure): void {
                $order[] = 'restore';

                if ($restorerFailure !== null) {
                    throw $restorerFailure;
                }
            };
        });

        $worker = new Worker(
            new WorkerFakeManager('default', new WorkerFakeConnection('default', [])),
            $events,
            $this->exceptionHandler,
            static fn (): bool => false,
            $this->cache,
        );

        $job = new WorkerFakeJob(static function () use (&$order): void {
            $order[] = 'fire';
        });
        $worker->process('default', $job, new WorkerOptions);

        $this->assertSame(['enter', 'processing', 'fire', 'attempted', 'restore'], $order);

        $order = [];
        $restorerFailure = new RuntimeException('Restorer failed.');

        try {
            $worker->process('default', new WorkerFakeJob(static function () use (&$order): void {
                $order[] = 'fire';
            }), new WorkerOptions);
            $this->fail('Expected the sole restorer failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($restorerFailure, $exception);
        }

        $this->assertSame(['enter', 'processing', 'fire', 'attempted', 'restore'], $order);
    }

    public function testEstablishesAndRestoresJobContextInnermostFirstIncludingPartialSetup(): void
    {
        $events = [];
        $setupFailure = new RuntimeException('Fourth hook failed.');

        BaseQueue::establishJobContextUsing(static function () use (&$events) {
            $events[] = 'enter:1';

            return static function () use (&$events): void {
                $events[] = 'exit:1';
            };
        });
        BaseQueue::establishJobContextUsing(static function () use (&$events): null {
            $events[] = 'enter:2-no-restorer';

            return null;
        });
        BaseQueue::establishJobContextUsing(static function () use (&$events) {
            $events[] = 'enter:3';

            return static function () use (&$events): void {
                $events[] = 'exit:3';
            };
        });
        BaseQueue::establishJobContextUsing(static function () use (&$events, $setupFailure): never {
            $events[] = 'enter:4-throws';

            throw $setupFailure;
        });

        $job = Double::for(Job::class)->strict();
        $restorers = [];
        $primary = null;

        try {
            BaseQueue::establishJobContext($job, $restorers);
            $this->fail('Expected fourth hook to throw.');
        } catch (RuntimeException $exception) {
            $primary = $exception;
        } finally {
            $cleanupFailure = BaseQueue::restoreJobContext($restorers, $primary, static function (): void {
                throw new RuntimeException('Should not report when cleanup succeeds.');
            });
            $this->assertNull($cleanupFailure);
        }

        $this->assertSame($setupFailure, $primary);
        $this->assertSame([
            'enter:1',
            'enter:2-no-restorer',
            'enter:3',
            'enter:4-throws',
            'exit:3',
            'exit:1',
        ], $events);
    }

    public function testRestoreJobContextFailureAndCancellationPrecedence(): void
    {
        $primary = new RuntimeException('Primary failure.');
        $cleanupOne = new RuntimeException('Cleanup 1 failed.');
        $cleanupTwo = new RuntimeException('Cleanup 2 failed.');
        $reported = [];
        $report = static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        };

        $restorers = [
            static fn (): never => throw $cleanupOne,
            static fn (): never => throw $cleanupTwo,
        ];
        $this->assertNull(BaseQueue::restoreJobContext($restorers, $primary, $report));
        $this->assertSame([$cleanupTwo, $cleanupOne], $reported);

        $reported = [];
        $returned = BaseQueue::restoreJobContext($restorers, null, $report);
        $this->assertSame($cleanupTwo, $returned);
        $this->assertSame([$cleanupOne], $reported);

        $reported = [];
        $cancellation = new CanceledException('Canceled during cleanup.');
        $returned = BaseQueue::restoreJobContext([
            static fn (): never => throw $cancellation,
        ], $primary, $report);
        $this->assertSame($cancellation, $returned);
        $this->assertSame([$primary], $reported);

        $reported = [];
        $primaryCancellation = new CanceledException('Primary cancellation.');
        $secondaryCancellation = new CanceledException('Secondary cancellation.');
        $returned = BaseQueue::restoreJobContext([
            static fn (): never => throw $secondaryCancellation,
        ], $primaryCancellation, $report);
        $this->assertNull($returned);
        $this->assertSame([], $reported);

        $outerRestored = false;
        $reportingCancellation = new CanceledException('Reporter canceled.');
        $caught = null;

        try {
            BaseQueue::restoreJobContext([
                static function () use (&$outerRestored): void {
                    $outerRestored = true;
                },
                static fn (): never => throw $cleanupTwo,
            ], $primary, static function (Throwable $exception) use ($cleanupTwo, $reportingCancellation): never {
                if ($exception !== $cleanupTwo) {
                    throw new RuntimeException('Unexpected reported exception.');
                }

                throw $reportingCancellation;
            });
            $this->fail('Expected reporter cancellation to propagate after unwinding.');
        } catch (CanceledException $exception) {
            $caught = $exception;
        }

        $this->assertTrue($outerRestored);
        $this->assertSame($reportingCancellation, $caught);
    }

    /**
     * Helpers...
     * @param mixed $connectionName
     * @param mixed $jobs
     */
    private function getWorker(
        $connectionName = 'default',
        $jobs = [],
        ?callable $isInMaintenanceMode = null,
        ?Timer $timer = null,
        ?CacheContract $cache = null,
    ): InsomniacWorker {
        return new InsomniacWorker(
            ...$this->workerDependencies($connectionName, $jobs, $isInMaintenanceMode, $timer, $cache)
        );
    }

    private function workerDependencies(
        $connectionName = 'default',
        $jobs = [],
        ?callable $isInMaintenanceMode = null,
        ?Timer $timer = null,
        ?CacheContract $cache = null,
    ): array {
        return [
            new WorkerFakeManager($connectionName, new WorkerFakeConnection($connectionName, $jobs)),
            $this->events,
            $this->exceptionHandler,
            $isInMaintenanceMode ?? static fn (): bool => false,
            $cache ? CoordinationCache::using($cache) : $this->cache,
            $timer,
        ];
    }

    /**
     * Capture fallback diagnostics until this test's coroutine is cleaned up.
     */
    private function captureErrorLog(): string
    {
        $this->errorLogDirectory = ParallelTesting::tempDir('QueueWorkerTest');
        (new Filesystem)->deleteDirectory($this->errorLogDirectory);
        mkdir($this->errorLogDirectory, 0777, true);
        $path = $this->errorLogDirectory . '/php-error.log';
        $this->previousErrorLog = ini_set('error_log', $path);

        return $path;
    }

    /**
     * Replace the event fake with a spy for tests that intercept dispatcher calls.
     */
    private function spyEvents(): void
    {
        $this->events = Double::for(EventDispatcher::class)->strict();
        $this->events->allows('hasListeners')->returns(true);
    }

    /**
     * Create the query exception a connection throws for a driver error.
     */
    private static function queryException(string $sql, array $bindings, string $driverMessage): QueryException
    {
        return new QueryException('default', $sql, $bindings, new PDOException($driverMessage));
    }

    private function workerOptions(array $overrides = [])
    {
        $options = new WorkerOptions;

        foreach ($overrides as $key => $value) {
            $options->{$key} = $value;
        }

        return $options;
    }

    /**
     * Register the job as running and handle it as timed out.
     */
    private function timeOutJob(InsomniacWorker $worker, Job $job): void
    {
        $options = $this->workerOptions();
        $worker->currentTime = 100;
        $jobId = $this->registerRunningJob($worker, $job, $options);
        $worker->currentTime = $worker->runningJobExpiryForTest($jobId);

        $worker->terminateTimeoutJobsForTest($options);
    }

    /**
     * Register a bounded child so timeout tests interrupt a job, not the test itself.
     */
    private function registerRunningJob(InsomniacWorker $worker, Job $job, WorkerOptions $options): string
    {
        $gate = new Channel(1);
        $jobId = null;
        $coroutineId = Coroutine::create(static function () use ($worker, $job, $options, $gate, &$jobId): void {
            $jobId = $worker->registerCoroutineJobForTest($job, $options);

            try {
                $gate->pop(5);
            } catch (CanceledException) {
                // The test controls the monitor and inspects its outcome separately.
            }
        });
        $this->registeredJobs[] = [$gate, $coroutineId];

        return $jobId;
    }

    private function workerJobWithRunningCommand(object $command): WorkerFakeJob
    {
        $handler = Double::for(CallQueuedHandler::class)->strict();
        $handler->expects('getRunningCommand')->returns($command);

        $job = new WorkerFakeJob;
        $job->resolvedJob = $handler;

        return $job;
    }

    /**
     * Arm exact cancellation of the current coroutine at a controlled channel handoff.
     */
    private function armCurrentCoroutineCancellation(): Channel
    {
        $gate = new Channel(1);
        $coroutineId = EngineCoroutine::id();

        EngineCoroutine::create(static function () use ($coroutineId, $gate): void {
            $gate->pop();
            EngineCoroutine::cancelById($coroutineId, throwException: true);
        });

        return $gate;
    }
}

/**
 * Fakes.
 */
class InsomniacWorker extends Worker
{
    public int|float|null $sleptFor = null;

    public bool $stopOnMemoryExceeded = false;

    public ?float $currentTime = null;

    public function sleep(float|int $seconds): void
    {
        $this->sleptFor = $seconds;

        if ($this->currentTime !== null) {
            $this->currentTime += $seconds;
        }

        parent::sleep(0);
    }

    public function stop(
        string $connectionName,
        string $queue,
        int $status = 0,
        ?WorkerOptions $options = null,
        ?WorkerStopReason $reason = null,
    ): int {
        return parent::stop($connectionName, $queue, $status, $options, $reason);
    }

    public function daemonShouldRun(WorkerOptions $options, string $connectionName, string $queue): bool
    {
        return ! ($this->isDownForMaintenance)();
    }

    public function memoryExceeded(float|string $memoryLimit): bool
    {
        return $this->stopOnMemoryExceeded;
    }

    public function handleInterruptionSignalForTest(int $signal, string $connectionName, string $queue, WorkerOptions $options): void
    {
        parent::handleInterruptionSignal($signal, $connectionName, $queue, $options);
    }

    public function handlePauseSignalForTest(string $connectionName, string $queue, WorkerOptions $options): void
    {
        parent::handlePauseSignal($connectionName, $queue, $options);
    }

    public function handleResumeSignalForTest(string $connectionName, string $queue, WorkerOptions $options): void
    {
        parent::handleResumeSignal($connectionName, $queue, $options);
    }

    public function notifyJobsOfSignalForTest(int $signal): void
    {
        parent::notifyJobsOfSignal($signal);
    }

    public function drainPendingSignalsForTest(): void
    {
        parent::drainPendingSignals(new Waiter(-1));
    }

    public function registerCoroutineJobForTest(Job $job, WorkerOptions $options): string
    {
        return parent::registerCoroutineJob($job, $options);
    }

    public function createPopWaiterForTest(): Waiter
    {
        return parent::createPopWaiter();
    }

    public function runningJobExpiryForTest(string $jobId): ?float
    {
        return $this->runningJobs[$jobId]['expires_at'];
    }

    public function runningJobsForTest(): array
    {
        return $this->runningJobs;
    }

    public function terminateTimeoutJobsForTest(WorkerOptions $options): void
    {
        parent::terminateTimeoutJobs($options);
    }

    public function hasTimeoutJobsForTest(): bool
    {
        return parent::hasTimeoutJobs();
    }

    public function stopIfNecessaryForTest(
        WorkerOptions $options,
        float|int $startTime,
        bool $hasRunningJobs,
    ): ?array {
        return parent::stopIfNecessary(
            $options,
            lastRestart: null,
            startTime: $startTime,
            jobsAdmitted: 0,
            hasRunningJobs: $hasRunningJobs,
        );
    }

    public function markJobAsFailedIfWillExceedMaxExceptionsForTest(Job $job, Throwable $exception): void
    {
        parent::markJobAsFailedIfWillExceedMaxExceptions('default', $job, $exception);
    }

    protected function supportsAsyncSignals(): bool
    {
        return false;
    }

    protected function currentTime(): float
    {
        return $this->currentTime ?? parent::currentTime();
    }
}

class PauseBoundaryWorker extends Worker
{
    public ?int $preflightCoroutineId = null;

    public ?int $pauseCoroutineId = null;

    public array $contextValues = [];

    protected function daemonShouldRun(WorkerOptions $options, string $connectionName, string $queue): bool
    {
        $this->preflightCoroutineId = EngineCoroutine::id();
        $this->contextValues[] = CoroutineContext::get('queue.worker.test');

        return false;
    }

    protected function pauseWorker(
        WorkerOptions $options,
        ?int $lastRestart,
        float|int $startTime,
        int $jobsAdmitted,
    ): ?array {
        $this->pauseCoroutineId = EngineCoroutine::id();
        $this->contextValues[] = CoroutineContext::get('queue.worker.test');

        throw new LoopBreakerException;
    }

    protected function supportsAsyncSignals(): bool
    {
        return false;
    }
}

class StopBoundaryWorker extends InsomniacWorker
{
    public ?int $stopCheckCoroutineId = null;

    public mixed $stopCheckContextValue = null;

    protected function stopIfNecessary(
        WorkerOptions $options,
        ?int $lastRestart,
        float|int $startTime,
        int $jobsAdmitted,
        mixed $job = null,
        bool $checkQueueEmpty = true,
        bool $hasRunningJobs = false,
    ): ?array {
        $this->stopCheckCoroutineId = EngineCoroutine::id();
        $this->stopCheckContextValue = CoroutineContext::get('queue.worker.test');

        return parent::stopIfNecessary(
            $options,
            $lastRestart,
            $startTime,
            $jobsAdmitted,
            $job,
            $checkQueueEmpty,
            $hasRunningJobs,
        );
    }
}

class ShutdownCancellationWorker extends InsomniacWorker
{
    public ?Channel $cancelOwnerBeforeShutdownWait = null;

    protected function waitForRunningJobs(WaitConcurrent $concurrent): void
    {
        $this->cancelOwnerBeforeShutdownWait?->push(true);

        parent::waitForRunningJobs($concurrent);
    }
}

class MonitorFailureWorker extends InsomniacWorker
{
    public int $scanCount = 0;

    public function startMonitorForTest(
        WorkerOptions $options,
        string $connectionName = 'default',
        string $queue = 'queue',
    ): void {
        $this->monitorTimeoutJobs($options, $connectionName, $queue);
    }

    protected function terminateTimeoutJobs(WorkerOptions $options): void
    {
        if (++$this->scanCount === 1) {
            throw new RuntimeException('timeout scan failed');
        }
    }
}

class KillTestWorker extends InsomniacWorker
{
    public function startMonitorForTest(
        WorkerOptions $options,
        string $connectionName = 'default',
        string $queue = 'queue',
    ): void {
        $this->monitorTimeoutJobs($options, $connectionName, $queue);
    }

    protected function terminateProcess(int $status): never
    {
        throw new WorkerKilledException($status);
    }
}

class WorkerKilledException extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('Worker process terminated.');
    }
}

class LoopAwareWorker extends Worker
{
    public function daemonShouldRunForTest(WorkerOptions $options, string $connectionName, string $queue): bool
    {
        return parent::daemonShouldRun($options, $connectionName, $queue);
    }

    protected function supportsAsyncSignals(): bool
    {
        return false;
    }
}

class QueueWorkerTimer extends Timer
{
    /** @var float[] */
    public array $timeouts = [];

    /** @var array<int, callable> */
    public array $callbacks = [];

    /** @var int[] */
    public array $registered = [];

    /** @var int[] */
    public array $cleared = [];

    public function tick(
        float $timeout,
        callable $closure,
        string $identifier = Constants::WORKER_EXIT,
    ): int {
        $id = count($this->registered) + 1;
        $this->registered[] = $id;
        $this->timeouts[] = $timeout;
        $this->callbacks[$id] = $closure;

        return $id;
    }

    public function clear(int $id): void
    {
        $this->cleared[] = $id;
        unset($this->callbacks[$id]);
    }

    public function fire(int $id): void
    {
        ($this->callbacks[$id])();
    }
}

class WorkerFakeManager extends QueueManager
{
    public array $connections = [];

    public function __construct($name, $connection)
    {
        $this->connections[$name] = $connection;
    }

    public function getPausedQueues(array $queues, UnitEnum|string|null $connection = null): array
    {
        return [];
    }

    public function connection(UnitEnum|string|null $name = null): Queue
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        return $this->connections[$name];
    }
}

trait HasQueue
{
    public function size(UnitEnum|string|null $queue = null): int
    {
        return count($this->jobs[$this->normalizeQueue($queue)]);
    }

    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        return count($this->jobs[$this->normalizeQueue($queue)]);
    }

    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        return 0;
    }

    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        return 0;
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return 0;
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return 0;
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return 0;
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        return null;
    }

    /**
     * Get the pending jobs for the given queue.
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get the delayed jobs for the given queue.
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get the reserved jobs for the given queue.
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return new Collection;
    }

    /**
     * Get all pending jobs across every queue.
     */
    public function allPendingJobs(): Collection
    {
        return new Collection;
    }

    /**
     * Get all delayed jobs across every queue.
     */
    public function allDelayedJobs(): Collection
    {
        return new Collection;
    }

    /**
     * Get all reserved jobs across every queue.
     */
    public function allReservedJobs(): Collection
    {
        return new Collection;
    }

    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $this->jobs[$this->normalizeQueue($queue)][] = $job;

        return null;
    }

    public function pushOn(UnitEnum|string|null $queue, object|string $job, mixed $data = ''): mixed
    {
        return $this->push($job, $data, $queue);
    }

    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        return null;
    }

    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return null;
    }

    public function laterOn(UnitEnum|string|null $queue, DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = ''): mixed
    {
        return null;
    }

    public function bulk(array $jobs, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return null;
    }

    public function setConnectionName(string $name): static
    {
        return $this;
    }

    /**
     * Normalize an enum queue name.
     */
    private function normalizeQueue(UnitEnum|string|null $queue): ?string
    {
        return $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
    }
}

class WorkerFakeConnection implements Queue
{
    use HasQueue;

    public string $connectionName;

    public array $jobs = [];

    public function __construct($connectionName, $jobs)
    {
        $this->connectionName = $connectionName;
        $this->jobs = $jobs;
    }

    public function pop(UnitEnum|string|null $queue = null): ?Job
    {
        return array_shift($this->jobs[$this->normalizeQueue($queue)]);
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }
}

class WorkerFakeIndexAwareConnection extends WorkerFakeConnection implements IndexAwareQueue
{
    /** @var list<array{null|string|UnitEnum, int}> */
    public array $pops = [];

    public function pop(UnitEnum|string|null $queue = null, int $index = 0): ?Job
    {
        $this->pops[] = [$queue, $index];

        return parent::pop($queue);
    }
}

class BrokenQueueConnection implements Queue
{
    use HasQueue;

    public function __construct(
        public string $connectionName,
        public Throwable $exception,
    ) {
    }

    public function pop(UnitEnum|string|null $queue = null): ?Job
    {
        throw $this->exception;
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }
}

class ShouldntRetryExceptionHandler implements ExceptionHandlerContract
{
    /**
     * Report or log an exception.
     */
    public function report(Throwable $e, array $context = [], ?string $level = null): void
    {
    }

    /**
     * Determine if the exception should be reported.
     */
    public function shouldReport(Throwable $e): bool
    {
        return true;
    }

    /**
     * Render an exception into an HTTP response.
     */
    public function render(Request $request, Throwable $e): Response
    {
        return new Response;
    }

    /**
     * Render an exception to the console.
     */
    public function renderForConsole(OutputInterface $output, Throwable $e): void
    {
    }

    /**
     * Determine if a given exception is being reported.
     */
    public function isReporting(Throwable $e): bool
    {
        return true;
    }

    /**
     * Create the complete logging context for an exception.
     */
    public function contextForException(Throwable $e): array
    {
        return ['exception' => $e];
    }

    /**
     * Create the context for an exception.
     */
    public function buildContextForException(Throwable $e): array
    {
        return [];
    }

    /**
     * Register a callback to be called after an HTTP error response is rendered.
     */
    public function afterResponse(callable $callback): void
    {
    }

    /**
     * Determine if jobs should stop retrying for the given exception.
     */
    public function shouldStopRetries(Throwable $e): bool
    {
        return true;
    }
}

class WorkerLifecycleJob extends BaseJob
{
    private readonly string $payload;

    public ?Closure $onReleased = null;

    public int $attempt = 1;

    public function attempts(): int
    {
        return $this->attempt;
    }

    /**
     * Create a job using the real lifecycle callback implementation.
     */
    public function __construct(ContainerContract $container, protected Closure $callback, int $timeout = 0)
    {
        $this->container = $container;
        $this->connectionName = 'default';
        $this->queue = 'queue';
        $this->payload = json_encode([
            'uuid' => 'uuid',
            'job' => self::class . '@handle',
            'data' => [],
            'maxExceptions' => 3,
            'countCrashesAsExceptions' => true,
            'timeout' => $timeout,
        ], JSON_THROW_ON_ERROR);
    }

    public function getJobId(): string
    {
        return '';
    }

    public function getRawBody(): string
    {
        return $this->payload;
    }

    /**
     * Run the attempt body.
     */
    public function fire(): void
    {
        ($this->callback)($this);
    }

    /**
     * Simulate a backend handoff after the production release callbacks.
     */
    public function release(int $delay = 0): void
    {
        parent::release($delay);

        $this->onReleased?->__invoke();
    }

    /**
     * Finish the test handler's failure without resolving an application handler.
     */
    protected function failed(?Throwable $e): void
    {
    }
}

class WorkerFakeJob implements Job, JobLifecycleCallbacks
{
    protected array $beforeReleasingCallbacks = [];

    protected array $beforeFailingCallbacks = [];

    public $id = '';

    public $fired = false;

    public $callback;

    public $deleted = false;

    public $releaseAfter;

    public $released = false;

    public $maxTries;

    public ?int $maxExceptions = null;

    public $shouldFailOnTimeout = false;

    public $uuid = 'fake-uu-id';

    public $backoff;

    public $retryUntil = 0;

    public $attempts = 0;

    public $failedWith;

    public $failed = false;

    public $connectionName = '';

    public $queue = '';

    public $rawBody = '';

    public array $payload = [];

    public mixed $resolvedJob = null;

    public function __construct($callback = null)
    {
        $this->callback = $callback ?: function () {
        };
    }

    public function getJobId(): int|string|null
    {
        return $this->id;
    }

    public function fire(): void
    {
        $this->fired = true;
        $this->callback->__invoke($this);
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function maxTries(): ?int
    {
        return $this->maxTries;
    }

    public function maxExceptions(): ?int
    {
        return $this->maxExceptions;
    }

    public function shouldFailOnTimeout(): bool
    {
        return $this->shouldFailOnTimeout;
    }

    public function uuid(): string
    {
        return $this->uuid;
    }

    public function backoff(): array|int|string|null
    {
        return $this->backoff;
    }

    public function retryUntil(): int
    {
        return $this->retryUntil;
    }

    public function delete(): void
    {
        $this->deleted = true;
    }

    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    public function release($delay = 0): void
    {
        foreach ($this->beforeReleasingCallbacks as $callback) {
            $callback();
        }

        $this->released = true;

        $this->releaseAfter = $delay;
    }

    /**
     * Register a callback before release.
     */
    public function beforeReleasing(Closure $callback): static
    {
        $this->beforeReleasingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback before failure.
     */
    public function beforeFailing(Closure $callback): static
    {
        $this->beforeFailingCallbacks[] = $callback;

        return $this;
    }

    public function isReleased(): bool
    {
        return $this->released;
    }

    public function isDeletedOrReleased(): bool
    {
        return $this->deleted || $this->released;
    }

    public function hasLostReservation(): bool
    {
        return false;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function markAsFailed(): void
    {
        $this->failed = true;
    }

    public function fail($e = null): void
    {
        foreach ($this->beforeFailingCallbacks as $callback) {
            $callback();
        }

        $this->markAsFailed();

        $this->delete();

        $this->failedWith = $e;
    }

    public function hasFailed(): bool
    {
        return $this->failed;
    }

    public function getName(): string
    {
        return 'WorkerFakeJob';
    }

    public function resolveName(): string
    {
        return $this->getName();
    }

    public function resolveQueuedJobClass(): string
    {
        return $this->getName();
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    public function getQueue(): string
    {
        return $this->queue;
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }

    public function getResolvedJob(): mixed
    {
        return $this->resolvedJob;
    }

    public function timeout(): int
    {
        return time() + 60;
    }
}

class WorkerContractOnlyJob implements Job
{
    private bool $failed = false;

    public function uuid(): ?string
    {
        return null;
    }

    public function getJobId(): int|string|null
    {
        return null;
    }

    public function payload(): array
    {
        return [];
    }

    public function fire(): void
    {
    }

    public function release(int $delay = 0): void
    {
    }

    public function isReleased(): bool
    {
        return false;
    }

    public function delete(): void
    {
    }

    public function isDeleted(): bool
    {
        return false;
    }

    public function isDeletedOrReleased(): bool
    {
        return false;
    }

    public function hasLostReservation(): bool
    {
        return false;
    }

    public function attempts(): int
    {
        return 0;
    }

    public function hasFailed(): bool
    {
        return $this->failed;
    }

    public function markAsFailed(): void
    {
        $this->failed = true;
    }

    public function fail(?Throwable $e = null): void
    {
        $this->markAsFailed();
    }

    public function maxTries(): ?int
    {
        return null;
    }

    public function maxExceptions(): ?int
    {
        return null;
    }

    public function shouldFailOnTimeout(): bool
    {
        return false;
    }

    public function backoff(): array|int|string|null
    {
        return null;
    }

    public function timeout(): ?int
    {
        return null;
    }

    public function retryUntil(): ?int
    {
        return null;
    }

    public function getName(): string
    {
        return self::class;
    }

    public function resolveName(): string
    {
        return self::class;
    }

    public function resolveQueuedJobClass(): string
    {
        return self::class;
    }

    public function getConnectionName(): string
    {
        return '';
    }

    public function getQueue(): string
    {
        return '';
    }

    public function getRawBody(): string
    {
        return '';
    }
}

class WorkerInvalidPayloadJob extends WorkerFakeJob
{
    public function __construct(
        protected InvalidPayloadException $payloadException,
    ) {
        parent::__construct();
    }

    public function payload(): array
    {
        throw $this->payloadException;
    }
}

class WorkerInterruptibleJob implements Interruptible
{
    public array $signals = [];

    public function interrupted(int $signal): void
    {
        $this->signals[] = $signal;
    }
}

class WorkerNonInterruptibleJob
{
    public array $signals = [];

    public function interrupted(int $signal): void
    {
        $this->signals[] = $signal;
    }
}

class LoopBreakerException extends RuntimeException
{
}
