<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Closure;
use Hypervel\Bus\BatchRepository;
use Hypervel\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Hypervel\Foundation\Bus\PendingChain;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\BusFake;

use function array_shift;
use function func_get_args;
use function is_array;

/**
 * @method static \Hypervel\Bus\PendingBatch batch(mixed $jobs)
 * @method static void bulk(iterable<object> $jobs)
 * @method static \Hypervel\Foundation\Bus\PendingChain chain(mixed $jobs = null)
 * @method static mixed dispatch(mixed $command)
 * @method static void dispatchAfterResponse(mixed $command, mixed $handler = null)
 * @method static mixed dispatchNow(mixed $command, mixed $handler = null)
 * @method static mixed dispatchSync(mixed $command, mixed $handler = null)
 * @method static mixed dispatchToQueue(object $command)
 * @method static \Hypervel\Bus\Batch|null findBatch(string $batchId)
 * @method static mixed getCommandHandler(mixed $command)
 * @method static bool hasCommandHandler(mixed $command)
 * @method static \Hypervel\Bus\Dispatcher map(array<string, string> $map)
 * @method static \Hypervel\Bus\Dispatcher pipeThrough(array<array-key, callable|object|string> $pipes)
 * @method static string|null resolveConnectionFromQueueRoute(object $queueable, null|string|\UnitEnum $queue = null)
 * @method static string|null resolveQueueFromQueueRoute(object $queueable)
 * @method static \Hypervel\Bus\Dispatcher withDispatchingAfterResponses()
 * @method static \Hypervel\Bus\Dispatcher withoutDispatchingAfterResponses()
 * @method static void assertBatchCount(int $count)
 * @method static void assertBatched(array<int, array<array-key, mixed>|object|string>|(callable(\Hypervel\Support\Testing\Fakes\PendingBatchFake): bool) $callback)
 * @method static void assertBatchedJob(Closure|string $command, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertChained(array<int, object|string> $expectedChain)
 * @method static void assertDispatched(Closure|string $command, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertDispatchedAfterResponse(Closure|string $command, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertDispatchedAfterResponseTimes(Closure|string $command, int $times = 1)
 * @method static void assertDispatchedOnce(Closure|string $command)
 * @method static void assertDispatchedSync(Closure|string $command, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertDispatchedSyncTimes(Closure|string $command, int $times = 1)
 * @method static void assertDispatchedTimes(Closure|string $command, int $times = 1)
 * @method static void assertDispatchedWithoutChain(Closure|string $command, null|array<string, mixed>|callable $callback = null)
 * @method static void assertNotDispatched(Closure|string $command, null|array<string, mixed>|callable $callback = null)
 * @method static void assertNotDispatchedAfterResponse(Closure|string $command, null|array<string, mixed>|callable $callback = null)
 * @method static void assertNotDispatchedSync(Closure|string $command, null|array<string, mixed>|callable $callback = null)
 * @method static void assertNothingBatched()
 * @method static void assertNothingChained()
 * @method static void assertNothingDispatched()
 * @method static void assertNothingPlaced()
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Support\Testing\Fakes\PendingBatchFake> batched((callable(\Hypervel\Support\Testing\Fakes\PendingBatchFake): bool) $callback)
 * @method static \Hypervel\Support\Collection<int, mixed> batchedJobs(string $command, null|array<string, mixed>|callable $callback = null)
 * @method static \Hypervel\Support\Testing\Fakes\ChainedBatchTruthTest chainedBatch((Closure(\Hypervel\Bus\PendingBatch): bool) $callback)
 * @method static \Hypervel\Support\Collection<int, mixed> dispatched(string $command, null|array<string, mixed>|callable $callback = null)
 * @method static \Hypervel\Support\Collection<int, mixed> dispatchedAfterResponse(string $command, null|array<string, mixed>|callable $callback = null)
 * @method static array<int, \Hypervel\Support\Testing\Fakes\PendingBatchFake> dispatchedBatches()
 * @method static \Hypervel\Support\Collection<int, mixed> dispatchedSync(string $command, null|array<string, mixed>|callable $callback = null)
 * @method static \Hypervel\Bus\Batch dispatchFakeBatch(string $name = '')
 * @method static \Hypervel\Support\Testing\Fakes\BusFake except(array<array-key, Closure|string>|string $jobsToDispatch)
 * @method static bool hasDispatched(string $command)
 * @method static bool hasDispatchedAfterResponse(string $command)
 * @method static bool hasDispatchedSync(string $command)
 * @method static \Hypervel\Bus\Batch recordPendingBatch(\Hypervel\Support\Testing\Fakes\PendingBatchFake $pendingBatch)
 * @method static \Hypervel\Support\Testing\Fakes\BusFake serializeAndRestore(bool $serializeAndRestore = true)
 *
 * @see \Hypervel\Bus\Dispatcher
 * @see \Hypervel\Support\Testing\Fakes\BusFake
 */
class Bus extends Facade
{
    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<array-key, Closure|string>|string $jobsToFake
     */
    #[TestsOnly]
    public static function fake(array|string $jobsToFake = [], ?BatchRepository $batchRepository = null): BusFake
    {
        $actualDispatcher = static::isFake()
            ? static::getFacadeRoot()->dispatcher
            : static::getFacadeRoot();

        return tap(new BusFake($actualDispatcher, $jobsToFake, $batchRepository), function ($fake) {
            static::swap($fake);
        });
    }

    /**
     * Dispatch the given chain of jobs.
     */
    public static function dispatchChain(mixed $jobs): mixed
    {
        $jobs = is_array($jobs) ? $jobs : func_get_args();

        return (new PendingChain(array_shift($jobs), $jobs))
            ->dispatch();
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return BusDispatcherContract::class;
    }
}
