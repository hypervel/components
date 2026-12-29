<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use DateInterval;
use DateTimeInterface;
use Exception;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coordinator\Constants;
use Hyperf\Coordinator\CoordinatorManager;
use Hyperf\Coordinator\Timer;
use Hyperf\Coroutine\Coroutine;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Engine\Channel;
use Hypervel\Foundation\Exceptions\Contracts\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Foundation\Testing\Concerns\RunTestsInCoroutine;
use Hypervel\Queue\Contracts\Job;
use Hypervel\Queue\Contracts\Job as QueueJobContract;
use Hypervel\Queue\Contracts\Queue;
use Hypervel\Queue\Events\JobExceptionOccurred;
use Hypervel\Queue\Events\JobPopped;
use Hypervel\Queue\Events\JobPopping;
use Hypervel\Queue\Events\JobProcessed;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Events\JobTimedOut;
use Hypervel\Queue\Exceptions\MaxAttemptsExceededException;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Support\Carbon;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
class QueueWorkerTest extends TestCase
{
    use RunTestsInCoroutine;

    protected EventDispatcherInterface $events;

    protected ExceptionHandlerContract $exceptionHandler;

    protected ContainerInterface $container;

    protected function setUp(): void
    {
        $this->events = m::spy(EventDispatcherInterface::class);
        $this->exceptionHandler = m::spy(ExceptionHandlerContract::class);
        $this->container = new Container(
            new DefinitionSource([
                EventDispatcherInterface::class => fn () => $this->events,
                ExceptionHandlerContract::class => fn () => $this->exceptionHandler,
            ])
        );

        ApplicationContext::setContainer($this->container);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Carbon::setTestNow();
    }

    public function testJobCanBeFired()
    {
        $worker = $this->getWorker('default', ['queue' => [$job = new WorkerFakeJob()]]);
        $worker->runNextJob('default', 'queue', new WorkerOptions());
        $this->assertTrue($job->fired);
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobPopping::class))->once();
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobPopped::class))->once();
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessing::class))->once();
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessed::class))->once();
    }

    public function testWorkerCanMonitorTimeoutJobs()
    {
        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;

        $monitored = false;
        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob(),
        ]]);

        $status = $worker->daemon('default', 'queue', $workerOptions, function () use (&$monitored) {
            $monitored = true;
        });

        $this->assertTrue($monitored);

        $this->assertTrue($firstJob->fired);

        $this->assertSame(0, $status);

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessing::class))->once();
    }

    public function testWorkerCanWorkUntilQueueIsEmpty()
    {
        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob(),
            $secondJob = new WorkerFakeJob(),
        ]]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertTrue($secondJob->fired);

        $this->assertSame(0, $status);

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessing::class))->twice();

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessed::class))->twice();
    }

    public function testDaemonSleepsWhenQueueIsEmptyAtStartup()
    {
        // Regression: the idle branch must sleep even when $jobsProcessed is still 0
        // (i.e. on the very first loop iteration with an empty queue).
        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->sleep = 5;

        $worker = $this->getWorker('default', ['queue' => []]);

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertEquals(5, $worker->sleptFor);
        $this->assertSame(Worker::EXIT_SUCCESS, $status);
    }

    public function testWorkerStopsWhenMemoryExceeded()
    {
        $workerOptions = new WorkerOptions();

        $worker = $this->getWorker('default', ['queue' => [
            $firstJob = new WorkerFakeJob(),
            $secondJob = new WorkerFakeJob(),
        ]]);
        $worker->stopOnMemoryExceeded = true;

        $status = $worker->daemon('default', 'queue', $workerOptions);

        $this->assertTrue($firstJob->fired);
        $this->assertFalse($secondJob->fired);
        $this->assertSame(12, $status);

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessing::class))->once();

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessed::class))->once();
    }

    public function testJobCanBeFiredBasedOnPriority()
    {
        $worker = $this->getWorker('default', [
            'high' => [$highJob = new WorkerFakeJob(), $secondHighJob = new WorkerFakeJob()],
            'low' => [$lowJob = new WorkerFakeJob()],
        ]);

        $worker->runNextJob('default', 'high,low', new WorkerOptions());
        $this->assertTrue($highJob->fired);
        $this->assertFalse($secondHighJob->fired);
        $this->assertFalse($lowJob->fired);

        $worker->runNextJob('default', 'high,low', new WorkerOptions());
        $this->assertTrue($secondHighJob->fired);
        $this->assertFalse($lowJob->fired);

        $worker->runNextJob('default', 'high,low', new WorkerOptions());
        $this->assertTrue($lowJob->fired);
    }

    public function testExceptionIsReportedIfConnectionThrowsExceptionOnJobPop()
    {
        $worker = new InsomniacWorker(
            new WorkerFakeManager('default', new BrokenQueueConnection('default', $e = new RuntimeException())),
            $this->events,
            $this->exceptionHandler,
            function () {
                return false;
            }
        );

        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->exceptionHandler->shouldHaveReceived('report')->with($e);
    }

    public function testWorkerSleepsWhenQueueIsEmpty()
    {
        $worker = $this->getWorker('default', ['queue' => []]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['sleep' => 5]));
        $this->assertEquals(5, $worker->sleptFor);
    }

    public function testJobIsReleasedOnException()
    {
        $e = new RuntimeException();

        $job = new WorkerFakeJob(function () use ($e) {
            throw $e;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['backoff' => 10]));

        $this->assertEquals(10, $job->releaseAfter);
        $this->assertFalse($job->deleted);
        $this->exceptionHandler->shouldHaveReceived('report')->with($e);
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobExceptionOccurred::class))->once();
        $this->events->shouldNotHaveReceived('dispatch', [m::type(JobProcessed::class)]);
    }

    public function testJobIsNotReleasedIfItHasExceededMaxAttempts()
    {
        $e = new RuntimeException();

        $job = new WorkerFakeJob(function ($job) use ($e) {
            // In normal use this would be incremented by being popped off the queue
            ++$job->attempts;

            throw $e;
        });

        $job->attempts = 1;

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions(['maxTries' => 1]));

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertEquals($e, $job->failedWith);
        $this->exceptionHandler->shouldHaveReceived('report')->with($e);
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobExceptionOccurred::class))->once();
        $this->events->shouldNotHaveReceived('dispatch', [m::type(JobProcessed::class)]);
    }

    public function testJobIsNotReleasedIfItHasExpired()
    {
        $e = new RuntimeException();

        $job = new WorkerFakeJob(function ($job) use ($e) {
            // In normal use this would be incremented by being popped off the queue
            ++$job->attempts;

            throw $e;
        });

        $job->retryUntil = now()->addSeconds(1)->getTimestamp();

        $job->attempts = 0;

        Carbon::setTestNow(
            Carbon::now()->addSeconds(1)
        );

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertEquals($e, $job->failedWith);
        $this->exceptionHandler->shouldHaveReceived('report')->with($e);
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobExceptionOccurred::class))->once();
        $this->events->shouldNotHaveReceived('dispatch', [m::type(JobProcessed::class)]);
    }

    public function testJobIsFailedIfItHasAlreadyExceededMaxAttempts()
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
        $this->exceptionHandler->shouldHaveReceived('report')->with(m::type(MaxAttemptsExceededException::class));
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobExceptionOccurred::class))->once();
        $this->events->shouldNotHaveReceived('dispatch', [m::type(JobProcessed::class)]);
    }

    public function testJobIsFailedIfItHasAlreadyExpired()
    {
        $job = new WorkerFakeJob(function ($job) {
            ++$job->attempts;
        });

        $job->retryUntil = Carbon::now()->addSeconds(2)->getTimestamp();

        $job->attempts = 1;

        Carbon::setTestNow(
            Carbon::now()->addSeconds(3)
        );

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->assertNull($job->releaseAfter);
        $this->assertTrue($job->deleted);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $job->failedWith);
        $this->exceptionHandler->shouldHaveReceived('report')->with(m::type(MaxAttemptsExceededException::class));
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobExceptionOccurred::class))->once();
        $this->events->shouldNotHaveReceived('dispatch', [m::type(JobProcessed::class)]);
    }

    public function testJobBasedMaxRetries()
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

    public function testJobBasedFailedDelay()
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

    public function testJobRunsIfAppIsNotInMaintenanceMode()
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

            throw new LoopBreakerException();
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

    public function testJobDoesNotFireIfDeleted()
    {
        $job = new WorkerFakeJob(function () {
            return true;
        });

        $worker = $this->getWorker('default', ['queue' => [$job]]);
        $job->delete();
        $worker->runNextJob('default', 'queue', $this->workerOptions());

        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobProcessed::class))->once();
        $this->assertFalse($job->hasFailed());
        $this->assertFalse($job->isReleased());
        $this->assertTrue($job->isDeleted());
    }

    public function testWorkerPicksJobUsingCustomCallbacks()
    {
        $worker = $this->getWorker('default', [
            'default' => [$defaultJob = new WorkerFakeJob()],
            'custom' => [$customJob = new WorkerFakeJob()],
        ]);

        $worker->runNextJob('default', 'default', new WorkerOptions());
        $worker->runNextJob('default', 'default', new WorkerOptions());

        $this->assertTrue($defaultJob->fired);
        $this->assertFalse($customJob->fired);

        $worker2 = $this->getWorker('default', [
            'default' => [$defaultJob = new WorkerFakeJob()],
            'custom' => [$customJob = new WorkerFakeJob()],
        ]);

        $worker2->setName('myworker');

        Worker::popUsing('myworker', function ($pop) {
            return $pop('custom');
        });

        $worker2->runNextJob('default', 'default', new WorkerOptions());
        $worker2->runNextJob('default', 'default', new WorkerOptions());

        $this->assertFalse($defaultJob->fired);
        $this->assertTrue($customJob->fired);

        Worker::popUsing('myworker', null);
    }

    public function testDaemonStopsMonitoringTimeoutJobsWhenItThrows()
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        $worker = $this->getWorker('default', ['queue' => []], function () {
            throw new RuntimeException('maintenance check failed');
        });

        $timers = Timer::stats()['num'];

        try {
            $worker->daemon('default', 'queue', new WorkerOptions());

            $this->fail('The daemon should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('maintenance check failed', $e->getMessage());
        }

        $this->assertSame($timers + 1, Timer::stats()['num']);

        // The monitor only ends on its next tick.
        $this->waitUntil(fn () => Timer::stats()['num'] === $timers);

        $this->assertSame($timers, Timer::stats()['num']);
    }

    public function testDaemonKeepsMonitoringTimeoutJobsUntilRunningJobsFinish()
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->concurrency = 2;

        $release = new Channel(1);
        $finished = false;
        $worker = $this->getWorker('default', ['queue' => [
            new WorkerFakeJob(function () use ($release, &$finished) {
                $release->pop(10);
                $finished = true;
            }),
        ]]);

        $timers = Timer::stats()['num'];
        $rounds = Timer::stats()['round'];

        // The queue is empty after the first pop, so the daemon stops while the job is still running.
        $worker->daemon('default', 'queue', $workerOptions);

        // Let the monitor complete a tick while the job is still running.
        $this->waitUntil(fn () => Timer::stats()['round'] > $rounds);

        $this->assertFalse($finished);
        $this->assertSame($timers + 1, Timer::stats()['num']);

        $release->push(true);

        $this->waitUntil(fn () => Timer::stats()['num'] === $timers);

        $this->assertTrue($finished);
        $this->assertSame($timers, Timer::stats()['num']);
    }

    public function testWorkerIsKilledWhenHandlingATimedOutJobThrows()
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        $e = new RuntimeException('listener failed');
        $this->events->shouldReceive('dispatch')->with(m::type(JobTimedOut::class))->andThrow($e);

        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->concurrency = 2;

        $release = new Channel(1);
        $job = new class(fn () => $release->pop(10)) extends WorkerFakeJob {
            public function timeout(): int
            {
                return 0;
            }
        };

        $worker = new KillRecordingWorker(...$this->workerDependencies('default', ['queue' => [$job]]));

        $worker->daemon('default', 'queue', $workerOptions);

        $this->assertSame(0, $worker->killed);

        // The monitor's first tick finds the job past its timeout.
        $this->waitUntil(fn () => $worker->killed > 0);

        $this->assertSame(1, $worker->killed);
        $this->exceptionHandler->shouldHaveReceived('report')->with($e)->once();

        $release->push(true);
    }

    public function testWorkerExpiresOtherRunningJobsWhileWaitingToBeKilled()
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        $workerOptions = new WorkerOptions();
        $workerOptions->stopWhenEmpty = true;
        $workerOptions->concurrency = 3;

        $release = new Channel(2);
        $job = fn (int $timeout) => new class(fn () => $release->pop(10), $timeout) extends WorkerFakeJob {
            public function __construct($callback, private int $seconds)
            {
                parent::__construct($callback);
            }

            public function timeout(): int
            {
                return $this->seconds;
            }
        };

        // The first job is past its timeout on the monitor's first tick, the second
        // only later, while the worker is already waiting to be killed.
        $worker = new KillRecordingWorker(...$this->workerDependencies('default', ['queue' => [$job(0), $job(2)]]));

        $worker->daemon('default', 'queue', $workerOptions);

        $this->waitUntil(fn () => $worker->killed > 0);

        $this->assertSame(1, $worker->killed);
        $this->events->shouldHaveReceived('dispatch')->with(m::type(JobTimedOut::class))->twice();

        $release->push(true);
        $release->push(true);
    }

    public function testReusedWorkerKeepsMonitoringTheJobsOfAnEarlierRun()
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        $release = new Channel(1);
        $finished = false;
        $worker = $this->getWorker('default', ['queue' => [
            new WorkerFakeJob(function () use ($release, &$finished) {
                $release->pop(10);
                $finished = true;
            }),
        ]]);

        $timers = Timer::stats()['num'];
        $rounds = Timer::stats()['round'];

        // The first run stops after taking one job, which is still running.
        $worker->daemon('default', 'queue', $this->workerOptions(['maxJobs' => 1, 'concurrency' => 2]));

        // The second run finds the queue empty and stops right away.
        $worker->daemon('default', 'queue', $this->workerOptions(['stopWhenEmpty' => true, 'concurrency' => 2]));

        // Let the monitor complete a tick, or end, while the job is still running.
        $this->waitUntil(fn () => Timer::stats()['round'] > $rounds || Timer::stats()['num'] === $timers);

        $this->assertFalse($finished);
        $this->assertSame($timers + 1, Timer::stats()['num']);

        $release->push(true);

        $this->waitUntil(fn () => Timer::stats()['num'] === $timers);

        $this->assertTrue($finished);
        $this->assertSame($timers, Timer::stats()['num']);
    }

    #[DataProvider('quitSignals')]
    public function testDaemonStopsOnQuitSignal(int $signal)
    {
        $worker = $this->signalWorker();

        Coroutine::create(function () use ($signal) {
            // Yield first, so the daemon registers its handlers before the signal is sent.
            Coroutine::sleep(0.05);
            posix_kill(getmypid(), $signal);
        });

        // The time limit only keeps the test from hanging when the signal is lost.
        $status = $worker->daemon('default', 'queue', $this->workerOptions(['maxTime' => 5]));

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($worker->shouldQuit);
    }

    public static function quitSignals(): array
    {
        return [
            'SIGTERM' => [SIGTERM],
            'SIGQUIT' => [SIGQUIT],
        ];
    }

    public function testDaemonIsPausedAndContinuedBySignals()
    {
        $worker = $this->signalWorker();

        Coroutine::create(function () use ($worker, &$paused, &$continued) {
            Coroutine::sleep(0.05);
            posix_kill(getmypid(), SIGUSR2);
            $this->waitUntil(fn () => $worker->paused);
            $paused = $worker->paused;

            posix_kill(getmypid(), SIGCONT);
            $this->waitUntil(fn () => ! $worker->paused);
            $continued = ! $worker->paused;

            $worker->shouldQuit = true;
        });

        $worker->daemon('default', 'queue', $this->workerOptions(['maxTime' => 15]));

        $this->assertTrue($paused);
        $this->assertTrue($continued);
    }

    private function signalWorker(): SignalWorker
    {
        // An exit coordinator resumed by an earlier test would end every timer immediately.
        CoordinatorManager::clear(Constants::WORKER_EXIT);

        return new SignalWorker(...$this->workerDependencies('default', ['queue' => []]));
    }

    /**
     * Wait for the given condition without depending on timer precision.
     */
    private function waitUntil(callable $condition, float $timeout = 5.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (! $condition() && microtime(true) < $deadline) {
            Coroutine::sleep(0.02);
        }
    }

    /**
     * Helpers...
     * @param mixed $connectionName
     * @param mixed $jobs
     */
    private function getWorker($connectionName = 'default', $jobs = [], ?callable $isInMaintenanceMode = null): InsomniacWorker
    {
        return new InsomniacWorker(
            ...$this->workerDependencies($connectionName, $jobs, $isInMaintenanceMode)
        );
    }

    private function workerDependencies($connectionName = 'default', $jobs = [], ?callable $isInMaintenanceMode = null): array
    {
        return [
            new WorkerFakeManager($connectionName, new WorkerFakeConnection($connectionName, $jobs)),
            $this->events,
            $this->exceptionHandler,
            $isInMaintenanceMode ?? function () {
                return false;
            },
        ];
    }

    private function workerOptions(array $overrides = [])
    {
        $options = new WorkerOptions();

        foreach ($overrides as $key => $value) {
            $options->{$key} = $value;
        }

        return $options;
    }
}

/**
 * Fakes.
 */
class InsomniacWorker extends Worker
{
    public $sleptFor;

    public $stopOnMemoryExceeded = false;

    public function sleep(float|int $seconds): void
    {
        $this->sleptFor = $seconds;
    }

    public function stop(int $status = 0, ?WorkerOptions $options = null): int
    {
        return $status;
    }

    public function daemonShouldRun(WorkerOptions $options, string $connectionName, string $queue): bool
    {
        return ! ($this->isDownForMaintenance)();
    }

    public function memoryExceeded(int $memoryLimit): bool
    {
        return $this->stopOnMemoryExceeded;
    }
}

class KillRecordingWorker extends InsomniacWorker
{
    public int $killed = 0;

    public function sleep(float|int $seconds): void
    {
        // Yield, so the jobs this worker waits for can make progress.
        Coroutine::sleep(0.01);
    }

    public function kill(int $status = 0, ?WorkerOptions $options = null): void
    {
        $this->waitForRunningJobs($options);

        ++$this->killed;
    }
}

class SignalWorker extends KillRecordingWorker
{
    protected function supportsAsyncSignals(): bool
    {
        return true;
    }
}

class WorkerFakeManager extends QueueManager
{
    public array $connections = [];

    public function __construct($name, $connection)
    {
        $this->connections[$name] = $connection;
    }

    public function connection(?string $name = null): Queue
    {
        return $this->connections[$name];
    }
}

trait HasQueue
{
    public function size(?string $queue = null): int
    {
        return count($this->jobs[$queue]);
    }

    public function pendingSize(?string $queue = null): int
    {
        return count($this->jobs[$queue]);
    }

    public function delayedSize(?string $queue = null): int
    {
        return 0;
    }

    public function reservedSize(?string $queue = null): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob(?string $queue = null): ?int
    {
        return null;
    }

    public function push(object|string $job, mixed $data = '', ?string $queue = null): mixed
    {
        $this->jobs[$queue][] = $job;

        return null;
    }

    public function pushOn(?string $queue, object|string $job, mixed $data = ''): mixed
    {
        return $this->push($job, $data, $queue);
    }

    public function pushRaw(string $payload, ?string $queue = null, array $options = []): mixed
    {
        return null;
    }

    public function later(DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = '', ?string $queue = null): mixed
    {
        return null;
    }

    public function laterOn(?string $queue, DateInterval|DateTimeInterface|int $delay, object|string $job, mixed $data = ''): mixed
    {
        return null;
    }

    public function bulk(array $jobs, mixed $data = '', ?string $queue = null): mixed
    {
        return null;
    }

    public function setConnectionName(string $name): static
    {
        return $this;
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

    public function pop(?string $queue = null): ?Job
    {
        return array_shift($this->jobs[$queue]);
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }
}

class BrokenQueueConnection implements Queue
{
    use HasQueue;

    public string $connectionName;

    public Throwable $exception;

    public function __construct($connectionName, $exception)
    {
        $this->connectionName = $connectionName;
        $this->exception = $exception;
    }

    public function pop(?string $queue = null): ?Job
    {
        throw $this->exception;
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }
}

class WorkerFakeJob implements QueueJobContract
{
    public $id = '';

    public $fired = false;

    public $callback;

    public $deleted = false;

    public $releaseAfter;

    public $released = false;

    public $maxTries;

    public $maxExceptions = 0;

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
        return [];
    }

    public function maxTries(): ?int
    {
        return $this->maxTries;
    }

    public function maxExceptions(): int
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

    public function backoff(): ?int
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
        $this->released = true;

        $this->releaseAfter = $delay;
    }

    public function isReleased(): bool
    {
        return $this->released;
    }

    public function isDeletedOrReleased(): bool
    {
        return $this->deleted || $this->released;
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

    public function timeout(): int
    {
        return time() + 60;
    }
}

class LoopBreakerException extends RuntimeException
{
}
