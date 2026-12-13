<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use stdClass;

use function array_keys;
use function array_values;
use function explode;
use function in_array;
use function round;

class WaitTimeCalculator
{
    /**
     * Create a new calculator instance.
     */
    public function __construct(
        public QueueFactory $queue,
        public SupervisorRepository $supervisors,
        public MetricsRepository $metrics
    ) {
    }

    /**
     * Calculate the time to clear a given queue in seconds.
     */
    public function calculateFor(string $queue): float
    {
        return array_values($this->calculate($queue))[0] ?? 0;
    }

    /**
     * Calculate the longest time to clear in seconds for the pools processing a queue name.
     *
     * Metrics identify queues by name alone, so the pools may be on any connection and may process several queues.
     */
    public function calculateForQueueName(string $queue): float
    {
        $supervisors = collect($this->supervisors->all());

        return $this->queueNames($supervisors)
            ->filter(function (string $pool) use ($queue): bool {
                return in_array($queue, explode(',', explode(':', $pool, 2)[1]), true);
            })
            ->map(function (string $pool) use ($supervisors): float {
                [$connection, $queueNames] = explode(':', $pool, 2);

                return $this->calculateTimeToClear($connection, $queueNames, $this->totalProcessesFor($supervisors, $pool));
            })
            ->max() ?? 0.0;
    }

    /**
     * Calculate the time to clear per queue in seconds.
     *
     * @return array<string, float>
     */
    public function calculate(?string $queue = null): array
    {
        $queues = $this->queueNames(
            $supervisors = collect($this->supervisors->all()),
            $queue
        );

        return $queues->mapWithKeys(function ($queue) use ($supervisors) {
            $totalProcesses = $this->totalProcessesFor($supervisors, $queue);

            [$connection, $queueName] = explode(':', $queue, 2);

            return [$queue => $this->calculateTimeToClear($connection, $queueName, $totalProcesses)];
        })->sort()->reverse()->all();
    }

    /**
     * Get all of the queue names.
     *
     * @param Collection<int, stdClass> $supervisors
     * @return Collection<int, string>
     */
    protected function queueNames(Collection $supervisors, ?string $queue = null): Collection
    {
        $queues = $supervisors->map(function ($supervisor) {
            return array_keys($supervisor->processes);
        })->collapse()->unique()->values();

        return $queue === null || $queue === ''
            ? $queues
            : $queues->intersect([$queue]);
    }

    /**
     * Get the total process count for a given queue.
     *
     * @param Collection<int, stdClass> $allSupervisors
     */
    protected function totalProcessesFor(Collection $allSupervisors, string $queue): int
    {
        return $allSupervisors->sum(function ($supervisor) use ($queue) {
            return $supervisor->processes[$queue] ?? 0;
        });
    }

    /**
     * Calculate the time to clear for the given queue in seconds distributed over the given amount of processes.
     */
    public function calculateTimeToClear(string $connection, string $queue, int $totalProcesses): float
    {
        $timeToClear = ! Str::contains($queue, ',')
            ? $this->timeToClearFor($connection, $queue)
            : collect(explode(',', $queue))->sum(function ($queueName) use ($connection) {
                return $this->timeToClearFor($connection, $queueName);
            });

        return $totalProcesses === 0
            ? round($timeToClear / 1000)
            : round(($timeToClear / $totalProcesses) / 1000);
    }

    /**
     * Get the total time to clear (in milliseconds) for a given queue.
     */
    protected function timeToClearFor(string $connection, string $queue): float
    {
        // The Queue contract's pendingSize() returns readyNow()'s count and also works for pooled connections.
        $size = $this->queue->connection($connection)->pendingSize($queue);

        return $size * $this->metrics->runtimeForQueue($queue);
    }
}
