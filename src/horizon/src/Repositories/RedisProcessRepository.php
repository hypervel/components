<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Repositories;

use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Horizon\Contracts\ProcessRepository;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;

use function array_diff;
use function array_filter;
use function array_keys;

class RedisProcessRepository implements ProcessRepository
{
    use UsesClusterAwarePipeline;

    /**
     * Create a new repository instance.
     *
     * @param Redis $redis the Redis connection instance
     */
    public function __construct(
        public Redis $redis
    ) {
    }

    /**
     * Get all of the orphan process IDs and the times they were observed.
     */
    public function allOrphans(string $master): array
    {
        // @phpstan-ignore return.type (the immediate reply maps process IDs to timestamps)
        return $this->connection()->ensureNotQueueing()->hGetAll(
            "{$master}:orphans"
        );
    }

    /**
     * Record the given process IDs as orphaned.
     */
    public function orphaned(string $master, array $processIds): void
    {
        $time = CarbonImmutable::now()->getTimestamp();

        // @phpstan-ignore argument.type (HKEYS requires an immediate reply and array_diff rejects a failure)
        $shouldRemove = array_diff($this->connection()->ensureNotQueueing()->hKeys(
            $key = "{$master}:orphans"
        ), $processIds);

        if (! empty($shouldRemove)) {
            $this->connection()->hDel($key, ...$shouldRemove);
        }

        $this->pipeline(function ($pipe) use ($key, $time, $processIds) {
            foreach ($processIds as $processId) {
                $pipe->hSetNx($key, (string) $processId, $time);
            }
        });
    }

    /**
     * Get the process IDs orphaned for at least the given number of seconds.
     */
    public function orphanedFor(string $master, int $seconds): array
    {
        $expiresAt = CarbonImmutable::now()->getTimestamp() - $seconds;

        return array_keys(array_filter(
            $this->allOrphans($master),
            static fn ($recordedAt) => $expiresAt > $recordedAt,
        ));
    }

    /**
     * Remove the given process IDs from the orphan list.
     */
    public function forgetOrphans(string $master, array $processIds): void
    {
        $this->connection()->hDel(
            "{$master}:orphans",
            ...$processIds
        );
    }

    /**
     * Get the Redis connection instance.
     */
    protected function connection(): RedisProxy
    {
        return $this->redis->connection('horizon');
    }
}
