<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Queue\Worker;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\QueueFake;

/**
 * @method static void addConnector(string $driver, \Closure $resolver)
 * @method static \Hypervel\Queue\QueueManager addPoolableDriver(string $driver)
 * @method static void after(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void before(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static bool connected(\UnitEnum|string|null $name = null)
 * @method static \Hypervel\Contracts\Queue\Queue connection(\UnitEnum|string|null $name = null)
 * @method static void createPayloadUsing(callable|null $callback)
 * @method static void establishJobContextUsing(null|(\Closure(\Hypervel\Contracts\Queue\Job): ?\Closure) $callback)
 * @method static void exceptionOccurred(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void extend(string $driver, \Closure $resolver)
 * @method static void failing(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void forward(array<array-key, null|string|\UnitEnum>|string|\UnitEnum $queue, \UnitEnum|string|null $to = null, \UnitEnum|string|null $connection = null)
 * @method static \Hypervel\Contracts\Container\Container getApplication()
 * @method static string getDefaultDriver()
 * @method static string getName(string|null $connection = null)
 * @method static array<int, string> getPausedQueues(array<array-key, string> $queues, \UnitEnum|string|null $connection = null)
 * @method static array<int, string> getPoolableDrivers()
 * @method static \Closure|null getReleaseCallback(string $driver)
 * @method static bool isPaused(\UnitEnum|string $queue, \UnitEnum|string|null $connection = null)
 * @method static void looping(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void pause(\UnitEnum|string $queue, \UnitEnum|string|null $connection = null)
 * @method static void pauseAll()
 * @method static void pauseFor(\UnitEnum|string $queue, \DateInterval|\DateTimeInterface|int $ttl, \UnitEnum|string|null $connection = null)
 * @method static void purge(\UnitEnum|string|null $name = null)
 * @method static \Hypervel\Queue\QueueManager removePoolableDriver(string $driver)
 * @method static string|null resolveConnectionFromQueueRoute(object $queueable, null|string|\UnitEnum $queue = null)
 * @method static void resolveJobLockScopeUsing(null|(\Closure(object, ?string): ?string) $resolver)
 * @method static string|null resolveQueueFromQueueRoute(object $queueable)
 * @method static void resume(\UnitEnum|string $queue, \UnitEnum|string|null $connection = null)
 * @method static void resumeAll()
 * @method static void route(array<string, array{null|string|\UnitEnum, null|string|\UnitEnum}|string|\UnitEnum>|string $class, \UnitEnum|string|null $queue = null, \UnitEnum|string|null $connection = null)
 * @method static \Hypervel\Queue\QueueManager setApplication(\Hypervel\Contracts\Container\Container $app)
 * @method static void setDefaultDriver(\UnitEnum|string $name)
 * @method static \Hypervel\Queue\QueueManager setPoolableDrivers(array<array-key, string> $poolableDrivers)
 * @method static \Hypervel\Queue\QueueManager setReleaseCallback(string $driver, \Closure $callback)
 * @method static void starting(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void stopping(array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $callback)
 * @method static void whenJobRunsLongerThan(\Carbon\CarbonInterval|\DateTimeInterface|float|int $threshold, (callable(\Hypervel\Contracts\Queue\Job, float): mixed) $handler)
 * @method static void withoutInterruptionPolling()
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> allDelayedJobs()
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> allPendingJobs()
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> allReservedJobs()
 * @method static mixed bulk(array<array-key, object|string> $jobs, mixed $data = '', \UnitEnum|string|null $queue = null)
 * @method static int|null creationTimeOfOldestPendingJob(\UnitEnum|string|null $queue = null)
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> delayedJobs(\UnitEnum|string|null $queue = null)
 * @method static int delayedSize(\UnitEnum|string|null $queue = null)
 * @method static string getConnectionName()
 * @method static mixed later(\DateInterval|\DateTimeInterface|int $delay, object|string $job, mixed $data = '', \UnitEnum|string|null $queue = null)
 * @method static mixed laterOn(\UnitEnum|string|null $queue, \DateInterval|\DateTimeInterface|int $delay, object|string $job, mixed $data = '')
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> pendingJobs(\UnitEnum|string|null $queue = null)
 * @method static int pendingSize(\UnitEnum|string|null $queue = null)
 * @method static \Hypervel\Contracts\Queue\Job|null pop(\UnitEnum|string|null $queue = null)
 * @method static mixed push(object|string $job, mixed $data = '', \UnitEnum|string|null $queue = null)
 * @method static mixed pushOn(\UnitEnum|string|null $queue, object|string $job, mixed $data = '')
 * @method static mixed pushRaw(string $payload, \UnitEnum|string|null $queue = null, array<array-key, mixed> $options = [])
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Queue\Jobs\InspectedJob> reservedJobs(\UnitEnum|string|null $queue = null)
 * @method static int reservedSize(\UnitEnum|string|null $queue = null)
 * @method static \Hypervel\Contracts\Queue\Queue setConnectionName(string $name)
 * @method static int size(\UnitEnum|string|null $queue = null)
 * @method static int totalDelayedSize()
 * @method static int totalPendingSize()
 * @method static int totalReservedSize()
 * @method static int totalSize()
 * @method static void flushState()
 * @method static array<string, mixed> getConfig()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static mixed getJobBackoff(object $job)
 * @method static mixed getJobExpiration(object $job)
 * @method static mixed getJobTries(object $job)
 * @method static \Hypervel\Queue\Queue setAfterCommitDispatcher(null|(\Closure(\Closure(\Hypervel\Queue\Queue): mixed): mixed) $dispatcher)
 * @method static \Hypervel\Queue\Queue setConfig(array<string, mixed> $config)
 * @method static \Hypervel\Queue\Queue setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static \Hypervel\Support\Testing\Fakes\QueueFake afterPushing(callable $callback)
 * @method static void assertClosureNotPushed(null|array<string, mixed>|callable $callback = null)
 * @method static void assertClosurePushed(null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertCount(int $expectedCount)
 * @method static void assertNothingPushed()
 * @method static void assertNotPushed(\Closure|string $job, null|array<string, mixed>|callable $callback = null)
 * @method static void assertPushed(\Closure|string $job, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertPushedOn(\UnitEnum|string|null $queue, \Closure|string $job, null|array<string, mixed>|callable $callback = null)
 * @method static void assertPushedOnce(string $job)
 * @method static void assertPushedTimes(string $job, int $times = 1)
 * @method static void assertPushedWithChain(string $job, array<int, object|string> $expectedChain = [], null|array<string, mixed>|callable $callback = null)
 * @method static void assertPushedWithoutChain(string $job, null|array<string, mixed>|callable $callback = null)
 * @method static \Hypervel\Support\Testing\Fakes\QueueFake beforePushing(callable $callback)
 * @method static void clearReserved()
 * @method static \Hypervel\Support\Testing\Fakes\QueueFake except(array<array-key, string>|string $jobsToBeQueued)
 * @method static bool hasPushed(string $job)
 * @method static \Hypervel\Support\Collection<int, mixed> listenersPushed(string $listenerClass, callable|null $callback = null)
 * @method static \Hypervel\Support\Collection<int, mixed> pushed(string $job, null|array<string, mixed>|callable $callback = null)
 * @method static array<string, array<int, array{uuid: string, job: mixed, queue: ?string, data: mixed, createdAt: int, delay: null|\DateInterval|\DateTimeInterface|int}>> pushedJobs()
 * @method static \Hypervel\Support\Collection<int, mixed> pushedRaw(null|(\Closure(string, ?string, array<array-key, mixed>): bool) $callback = null)
 * @method static array<int, mixed> rawPushes()
 * @method static void releaseUniqueJobLocks()
 * @method static void reserve(object|string $job, \UnitEnum|string|null $queue = null)
 * @method static \Hypervel\Support\Testing\Fakes\QueueFake serializeAndRestore(bool $serializeAndRestore = true)
 * @method static bool shouldFakeJob(object|string $job)
 *
 * @see \Hypervel\Queue\QueueManager
 * @see \Hypervel\Queue\Queue
 * @see \Hypervel\Support\Testing\Fakes\QueueFake
 */
class Queue extends Facade
{
    /**
     * Register a callback to be executed to pick jobs.
     *
     * The callback persists for the worker lifetime and runs on every job pop
     * for the named worker. Passing null removes the callback.
     */
    #[BootOnly]
    public static function popUsing(string $workerName, ?callable $callback): void
    {
        Worker::popUsing($workerName, $callback);
    }

    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<array-key, string>|string $jobsToFake
     */
    #[TestsOnly]
    public static function fake(array|string $jobsToFake = []): QueueFake
    {
        $actualQueueManager = static::isFake()
            ? tap(static::getFacadeRoot(), fn ($fake) => $fake->releaseUniqueJobLocks())->queue
            : static::getFacadeRoot();
        /** @var ContainerContract $app */
        $app = static::getFacadeApplication();

        return tap(new QueueFake(
            $app,
            $jobsToFake,
            $actualQueueManager
        ), function ($fake) {
            static::swap($fake);
        });
    }

    /**
     * Replace the bound instance with a fake that fakes all jobs except the given jobs.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<array-key, string>|string $jobsToAllow
     */
    #[TestsOnly]
    public static function fakeExcept(array|string $jobsToAllow): QueueFake
    {
        return static::fake()->except($jobsToAllow);
    }

    /**
     * Replace the bound instance with a fake during the given callable's execution.
     *
     * Swaps the resolved facade instance worker-wide until the callable returns.
     *
     * @param array<array-key, string> $jobsToFake
     */
    #[TestsOnly]
    public static function fakeFor(callable $callable, array $jobsToFake = []): mixed
    {
        $originalQueueManager = static::getFacadeRoot();

        $fake = static::fake($jobsToFake);

        try {
            return $callable();
        } finally {
            try {
                static::releaseScopedFakeLocks($fake);
            } finally {
                static::swap($originalQueueManager);
            }
        }
    }

    /**
     * Replace the bound instance with a fake during the given callable's execution.
     *
     * Swaps the resolved facade instance worker-wide until the callable returns.
     *
     * @param array<array-key, string> $jobsToAllow
     */
    #[TestsOnly]
    public static function fakeExceptFor(callable $callable, array $jobsToAllow = []): mixed
    {
        $originalQueueManager = static::getFacadeRoot();

        $fake = static::fakeExcept($jobsToAllow);

        try {
            return $callable();
        } finally {
            try {
                static::releaseScopedFakeLocks($fake);
            } finally {
                static::swap($originalQueueManager);
            }
        }
    }

    /**
     * Release the dispatch locks owned by a scoped fake and its replacement.
     */
    protected static function releaseScopedFakeLocks(QueueFake $fake): void
    {
        $fake->releaseUniqueJobLocks();

        // A fake installed inside the callback owns dispatches made after it replaced this one.
        $active = static::getFacadeRoot();

        if ($active instanceof QueueFake && $active !== $fake) {
            $active->releaseUniqueJobLocks();
        }
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'queue';
    }
}
