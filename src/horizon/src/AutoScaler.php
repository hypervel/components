<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Support\Collection;

use function ceil;
use function count;
use function explode;
use function log1p;
use function max;
use function min;

class AutoScaler
{
    /**
     * Create a new auto-scaler instance.
     *
     * @param QueueFactory $queue the queue factory implementation
     * @param MetricsRepository $metrics the metrics repository implementation
     */
    public function __construct(
        public QueueFactory $queue,
        public MetricsRepository $metrics
    ) {
    }

    /**
     * Balance the workers on the given supervisor.
     */
    public function scale(Supervisor $supervisor): void
    {
        $pools = $this->poolsByQueue($supervisor);

        $workers = $this->numberOfWorkersPerQueue(
            $supervisor,
            $this->timeToClearPerQueue($supervisor, $pools)
        );

        $workers->each(function ($workers, $queue) use ($supervisor, $pools) {
            $this->scalePool($supervisor, $pools[$queue], $workers);
        });
    }

    /**
     * Get the process pools keyed by their queue name.
     *
     * @return Collection<array-key, ProcessPool>
     */
    protected function poolsByQueue(Supervisor $supervisor): Collection
    {
        return $supervisor->processPools->mapWithKeys(function (ProcessPool $pool) {
            return [$pool->queue() => $pool];
        });
    }

    /**
     * Get the times in milliseconds needed to clear the queues.
     *
     * @param Collection<array-key, ProcessPool> $pools
     * @return Collection<array-key, array{size: int, time: float|int}>
     */
    protected function timeToClearPerQueue(Supervisor $supervisor, Collection $pools): Collection
    {
        return $pools->mapWithKeys(function ($pool, $queue) use ($supervisor) {
            // Numeric queue names become integer collection keys.
            $queues = collect(explode(',', (string) $queue))->map(function ($_queue) use ($supervisor) {
                // The Queue contract's pendingSize() returns readyNow()'s count and also works for pooled connections.
                $size = $this->queue->connection($supervisor->options->connection)->pendingSize($_queue);

                return [
                    'size' => $size,
                    'time' => ($size * $this->metrics->runtimeForQueue($_queue)),
                ];
            });

            return [$queue => [
                'size' => $queues->sum('size'),
                'time' => $queues->sum('time'),
            ]];
        });
    }

    /**
     * Get the number of workers needed per queue for proper balance.
     *
     * @param Collection<array-key, array{size: int, time: float|int}> $queues
     * @return Collection<array-key, float|int>
     */
    protected function numberOfWorkersPerQueue(Supervisor $supervisor, Collection $queues): Collection
    {
        /** @var float $timeToClearAll */
        $timeToClearAll = $queues->sum('time');
        $totalJobs = $queues->sum('size');
        $totalLogJobs = $supervisor->options->autoScaleLogarithmically()
            ? $queues->sum(fn (array $queue): float => log1p($queue['size']))
            : 0;

        // The size and log strategies don't use runtimes, so they can balance queued
        // jobs before any runtime has been recorded.
        $canBalanceByStrategy = $supervisor->options->autoScaleByNumberOfJobs() || $supervisor->options->autoScaleLogarithmically()
            ? $totalJobs > 0
            : $timeToClearAll > 0;

        return $queues->mapWithKeys(function ($timeToClear, $queue) use ($supervisor, $timeToClearAll, $totalJobs, $totalLogJobs, $canBalanceByStrategy) {
            if (! $supervisor->options->balancing()) {
                $targetProcesses = min(
                    $supervisor->options->maxProcesses,
                    max($supervisor->options->minProcesses, $timeToClear['size'])
                );

                return [$queue => $targetProcesses];
            }

            if ($canBalanceByStrategy
                && $supervisor->options->autoScaling()
            ) {
                if ($supervisor->options->autoScaleByNumberOfJobs()) {
                    $numberOfProcesses = $timeToClear['size'] / $totalJobs;
                } elseif ($supervisor->options->autoScaleLogarithmically()) {
                    $numberOfProcesses = log1p($timeToClear['size']) / $totalLogJobs;
                } else {
                    $numberOfProcesses = $timeToClear['time'] / $timeToClearAll;
                }

                return [$queue => $numberOfProcesses *= $supervisor->options->maxProcesses];
            }
            if ($timeToClearAll === 0.0
                && $supervisor->options->autoScaling()
            ) {
                return [
                    $queue => $timeToClear['size']
                                ? $supervisor->options->maxProcesses
                                : $supervisor->options->minProcesses,
                ];
            }

            return [$queue => $supervisor->options->maxProcesses / count($supervisor->processPools)];
        })->sort();
    }

    /**
     * Scale the given pool to the recommended number of workers.
     */
    protected function scalePool(Supervisor $supervisor, ProcessPool $pool, float $workers): void
    {
        $supervisor->pruneTerminatingProcesses();

        $totalProcessCount = $pool->totalProcessCount();

        $desiredProcessCount = (int) ceil($workers);

        if ($desiredProcessCount > $totalProcessCount) {
            $maxUpShift = min(
                max(0, $supervisor->options->maxProcesses - $supervisor->totalProcessCount()),
                $supervisor->options->balanceMaxShift
            );

            $pool->scale(
                min(
                    $totalProcessCount + $maxUpShift,
                    max($supervisor->options->minProcesses, $supervisor->options->maxProcesses - (($supervisor->processPools->count() - 1) * $supervisor->options->minProcesses)),
                    $desiredProcessCount
                )
            );
        } elseif ($desiredProcessCount < $totalProcessCount) {
            $maxDownShift = min(
                $supervisor->totalProcessCount() - $supervisor->options->minProcesses,
                $supervisor->options->balanceMaxShift
            );

            $pool->scale(
                max(
                    $totalProcessCount - $maxDownShift,
                    $supervisor->options->minProcesses,
                    $desiredProcessCount
                )
            );
        }
    }
}
