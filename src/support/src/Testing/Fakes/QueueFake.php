<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use BadMethodCallException;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Bus\Batch;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Queue\Factory as FactoryContract;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\CallQueuedClosure;
use Hypervel\Queue\Jobs\InspectedJob;
use Hypervel\Queue\QueueManager;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ReflectsClosures;
use PHPUnit\Framework\Assert as PHPUnit;
use UnitEnum;

use function array_all;
use function array_filter;
use function array_keys;
use function array_values;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function implode;
use function is_numeric;
use function is_object;
use function method_exists;
use function serialize;
use function sprintf;
use function unserialize;

/**
 * @phpstan-type RawPushType array{payload: string, queue: ?string, options: array<array-key, mixed>}
 * @phpstan-import-type LockSnapshot from DispatchLockContext
 */
class QueueFake extends QueueManager implements Fake, Queue
{
    use MatchesProperties;
    use ReadsQueueAttributes;
    use ReflectsClosures;

    /**
     * The original queue manager.
     */
    public ?FactoryContract $queue = null;

    /**
     * The job types that should be intercepted instead of pushed to the queue.
     *
     * @var Collection<array-key, string>
     */
    protected Collection $jobsToFake;

    /**
     * The job types that should be pushed to the queue and not intercepted.
     *
     * @var Collection<array-key, string>
     */
    protected Collection $jobsToBeQueued;

    /**
     * All of the jobs that have been pushed.
     *
     * @var array<string, list<array{uuid: string, job: mixed, queue: ?string, data: mixed, createdAt: int, delay: null|DateInterval|DateTimeInterface|int}>>
     */
    protected array $jobs = [];

    /**
     * All of the payloads that have been raw pushed.
     *
     * @var list<RawPushType>
     */
    protected array $rawPushes = [];

    /**
     * The dispatch locks owned by faked jobs.
     *
     * @var list<LockSnapshot>
     */
    protected array $dispatchLocks = [];

    /**
     * All of the jobs that have been marked as reserved.
     *
     * @var array<string, list<array{uuid: string, job: mixed, queue: ?string, createdAt: int}>>
     */
    protected array $reserved = [];

    /**
     * Indicates if items should be serialized and restored when pushed to the queue.
     */
    protected bool $serializeAndRestore = false;

    /**
     * The callbacks that should be invoked before pushing a job.
     *
     * @var array<int, callable>
     */
    protected array $beforePushingCallbacks = [];

    /**
     * The callbacks that should be invoked after pushing a job.
     *
     * @var array<int, callable>
     */
    protected array $afterPushingCallbacks = [];

    /**
     * Create a new fake queue instance.
     *
     * @param array<array-key, string>|string $jobsToFake
     */
    public function __construct(Container $app, array|string $jobsToFake = [], ?FactoryContract $queue = null)
    {
        parent::__construct($app);

        $this->jobsToFake = Collection::wrap($jobsToFake);
        $this->jobsToBeQueued = new Collection;
        $this->queue = $queue;
    }

    /**
     * Specify the jobs that should be queued instead of faked.
     *
     * @param array<array-key, string>|string $jobsToBeQueued
     * @return $this
     */
    public function except(array|string $jobsToBeQueued): static
    {
        $this->jobsToBeQueued = Collection::wrap($jobsToBeQueued)->merge($this->jobsToBeQueued);

        return $this;
    }

    /**
     * Assert if a job was pushed based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable|int $callback
     */
    public function assertPushed(Closure|string $job, callable|array|int|null $callback = null): void
    {
        if ($job instanceof Closure) {
            [$job, $callback] = [$this->firstClosureParameterType($job), $job];
        }

        if (is_numeric($callback)) {
            $this->assertPushedTimes($job, $callback);
            return;
        }

        PHPUnit::assertTrue(
            $this->pushed($job, $callback)->isNotEmpty(),
            "The expected [{$job}] job was not pushed."
        );
    }

    /**
     * Assert if a job was pushed a number of times.
     */
    public function assertPushedTimes(string $job, int $times = 1): void
    {
        $count = $this->pushed($job)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            sprintf(
                "The expected [{$job}] job was pushed {$count} %s instead of {$times} %s.",
                Str::plural('time', $count),
                Str::plural('time', $times)
            )
        );
    }

    /**
     * Assert if a job was pushed exactly once.
     */
    public function assertPushedOnce(string $job): void
    {
        $this->assertPushedTimes($job, 1);
    }

    /**
     * Assert if a job was pushed based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertPushedOn(
        UnitEnum|string|null $queue,
        Closure|string $job,
        callable|array|null $callback = null,
    ): void {
        $queue = $this->normalizeQueue($queue);

        if ($job instanceof Closure) {
            [$job, $callback] = [$this->firstClosureParameterType($job), $job];
        }

        $callback = $this->resolveTruthTest($callback);

        $this->assertPushed($job, function ($job, $pushedQueue) use ($callback, $queue) {
            if ($pushedQueue !== $queue) {
                return false;
            }

            return $callback ? $callback(...func_get_args()) : true;
        });
    }

    /**
     * Assert if a job was pushed with chained jobs based on a truth-test callback.
     *
     * @param array<int, object|string> $expectedChain
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertPushedWithChain(string $job, array $expectedChain = [], callable|array|null $callback = null): void
    {
        PHPUnit::assertTrue(
            $this->pushed($job, $callback)->isNotEmpty(),
            "The expected [{$job}] job was not pushed."
        );

        PHPUnit::assertTrue(
            (new Collection($expectedChain))->isNotEmpty(),
            'The expected chain can not be empty.'
        );

        $this->isChainOfObjects($expectedChain)
            ? $this->assertPushedWithChainOfObjects($job, $expectedChain, $callback)
            : $this->assertPushedWithChainOfClasses($job, $expectedChain, $callback);
    }

    /**
     * Assert if a job was pushed with an empty chain based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertPushedWithoutChain(string $job, callable|array|null $callback = null): void
    {
        PHPUnit::assertTrue(
            $this->pushed($job, $callback)->isNotEmpty(),
            "The expected [{$job}] job was not pushed."
        );

        $this->assertPushedWithChainOfClasses($job, [], $callback);
    }

    /**
     * Assert if a job was pushed with chained jobs based on a truth-test callback.
     *
     * @param array<int, object|string> $expectedChain
     * @param null|array<string, mixed>|callable $callback
     */
    protected function assertPushedWithChainOfObjects(string $job, array $expectedChain, callable|array|null $callback): void
    {
        PHPUnit::assertTrue(
            $this->pushed($job, $callback)->contains(function (object|string $pushedJob) use ($expectedChain): bool {
                $chained = $pushedJob->chained ?? [];

                return array_keys($expectedChain) === array_keys($chained)
                    && array_all($expectedChain, fn ($expected, $key) => Batch::matchesChainedJob($expected, $chained[$key]));
            }),
            'The expected chain was not pushed.'
        );
    }

    /**
     * Assert if a job was pushed with chained jobs based on a truth-test callback.
     *
     * @param array<int, object|string> $expectedChain
     * @param null|array<string, mixed>|callable $callback
     */
    protected function assertPushedWithChainOfClasses(string $job, array $expectedChain, callable|array|null $callback): void
    {
        $matching = $this->pushed($job, $callback)->contains(function (object|string $pushedJob) use ($expectedChain): bool {
            // Plain jobs and jobs pushed by class name have no chain.
            $chained = $pushedJob->chained ?? [];

            return array_keys($expectedChain) === array_keys($chained)
                && array_all($chained, fn (string $serialized, int $key) => unserialize($serialized)::class === $expectedChain[$key]);
        });

        PHPUnit::assertTrue(
            $matching,
            'The expected chain was not pushed.'
        );
    }

    /**
     * Assert if a closure was pushed based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable|int $callback
     */
    public function assertClosurePushed(callable|array|int|null $callback = null): void
    {
        $this->assertPushed(CallQueuedClosure::class, $callback);
    }

    /**
     * Assert that a closure was not pushed based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertClosureNotPushed(callable|array|null $callback = null): void
    {
        $this->assertNotPushed(CallQueuedClosure::class, $callback);
    }

    /**
     * Determine if the given chain is entirely composed of objects.
     *
     * @param array<int, object|string> $chain
     */
    protected function isChainOfObjects(array $chain): bool
    {
        return (new Collection($chain))->doesntContain(fn ($job) => ! is_object($job));
    }

    /**
     * Determine if a job was pushed based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertNotPushed(Closure|string $job, callable|array|null $callback = null): void
    {
        if ($job instanceof Closure) {
            [$job, $callback] = [$this->firstClosureParameterType($job), $job];
        }

        PHPUnit::assertCount(
            0,
            $this->pushed($job, $callback),
            "The unexpected [{$job}] job was pushed."
        );
    }

    /**
     * Assert the total count of jobs that were pushed.
     */
    public function assertCount(int $expectedCount): void
    {
        $actualCount = (new Collection($this->jobs))->flatten(1)->count();

        PHPUnit::assertSame(
            $expectedCount,
            $actualCount,
            "Expected {$expectedCount} jobs to be pushed, but found {$actualCount} instead."
        );
    }

    /**
     * Assert that no jobs were pushed.
     */
    public function assertNothingPushed(): void
    {
        $pushedJobs = implode("\n- ", array_keys($this->jobs));

        PHPUnit::assertEmpty($this->jobs, "The following jobs were pushed unexpectedly:\n\n- {$pushedJobs}\n");
    }

    /**
     * Get all of the jobs matching a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     * @return Collection<int, mixed>
     */
    public function pushed(string $job, callable|array|null $callback = null): Collection
    {
        $callback = $this->resolveTruthTest($callback) ?: fn () => true;

        if (! $this->hasPushed($job)) {
            return $this->listenersPushed(
                $job,
                fn ($event, $listener, $queue, $data) => $callback($event, $queue, $data)
            );
        }

        return (new Collection($this->jobs[$job]))->filter(
            fn ($data) => $callback($data['job'], $data['queue'], $data['data'])
        )->pluck('job');
    }

    /**
     * Get all of the raw pushes matching a truth-test callback.
     *
     * @param null|Closure(string, ?string, array<array-key, mixed>): bool $callback
     * @return Collection<int, RawPushType>
     */
    public function pushedRaw(?Closure $callback = null): Collection
    {
        $callback ??= static fn () => true;

        return (new Collection($this->rawPushes))->filter(
            fn (array $data) => $callback($data['payload'], $data['queue'], $data['options'])
        );
    }

    /**
     * Get all of the jobs by listener class, passing an optional truth-test callback.
     *
     * @return Collection<int, mixed>
     */
    public function listenersPushed(string $listenerClass, ?callable $callback = null): Collection
    {
        if (! $this->hasPushed(CallQueuedListener::class)) {
            return new Collection;
        }

        $collection = (new Collection($this->jobs[CallQueuedListener::class]))
            ->filter(fn (array $data) => $data['job']->class === $listenerClass);

        if ($callback) {
            $collection = $collection->filter(
                fn (array $data) => $callback($data['job']->data[0] ?? null, $data['job'], $data['queue'], $data['data'])
            );
        }

        return $collection->pluck('job');
    }

    /**
     * Determine if there are any stored jobs for a given class.
     */
    public function hasPushed(string $job): bool
    {
        return isset($this->jobs[$job]) && ! empty($this->jobs[$job]);
    }

    /** @internal */
    public function resolveDurableRoute(string $job, string $defaultQueue, bool $requiresDelay): array
    {
        return $this->queue instanceof QueueManager
            ? $this->queue->resolveDurableRoute($job, $defaultQueue, $requiresDelay)
            : parent::resolveDurableRoute($job, $defaultQueue, $requiresDelay);
    }

    /**
     * Resolve a queue connection instance.
     */
    public function connection(UnitEnum|string|null $value = null): Queue
    {
        if ($value === null) {
            return $this;
        }

        // Dispatchers select the connection here, and a job that is not faked must still reach it.
        return new QueueConnectionFake($this, $value instanceof UnitEnum ? (string) enum_value($value) : $value);
    }

    /**
     * Get the size of the queue.
     */
    public function size(UnitEnum|string|null $queue = null): int
    {
        return $this->pendingSize($queue)
            + $this->delayedSize($queue)
            + $this->reservedSize($queue);
    }

    /**
     * Get the number of pending jobs.
     */
    public function pendingSize(UnitEnum|string|null $queue = null): int
    {
        return $this->pendingJobs($queue)->count();
    }

    /**
     * Get the number of delayed jobs.
     */
    public function delayedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->delayedJobs($queue)->count();
    }

    /**
     * Get the number of reserved jobs.
     */
    public function reservedSize(UnitEnum|string|null $queue = null): int
    {
        return $this->reservedJobs($queue)->count();
    }

    /**
     * Get the number of jobs across every queue.
     */
    public function totalSize(): int
    {
        return $this->totalPendingSize()
            + $this->totalDelayedSize()
            + $this->totalReservedSize();
    }

    /**
     * Get the number of pending jobs across every queue.
     */
    public function totalPendingSize(): int
    {
        return $this->allPendingJobs()->count();
    }

    /**
     * Get the number of delayed jobs across every queue.
     */
    public function totalDelayedSize(): int
    {
        return $this->allDelayedJobs()->count();
    }

    /**
     * Get the number of reserved jobs across every queue.
     */
    public function totalReservedSize(): int
    {
        return $this->allReservedJobs()->count();
    }

    /**
     * Get the pending jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function pendingJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->allPendingJobs()
            ->whereStrict('queue', $this->normalizeQueue($queue))
            ->values();
    }

    /**
     * Get the delayed jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function delayedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->allDelayedJobs()
            ->whereStrict('queue', $this->normalizeQueue($queue))
            ->values();
    }

    /**
     * Get the reserved jobs for the given queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function reservedJobs(UnitEnum|string|null $queue = null): Collection
    {
        return $this->allReservedJobs()
            ->whereStrict('queue', $this->normalizeQueue($queue))
            ->values();
    }

    /**
     * Get all pending jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allPendingJobs(): Collection
    {
        return $this->inspectJobs($this->pushedJobsWithDelay(false));
    }

    /**
     * Get all delayed jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allDelayedJobs(): Collection
    {
        return $this->inspectJobs($this->pushedJobsWithDelay(true));
    }

    /**
     * Map an array of jobs to a collection of inspected jobs.
     *
     * @param array<string, list<array{uuid: string, job: mixed, queue: ?string, createdAt: int, ...}>> $jobs
     * @return Collection<int, InspectedJob>
     */
    protected function inspectJobs(array $jobs): Collection
    {
        return (new Collection($jobs))
            ->flatten(1)
            ->map(fn (array $data) => new InspectedJob(
                uuid: $data['uuid'],
                queue: $data['queue'],
                name: is_object($data['job'])
                    ? (method_exists($data['job'], 'displayName') ? $data['job']->displayName() : $data['job']::class)
                    : $data['job'],
                attempts: 0,
                payload: [],
                createdAt: CarbonImmutable::createFromTimestamp($data['createdAt']),
            ));
    }

    /**
     * Get all reserved jobs across every queue.
     *
     * @return Collection<int, InspectedJob>
     */
    public function allReservedJobs(): Collection
    {
        return $this->inspectJobs($this->reserved);
    }

    /**
     * Get pushed jobs classified by their delay.
     *
     * @return array<string, list<array{uuid: string, job: mixed, queue: ?string, data: mixed, createdAt: int, delay: null|DateInterval|DateTimeInterface|int}>>
     */
    protected function pushedJobsWithDelay(bool $delayed): array
    {
        return (new Collection($this->jobs))
            ->map(fn (array $jobs) => array_values(array_filter(
                $jobs,
                fn (array $job) => ($job['delay'] !== null) === $delayed,
            )))
            ->filter()
            ->all();
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     */
    public function creationTimeOfOldestPendingJob(UnitEnum|string|null $queue = null): ?int
    {
        return (new Collection($this->pushedJobsWithDelay(false)))
            ->flatten(1)
            ->whereStrict('queue', $this->normalizeQueue($queue))
            ->min('createdAt');
    }

    /**
     * Push a new job onto the queue.
     */
    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return $this->pushToConnection(null, $job, $data, $queue);
    }

    /**
     * Push a job onto the fake, or onto the given connection when the job is not faked.
     *
     * Without a connection, a job that is not faked goes to its own connection, else the default connection.
     *
     * @internal
     */
    public function pushToConnection(
        ?string $connection,
        object|string $job,
        mixed $data = '',
        UnitEnum|string|null $queue = null,
        DateInterval|DateTimeInterface|int|null $delay = null,
    ): mixed {
        $queue = $this->normalizeQueue($queue);

        foreach ($this->beforePushingCallbacks as $callback) {
            $callback($job, $data, $queue);
        }

        if ($this->shouldFakeJob($job)) {
            if ($job instanceof Closure) {
                $job = CallQueuedClosure::create($job);
            }

            $this->jobs[is_object($job) ? $job::class : $job][] = [
                'uuid' => (string) Str::uuid(),
                'job' => $this->serializeAndRestore ? $this->serializeAndRestoreJob($job) : $job,
                'queue' => $queue,
                'data' => $data,
                'createdAt' => CarbonImmutable::now()->getTimestamp(),
                'delay' => $delay,
            ];

            if (is_object($job)) {
                // Retain acquired ownership; reconstructing locks from jobs can release another dispatch's lock.
                if (($snapshot = DispatchLockContext::snapshot($job)) !== null) {
                    $this->dispatchLocks[] = $snapshot;
                }

                DispatchLockContext::accept($job);
            }

            $result = null;
        } else {
            // @phpstan-ignore method.nonObject (a fake that lets jobs through is created with the queue factory)
            $queueConnection = $this->queue->connection(
                $connection ?? (is_object($job) ? $this->getAttributeValue($job, Connection::class, 'connection') : null)
            );
            $result = $delay === null
                ? $queueConnection->push($job, $data, $queue)
                : $queueConnection->later($delay, $job, $data, $queue);
        }

        foreach ($this->afterPushingCallbacks as $callback) {
            $callback($job, $data, $queue);
        }

        return $result;
    }

    /**
     * Determine if a job should be faked or actually dispatched.
     */
    public function shouldFakeJob(object|string $job): bool
    {
        if ($this->shouldDispatchJob($job)) {
            return false;
        }

        if ($this->jobsToFake->isEmpty()) {
            return true;
        }

        return $this->jobsToFake->contains(
            fn ($jobToFake) => $job instanceof ((string) $jobToFake) || $job === (string) $jobToFake
        );
    }

    /**
     * Determine if a job should be pushed to the queue instead of faked.
     */
    protected function shouldDispatchJob(object|string $job): bool
    {
        if ($this->jobsToBeQueued->isEmpty()) {
            return false;
        }

        return $this->jobsToBeQueued->contains(
            fn ($jobToQueue) => $job instanceof ((string) $jobToQueue)
        );
    }

    /**
     * Push a raw payload onto the queue.
     */
    public function pushRaw(string $payload, UnitEnum|string|null $queue = null, array $options = []): mixed
    {
        $this->rawPushes[] = [
            'payload' => $payload,
            'queue' => $this->normalizeQueue($queue),
            'options' => $options,
        ];

        return null;
    }

    /**
     * Push a new job onto the queue after (n) seconds.
     */
    public function later(
        DateInterval|DateTimeInterface|int $delay,
        object|string $job,
        mixed $data = '',
        UnitEnum|string|null $queue = null,
    ): mixed {
        return $this->pushToConnection(null, $job, $data, $queue, $delay);
    }

    /**
     * Push a new job onto the queue.
     */
    public function pushOn(UnitEnum|string|null $queue, object|string $job, mixed $data = ''): mixed
    {
        return $this->push($job, $data, $queue);
    }

    /**
     * Push a new job onto a specific queue after (n) seconds.
     */
    public function laterOn(
        UnitEnum|string|null $queue,
        DateInterval|DateTimeInterface|int $delay,
        object|string $job,
        mixed $data = '',
    ): mixed {
        return $this->later($delay, $job, $data, $queue);
    }

    /**
     * Record the given job as reserved.
     */
    public function reserve(object|string $job, UnitEnum|string|null $queue = null): void
    {
        $queue = $this->normalizeQueue($queue);

        if ($job instanceof Closure) {
            $job = CallQueuedClosure::create($job);
        }

        $this->reserved[is_object($job) ? $job::class : $job][] = [
            'uuid' => (string) Str::uuid(),
            'job' => $this->serializeAndRestore ? $this->serializeAndRestoreJob($job) : $job,
            'queue' => $queue,
            'createdAt' => CarbonImmutable::now()->getTimestamp(),
        ];
    }

    /**
     * Pop the next job off of the queue.
     */
    public function pop(UnitEnum|string|null $queue = null): ?Job
    {
        return null;
    }

    /**
     * Push an array of jobs onto the queue.
     */
    public function bulk(array $jobs, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        return $this->bulkToConnection(null, $jobs, $data, $queue);
    }

    /**
     * Push an array of jobs onto the fake, or onto the given connection for jobs that are not faked.
     *
     * @internal
     *
     * @param array<array-key, object|string> $jobs
     */
    public function bulkToConnection(?string $connection, array $jobs, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        foreach ($jobs as $job) {
            $this->pushToConnection(
                $connection,
                $job,
                $data,
                $queue,
                is_object($job) ? $this->getAttributeValue($job, Delay::class, 'delay') : null,
            );
        }

        return null;
    }

    /**
     * Get the jobs that have been pushed.
     *
     * @return array<string, list<array{uuid: string, job: mixed, queue: ?string, data: mixed, createdAt: int, delay: null|DateInterval|DateTimeInterface|int}>>
     */
    public function pushedJobs(): array
    {
        return $this->jobs;
    }

    /**
     * Get the payloads that were pushed raw.
     *
     * @return list<RawPushType>
     */
    public function rawPushes(): array
    {
        return $this->rawPushes;
    }

    /**
     * Specify if jobs should be serialized and restored when being "pushed" to the queue.
     *
     * @return $this
     */
    public function serializeAndRestore(bool $serializeAndRestore = true): static
    {
        $this->serializeAndRestore = $serializeAndRestore;

        return $this;
    }

    /**
     * Serialize and unserialize the job to simulate the queueing process.
     */
    protected function serializeAndRestoreJob(mixed $job): mixed
    {
        return unserialize(serialize($job));
    }

    /**
     * Release the dispatch locks owned by faked jobs.
     */
    public function releaseUniqueJobLocks(): void
    {
        foreach ($this->dispatchLocks as $snapshot) {
            DispatchLockContext::releaseSnapshot($snapshot);
        }

        $this->dispatchLocks = [];
    }

    /**
     * Clear all of the reserved jobs.
     */
    public function clearReserved(): void
    {
        $this->reserved = [];
    }

    /**
     * Register a callback to be invoked before pushing a job.
     *
     * @return $this
     */
    public function beforePushing(callable $callback): static
    {
        $this->beforePushingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be invoked after pushing a job.
     *
     * @return $this
     */
    public function afterPushing(callable $callback): static
    {
        $this->afterPushingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Normalize a queue identifier.
     */
    protected function normalizeQueue(UnitEnum|string|null $queue): ?string
    {
        return $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
    }

    /**
     * Get the connection name for the queue.
     */
    public function getConnectionName(): string
    {
        return 'fake';
    }

    /**
     * Set the connection name for the queue.
     *
     * @return $this
     */
    public function setConnectionName(string $name): static
    {
        return $this;
    }

    /**
     * Override the QueueManager to prevent circular dependency.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        throw new BadMethodCallException(sprintf(
            'Call to undefined method %s::%s()',
            static::class,
            $method
        ));
    }
}
