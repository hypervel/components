<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Repositories;

use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Lock;
use Hypervel\Horizon\LuaScripts;
use Hypervel\Horizon\WaitTimeCalculator;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;
use RedisException;
use stdClass;

use function abs;
use function is_array;
use function json_decode;
use function json_encode;
use function max;
use function preg_match;
use function round;
use function sort;

class RedisMetricsRepository implements MetricsRepository
{
    /**
     * Create a new repository instance.
     */
    public function __construct(
        public Redis $redis
    ) {
    }

    /**
     * Get all of the class names that have metrics measurements.
     */
    public function measuredJobs(): array
    {
        return $this->measuredNames('measured_jobs', '/job:(.*)$/');
    }

    /**
     * Get all of the queues that have metrics measurements.
     */
    public function measuredQueues(): array
    {
        return $this->measuredNames('measured_queues', '/queue:(.*)$/');
    }

    /**
     * Get the measured names without their Redis key prefixes.
     *
     * @return list<string>
     */
    private function measuredNames(string $key, string $pattern): array
    {
        $members = $this->connection()->ensureNotQueueing()->sMembers($key);
        if (! is_array($members)) {
            throw new RedisException('Redis SMEMBERS failed.');
        }

        $names = [];
        foreach ($members as $member) {
            $names[] = preg_match($pattern, $member, $matches) ? $matches[1] : $member;
        }
        sort($names);

        return $names;
    }

    /**
     * Get the jobs processed per minute since the last snapshot.
     */
    public function jobsProcessedPerMinute(): float
    {
        return round($this->throughput() / $this->minutesSinceLastSnapshot());
    }

    /**
     * Get the application's total throughput since the last snapshot.
     */
    public function throughput(): int
    {
        return collect($this->measuredQueues())->reduce(function ($carry, $queue) {
            return $carry + $this->connection()->ensureNotQueueing()->hGet('queue:' . $queue, 'throughput');
        }, 0);
    }

    /**
     * Get the throughput for a given job.
     */
    public function throughputForJob(string $job): int
    {
        return $this->throughputFor('job:' . $job);
    }

    /**
     * Get the throughput for a given queue.
     */
    public function throughputForQueue(string $queue): int
    {
        return $this->throughputFor('queue:' . $queue);
    }

    /**
     * Get the throughput for a given key.
     */
    protected function throughputFor(string $key): int
    {
        return (int) $this->connection()->ensureNotQueueing()->hGet($key, 'throughput');
    }

    /**
     * Get the average runtime for a given job in milliseconds.
     */
    public function runtimeForJob(string $job): float
    {
        return $this->runtimeFor('job:' . $job);
    }

    /**
     * Get the average runtime for a given queue in milliseconds.
     */
    public function runtimeForQueue(string $queue): float
    {
        return $this->runtimeFor('queue:' . $queue);
    }

    /**
     * Get the average runtime for a given key in milliseconds.
     */
    protected function runtimeFor(string $key): float
    {
        return (float) $this->connection()->ensureNotQueueing()->hGet($key, 'runtime');
    }

    /**
     * Get the queue that has the longest runtime.
     */
    public function queueWithMaximumRuntime(): ?string
    {
        return $this->queueWithMaximum('runtime');
    }

    /**
     * Get the queue that has the most throughput.
     */
    public function queueWithMaximumThroughput(): ?string
    {
        return $this->queueWithMaximum('throughput');
    }

    /**
     * Find the largest measurement in the latest queue snapshots.
     *
     * @param 'runtime'|'throughput' $metric
     */
    private function queueWithMaximum(string $metric): ?string
    {
        $maximum = 0;
        $name = null;

        foreach ($this->measuredQueues() as $queue) {
            $snapshots = $this->snapshotRange('queue:' . $queue, -1);
            if ($snapshots === []) {
                continue;
            }

            // An idle snapshot stores false, which would tie with a recorded runtime of "0".
            $value = json_decode($snapshots[0])->{$metric};
            if ($value !== false && $value >= $maximum) {
                $maximum = $value;
                $name = $queue;
            }
        }

        return $name;
    }

    /**
     * Increment the metrics information for a job.
     */
    public function incrementJob(string $job, ?float $runtime): void
    {
        $this->increment(['job:' . $job, 'measured_jobs'], $runtime);
    }

    /**
     * Increment the metrics information for a queue.
     */
    public function incrementQueue(string $queue, ?float $runtime): void
    {
        $this->increment(['queue:' . $queue, 'measured_queues'], $runtime);
    }

    /**
     * Record a completed job in both metrics groups in one Redis call.
     *
     * @internal
     */
    public function incrementQueueAndJob(string $queue, string $job, ?float $runtime): void
    {
        $this->increment(['queue:' . $queue, 'measured_queues', 'job:' . $job, 'measured_jobs'], $runtime);
    }

    /**
     * Increment the given metrics with one runtime sample.
     *
     * @param list<string> $keys
     */
    private function increment(array $keys, ?float $runtime): void
    {
        $this->connection()->evalWithShaCache(LuaScripts::updateMetrics(), $keys, [(string) ($runtime ?? 0)]);
    }

    /**
     * Get all of the snapshots for the given job.
     */
    public function snapshotsForJob(string $job): array
    {
        return $this->snapshotsFor('job:' . $job);
    }

    /**
     * Get all of the snapshots for the given queue.
     */
    public function snapshotsForQueue(string $queue): array
    {
        return $this->snapshotsFor('queue:' . $queue);
    }

    /**
     * Get all of the snapshots for the given key.
     *
     * @return list<stdClass>
     */
    protected function snapshotsFor(string $key): array
    {
        return collect($this->snapshotRange($key, 0))
            ->map(function ($snapshot) {
                return (object) json_decode($snapshot, true);
            })->values()->all();
    }

    /**
     * Read the stored snapshots from the given offset.
     *
     * @return list<string>
     */
    private function snapshotRange(string $key, int $start): array
    {
        $snapshots = $this->connection()->ensureNotQueueing()->zRange('snapshot:' . $key, $start, -1);

        if (! is_array($snapshots)) {
            throw new RedisException('Redis ZRANGE failed.');
        }

        return $snapshots;
    }

    /**
     * Store a snapshot of the metrics information.
     */
    public function snapshot(): void
    {
        collect($this->measuredJobs())->each(function ($job) {
            $this->storeSnapshotForJob($job);
        });

        collect($this->measuredQueues())->each(function ($queue) {
            $this->storeSnapshotForQueue($queue);
        });

        $this->storeSnapshotTimestamp();
    }

    /**
     * Store a snapshot for the given job.
     */
    protected function storeSnapshotForJob(string $job): void
    {
        $data = $this->baseSnapshotData($key = 'job:' . $job);

        $this->connection()->zadd(
            'snapshot:' . $key,
            $time = CarbonImmutable::now()->getTimestamp(),
            json_encode([
                'throughput' => $data['throughput'],
                'runtime' => $data['runtime'],
                'time' => $time,
            ])
        );

        $this->connection()->zRemRangeByRank(
            'snapshot:' . $key,
            0,
            -abs(1 + config()->integer(
                'horizon.metrics.trim_snapshots.job',
                24,
            ))
        );
    }

    /**
     * Store a snapshot for the given queue.
     */
    protected function storeSnapshotForQueue(string $queue): void
    {
        $data = $this->baseSnapshotData($key = 'queue:' . $queue);

        $this->connection()->zadd(
            'snapshot:' . $key,
            $time = CarbonImmutable::now()->getTimestamp(),
            json_encode([
                'throughput' => $data['throughput'],
                'runtime' => $data['runtime'],
                'wait' => app(WaitTimeCalculator::class)->calculateForQueueName($queue),
                'time' => $time,
            ])
        );

        $this->connection()->zRemRangeByRank(
            'snapshot:' . $key,
            0,
            -abs(1 + config()->integer(
                'horizon.metrics.trim_snapshots.queue',
                24,
            ))
        );
    }

    /**
     * Get the base snapshot data for a given key.
     *
     * @return array{throughput: false|string, runtime: false|string}
     */
    protected function baseSnapshotData(string $key): array
    {
        // Horizon never issues WATCH, so EXEC cannot abort this transaction.
        /** @var array{0: array{throughput: false|string, runtime: false|string}} $responses */
        $responses = $this->connection()->ensureNotQueueing()->transaction(function ($trans) use ($key) {
            $trans->hmget($key, ['throughput', 'runtime']);

            // Keep the runtime so scaling and wait times have an estimate until the next
            // job completes. Removing the throughput makes that job start a new average.
            $trans->hdel($key, 'throughput');
        });

        // A period without completed jobs only has the previous period's runtime.
        return $responses[0]['throughput'] === false
            ? ['throughput' => false, 'runtime' => false]
            : $responses[0];
    }

    /**
     * Get the number of minutes passed since the last snapshot.
     */
    protected function minutesSinceLastSnapshot(): float
    {
        $lastSnapshotAt = (int) ($this->connection()->ensureNotQueueing()->get('last_snapshot_at')
                                    ?: $this->storeSnapshotTimestamp());

        return max(
            (CarbonImmutable::now()->getTimestamp() - $lastSnapshotAt) / 60,
            1
        );
    }

    /**
     * Store the current timestamp as the "last snapshot timestamp".
     */
    protected function storeSnapshotTimestamp(): int
    {
        return tap(CarbonImmutable::now()->getTimestamp(), function ($timestamp) {
            $this->connection()->set('last_snapshot_at', $timestamp);
        });
    }

    /**
     * Attempt to acquire a lock to monitor the queue wait times.
     */
    public function acquireWaitTimeMonitorLock(): bool
    {
        return app(Lock::class)->get('monitor:time-to-clear');
    }

    /**
     * Clear the metrics for a key.
     */
    public function forget(string $key): void
    {
        $this->connection()->del($key);
    }

    /**
     * Delete all stored metrics information.
     */
    public function clear(): void
    {
        $this->connection()->ensureNotQueueing()->withConnection(
            function (RedisConnection $connection): void {
                $connection->del(
                    'last_snapshot_at',
                    'measured_jobs',
                    'measured_queues',
                    'metrics:snapshot',
                );

                foreach (['queue:*', 'job:*', 'snapshot:*'] as $pattern) {
                    $connection->flushByPattern($pattern);
                }
            },
            transform: false,
        );
    }

    /**
     * Get the Redis connection instance.
     */
    public function connection(): RedisProxy
    {
        return $this->redis->connection('horizon');
    }
}
