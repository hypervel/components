<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Repositories;

use Closure;
use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\LuaScripts;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Redactor;
use stdClass;
use Throwable;

use function array_any;
use function array_combine;
use function array_shift;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function method_exists;
use function microtime;
use function strlen;

class RedisJobRepository implements JobRepository
{
    use UsesClusterAwarePipeline;

    public const int DEFAULT_RECENT_JOB_RETENTION = 60;

    public const int DEFAULT_FAILED_JOB_RETENTION = 10_080;

    public const int DEFAULT_MONITORED_JOB_RETENTION = 10_080;

    // For large jobs, copying the fields through Lua costs more than the round trips it saves.
    private const int MAX_CLUSTER_SCRIPT_FIELD_BYTES = 65_536;

    /**
     * The keys stored on the job hashes.
     *
     * @var list<string>
     */
    public array $keys = [
        'id', 'connection', 'queue', 'name', 'status', 'payload',
        'exception', 'context', 'failed_at', 'completed_at', 'retried_by',
        'reserved_at', 'delay',
    ];

    /**
     * The number of minutes until recently failed jobs should be purged.
     */
    public int $recentFailedJobExpires;

    /**
     * The number of minutes until recent jobs should be purged.
     */
    public int $recentJobExpires;

    /**
     * The number of minutes until pending jobs should be purged.
     */
    public int $pendingJobExpires;

    /**
     * The number of minutes until completed and silenced jobs should be purged.
     */
    public int $completedJobExpires;

    /**
     * The number of minutes until failed jobs should be purged.
     */
    public int $failedJobExpires;

    /**
     * The number of minutes until monitored jobs should be purged.
     */
    public int $monitoredJobExpires;

    /**
     * Create a new repository instance.
     */
    public function __construct(
        public Redis $redis,
        private readonly Redactor $redactor,
    ) {
        $this->recentJobExpires = config()->integer('horizon.trim.recent', self::DEFAULT_RECENT_JOB_RETENTION);
        $this->pendingJobExpires = config()->integer('horizon.trim.pending', 60);
        $this->completedJobExpires = config()->integer('horizon.trim.completed', 60);
        $this->failedJobExpires = config()->integer('horizon.trim.failed', self::DEFAULT_FAILED_JOB_RETENTION);
        $this->recentFailedJobExpires = config()->integer('horizon.trim.recent_failed', $this->failedJobExpires);
        $this->monitoredJobExpires = config()->integer('horizon.trim.monitored', self::DEFAULT_MONITORED_JOB_RETENTION);
    }

    /**
     * Get the next job ID that should be assigned.
     */
    public function nextJobId(): string
    {
        // @phpstan-ignore cast.string (INCR requires an immediate reply)
        return (string) $this->connection()->ensureNotQueueing()->incr('job_id');
    }

    /**
     * Get the total count of recent jobs.
     */
    public function totalRecent(): int
    {
        // @phpstan-ignore return.type (the count requires an immediate integer reply)
        return $this->connection()->ensureNotQueueing()->zCard('recent_jobs');
    }

    /**
     * Get the total count of failed jobs.
     */
    public function totalFailed(): int
    {
        // @phpstan-ignore return.type (the count requires an immediate integer reply)
        return $this->connection()->ensureNotQueueing()->zCard('failed_jobs');
    }

    /**
     * Get a chunk of recent jobs.
     */
    public function getRecent(?int $afterIndex = null): Collection
    {
        return $this->getJobsByType('recent_jobs', $afterIndex);
    }

    /**
     * Get a chunk of failed jobs.
     */
    public function getFailed(?int $afterIndex = null): Collection
    {
        return $this->getJobsByType('failed_jobs', $afterIndex);
    }

    /**
     * Get a chunk of pending jobs.
     */
    public function getPending(?int $afterIndex = null): Collection
    {
        return $this->getJobsByType('pending_jobs', $afterIndex);
    }

    /**
     * Get a chunk of completed jobs.
     */
    public function getCompleted(?int $afterIndex = null): Collection
    {
        return $this->getJobsByType('completed_jobs', $afterIndex);
    }

    /**
     * Get a chunk of silenced jobs.
     */
    public function getSilenced(?int $afterIndex = null): Collection
    {
        return $this->getJobsByType('silenced_jobs', $afterIndex);
    }

    /**
     * Get the count of recent jobs.
     */
    public function countRecent(): int
    {
        return $this->countJobsByType('recent_jobs');
    }

    /**
     * Get the count of failed jobs.
     */
    public function countFailed(): int
    {
        return $this->countJobsByType('failed_jobs');
    }

    /**
     * Get the count of pending jobs.
     */
    public function countPending(): int
    {
        return $this->countJobsByType('pending_jobs');
    }

    /**
     * Get the count of completed jobs.
     */
    public function countCompleted(): int
    {
        return $this->countJobsByType('completed_jobs');
    }

    /**
     * Get the count of silenced jobs.
     */
    public function countSilenced(): int
    {
        return $this->countJobsByType('silenced_jobs');
    }

    /**
     * Get the count of the recently failed jobs.
     */
    public function countRecentlyFailed(): int
    {
        return $this->countJobsByType('recent_failed_jobs');
    }

    /**
     * Get a chunk of jobs from the given type set.
     *
     * @return Collection<int, stdClass>
     */
    protected function getJobsByType(string $type, ?int $afterIndex): Collection
    {
        $afterIndex = $afterIndex === null ? -1 : $afterIndex;

        // @phpstan-ignore argument.type (ZRANGE without scores returns a list of IDs)
        return $this->getJobs($this->connection()->ensureNotQueueing()->zRange(
            $type,
            $afterIndex + 1,
            $afterIndex + 50
        ), $afterIndex + 1);
    }

    /**
     * Get the number of jobs in a given type set.
     */
    protected function countJobsByType(string $type): int
    {
        $minutes = $this->minutesForType($type);

        // @phpstan-ignore return.type (the count requires an immediate integer reply)
        return $this->connection()->ensureNotQueueing()->zcount(
            $type,
            '-inf',
            -(CarbonImmutable::now()->getTimestamp() - $minutes * 60)
        );
    }

    /**
     * Get the number of minutes to count for a given type set.
     */
    protected function minutesForType(string $type): int
    {
        return match ($type) {
            'failed_jobs' => $this->failedJobExpires,
            'recent_failed_jobs' => $this->recentFailedJobExpires,
            'pending_jobs' => $this->pendingJobExpires,
            'completed_jobs' => $this->completedJobExpires,
            'silenced_jobs' => $this->completedJobExpires,
            default => $this->recentJobExpires,
        };
    }

    /**
     * Retrieve the jobs with the given IDs.
     */
    public function getJobs(array $ids, int $indexFrom = 0): Collection
    {
        $jobs = $this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hmget($id, $this->keys);
            }
        });

        return $this->indexJobs(collect($jobs)->filter(function ($job) {
            $job = is_array($job) ? array_values($job) : null;

            return is_array($job) && $job[0] !== null && $job[0] !== false;
        })->values(), $indexFrom);
    }

    /**
     * Index the given jobs from the given index.
     *
     * @param Collection<int, array<array-key, mixed>> $jobs
     * @return Collection<int, stdClass>
     */
    protected function indexJobs(Collection $jobs, int $indexFrom): Collection
    {
        return $jobs->map(function ($job) use (&$indexFrom) {
            $job = (object) array_combine($this->keys, $job);

            $job->index = $indexFrom;

            ++$indexFrom;

            return $job;
        });
    }

    /**
     * Insert the job into storage.
     */
    public function pushed(string $connection, string $queue, JobPayload $payload): void
    {
        $time = (string) microtime(true);

        $this->storeJob($payload, ['recent_jobs', 'pending_jobs'], [], [
            'id' => $payload->id(),
            'connection' => $connection,
            'queue' => $queue,
            'name' => $payload->decoded['displayName'],
            'status' => 'pending',
            'payload' => $payload->value,
            'created_at' => $time,
            'updated_at' => $time,
        ], $this->pendingJobExpires);
    }

    /**
     * Mark the job as reserved.
     */
    public function reserved(string $connection, string $queue, JobPayload $payload): void
    {
        $time = (string) microtime(true);

        $this->connection()->hmset(
            $payload->id(),
            [
                'status' => 'reserved',
                'payload' => $payload->value,
                'updated_at' => $time,
                'reserved_at' => $time,
            ]
        );
    }

    /**
     * Mark the job as released / pending.
     */
    public function released(string $connection, string $queue, JobPayload $payload, int $delay = 0): void
    {
        $this->connection()->hmset(
            $payload->id(),
            [
                'status' => 'pending',
                'payload' => $payload->value,
                'updated_at' => (string) microtime(true),
                'delay' => $delay,
            ]
        );
    }

    /**
     * Mark the job as completed and monitored.
     */
    public function remember(string $connection, string $queue, JobPayload $payload): void
    {
        $this->storeJob($payload, ['monitored_jobs'], [], [
            'id' => $payload->id(),
            'connection' => $connection,
            'queue' => $queue,
            'name' => $payload->decoded['displayName'],
            'status' => 'completed',
            'payload' => $payload->value,
            'completed_at' => (string) microtime(true),
        ], $this->monitoredJobExpires);
    }

    /**
     * Mark the given jobs as released / pending.
     */
    public function migrated(string $connection, string $queue, Collection $payloads): void
    {
        if ($payloads->isEmpty()) {
            return;
        }

        $this->pipeline(function ($pipe) use ($payloads) {
            foreach ($payloads as $payload) {
                $pipe->hmset(
                    $payload->id(),
                    [
                        'status' => 'pending',
                        'payload' => $payload->value,
                        'updated_at' => (string) microtime(true),
                        'delay' => 0,
                    ]
                );
            }
        });
    }

    /**
     * Handle the storage of a completed job.
     */
    public function completed(JobPayload $payload, bool $failed = false, bool $silenced = false): void
    {
        if ($payload->isRetry()) {
            $this->updateRetryInformationOnParent($payload, $failed);
        }

        $this->storeJob($payload, [$silenced ? 'silenced_jobs' : 'completed_jobs'], ['pending_jobs'], [
            'status' => 'completed',
            'completed_at' => (string) microtime(true),
        ], $this->completedJobExpires);
    }

    /**
     * Update the retry status of a job's parent.
     */
    protected function updateRetryInformationOnParent(JobPayload $payload, bool $failed): void
    {
        // @phpstan-ignore argument.type (called only for a retry)
        $this->updateRetries($payload->retryOf(), fn (array $retries) => $this->updateRetryStatus($payload, $retries, $failed));
    }

    /**
     * Update the retry status of a job in a retry array.
     *
     * @param array<int, array<string, mixed>> $retries
     * @return array<int, array<string, mixed>>
     */
    protected function updateRetryStatus(JobPayload $payload, array $retries, bool $failed): array
    {
        $id = $payload->id();
        $status = $failed ? 'failed' : 'completed';

        foreach ($retries as $index => $retry) {
            if ($retry['id'] === $id) {
                $retries[$index]['status'] = $status;

                return $retries;
            }
        }

        // A worker can finish before the publishing request records the retry.
        $retries[] = $this->newRetry($id, $status);

        return $retries;
    }

    /**
     * Delete the given monitored jobs by IDs.
     */
    public function deleteMonitored(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $expiresAt = CarbonImmutable::now()->addDays(7)->getTimestamp();

        $this->pipeline(static function ($pipe) use ($ids, $expiresAt) {
            foreach ($ids as $id) {
                $pipe->expireat($id, $expiresAt);
            }
        });
    }

    /**
     * Trim the recent job list.
     */
    public function trimRecentJobs(): void
    {
        $now = CarbonImmutable::now()->getTimestamp();

        $retention = [
            'recent_jobs' => $this->recentJobExpires,
            'recent_failed_jobs' => $this->recentFailedJobExpires,
            'pending_jobs' => $this->pendingJobExpires,
            'completed_jobs' => $this->completedJobExpires,
            'silenced_jobs' => $this->completedJobExpires,
        ];

        $this->pipeline(static function ($pipe) use ($now, $retention) {
            // Pipeline callbacks receive the native phpredis client, which requires string score bounds.
            foreach ($retention as $type => $minutes) {
                $pipe->zRemRangeByScore($type, (string) -($now - $minutes * 60), '+inf');
            }
        });
    }

    /**
     * Trim the failed job list.
     */
    public function trimFailedJobs(): void
    {
        $this->connection()->zRemRangeByScore(
            'failed_jobs',
            -(CarbonImmutable::now()->getTimestamp() - $this->failedJobExpires * 60),
            '+inf'
        );
    }

    /**
     * Trim the monitored job list.
     */
    public function trimMonitoredJobs(): void
    {
        $this->connection()->zRemRangeByScore(
            'monitored_jobs',
            -(CarbonImmutable::now()->getTimestamp() - $this->monitoredJobExpires * 60),
            '+inf'
        );
    }

    /**
     * Find a failed job by ID.
     */
    public function findFailed(string $id): ?stdClass
    {
        $attributes = $this->connection()->ensureNotQueueing()->hmget(
            $id,
            $this->keys
        );

        $job = is_array($attributes) && $attributes[0] !== null
            ? (object) array_combine($this->keys, $attributes)
            : null;

        if ($job && $job->status !== 'failed') {
            return null;
        }

        return $job;
    }

    /**
     * Mark the job as failed.
     */
    public function failed(Throwable $exception, string $connection, string $queue, JobPayload $payload): void
    {
        $this->storeJob($payload, ['failed_jobs', 'recent_failed_jobs'], ['pending_jobs', 'completed_jobs', 'silenced_jobs'], [
            'id' => $payload->id(),
            'connection' => $connection,
            'queue' => $queue,
            'name' => $payload->decoded['displayName'],
            'status' => 'failed',
            'payload' => $payload->value,
            'exception' => (string) $exception,
            'context' => method_exists($exception, 'context')
                ? json_encode($this->redactor->snapshot($exception->context()), JSON_INVALID_UTF8_SUBSTITUTE)
                : null,
            'failed_at' => (string) microtime(true),
        ], $this->failedJobExpires);
    }

    /**
     * Update the job hash, its expiration and its sorted set memberships.
     *
     * @param list<string> $addTo
     * @param list<string> $removeFrom
     * @param array<string, null|false|string> $fields
     */
    private function storeJob(JobPayload $payload, array $addTo, array $removeFrom, array $fields, int $retentionMinutes): void
    {
        $id = $payload->id();
        $expiresAt = CarbonImmutable::now()->getTimestamp() + $retentionMinutes * 60;

        // Cluster transactions wait for each command. Keep the pipeline hooks for custom repositories.
        if (static::class === self::class
            && ($redis = $this->connection())->isCluster()
            && $this->fitsInScript($fields)) {
            $redis->ensureNotQueueing()->withConnection(static function (RedisConnection $connection) use ($id, $addTo, $removeFrom, $fields, $expiresAt): void {
                $values = [$id, ...$fields];

                if ($connection->serialized() || $connection->compressed()) {
                    $values = $connection->pack($values);
                }

                $arguments = [array_shift($values), (string) -microtime(true), count($addTo), $expiresAt];

                foreach ($values as $name => $value) {
                    $arguments[] = $name;
                    $arguments[] = (string) $value;
                }

                $connection->evalWithShaCache(LuaScripts::storeJob(), [$id, ...$addTo, ...$removeFrom], $arguments);
            });

            return;
        }

        $this->pipeline(function ($pipe) use ($payload, $id, $addTo, $removeFrom, $fields, $expiresAt): void {
            foreach ($addTo as $key) {
                $this->storeJobReference($pipe, $key, $payload);
            }

            foreach ($removeFrom as $key) {
                $this->removeJobReference($pipe, $key, $payload);
            }

            $pipe->hmset($id, $fields);
            $pipe->expireat($id, $expiresAt);
        });
    }

    /**
     * Determine if the job fields are small enough for the Cluster script.
     *
     * @param array<string, null|false|string> $fields
     */
    private function fitsInScript(array $fields): bool
    {
        $bytes = 0;

        foreach ($fields as $value) {
            $bytes += strlen((string) $value);

            if ($bytes > self::MAX_CLUSTER_SCRIPT_FIELD_BYTES) {
                return false;
            }
        }

        return true;
    }

    /**
     * Store the look-up references for a job.
     */
    protected function storeJobReference(mixed $pipe, string $key, JobPayload $payload): void
    {
        $pipe->zadd($key, (string) -microtime(true), $payload->id());
    }

    /**
     * Remove the look-up references for a job.
     */
    protected function removeJobReference(mixed $pipe, string $key, JobPayload $payload): void
    {
        $pipe->zrem($key, $payload->id());
    }

    /**
     * Store the retry job ID on the original job record.
     */
    public function storeRetryReference(string $id, string $retryId): void
    {
        $this->updateRetries($id, function (array $retries) use ($retryId) {
            if (! array_any($retries, static fn (array $retry) => $retry['id'] === $retryId)) {
                $retries[] = $this->newRetry($retryId, 'pending');
            }

            return $retries;
        });
    }

    /**
     * Create a retry history entry.
     *
     * @return array{id: string, status: string, retried_at: int}
     */
    private function newRetry(string $id, string $status): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'retried_at' => CarbonImmutable::now()->getTimestamp(),
        ];
    }

    /**
     * Merge a retry into the failed job's history.
     *
     * @param Closure(array<int, array<string, mixed>>): array<int, array<string, mixed>> $update
     */
    private function updateRetries(string $id, Closure $update): void
    {
        $this->connection()->ensureNotQueueing()->withConnection(static function (RedisConnection $connection) use ($id, $update): void {
            $stored = '';
            $client = $connection->client();

            do {
                // @phpstan-ignore method.nonObject (a connection given to the callback is connected)
                $retries = $stored === '' ? [] : json_decode($client->_unpack($stored), true, flags: JSON_THROW_ON_ERROR);

                $stored = $connection->evalWithShaCache(LuaScripts::updateRetries(), [$id], [
                    $stored,
                    // @phpstan-ignore method.nonObject (a connection given to the callback is connected)
                    $client->_pack(json_encode($update($retries), JSON_THROW_ON_ERROR)),
                ]);
            } while (is_string($stored));
        });
    }

    /**
     * Delete a failed job by ID.
     */
    public function deleteFailed(string $id): int
    {
        // @phpstan-ignore return.type (the count requires an immediate integer reply)
        return $this->connection()->ensureNotQueueing()->zrem('failed_jobs', $id) !== 1
            ? 0
            : $this->connection()->del($id);
    }

    /**
     * Delete pending and reserved jobs for a queue, optionally on one connection.
     */
    public function purge(string $queue, ?string $connection = null): int
    {
        $count = 0;
        $cursor = 0;

        do {
            $result = $this->connection()->ensureNotQueueing()->eval(
                LuaScripts::purge(),
                2,
                'recent_jobs',
                'pending_jobs',
                config()->string('horizon.prefix'),
                $queue,
                $cursor,
                ...($connection === null ? [] : [$connection]),
            );

            $count += $result[0];
            $cursor = $result[1];
        } while ($cursor !== '0');

        return $count;
    }

    /**
     * Get the Redis connection instance.
     */
    protected function connection(): RedisProxy
    {
        return $this->redis->connection('horizon');
    }
}
