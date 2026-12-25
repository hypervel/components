<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Repositories;

use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Horizon\Contracts\TagRepository;
use Hypervel\Redis\RedisProxy;
use RedisException;

use function array_intersect;
use function is_array;
use function microtime;
use function str_replace;

class RedisTagRepository implements TagRepository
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
     * Get the currently monitored tags.
     */
    public function monitoring(): array
    {
        // @phpstan-ignore return.type (the immediate reply is a list without scores)
        return $this->connection()->ensureNotQueueing()->sMembers('monitoring');
    }

    /**
     * Return the tags which are being monitored.
     */
    public function monitored(array $tags): array
    {
        if ($tags === []) {
            return [];
        }

        return array_intersect($tags, $this->monitoring());
    }

    /**
     * Start monitoring the given tag.
     */
    public function monitor(string $tag): void
    {
        $this->connection()->sAdd('monitoring', $tag);
    }

    /**
     * Stop monitoring the given tag.
     */
    public function stopMonitoring(string $tag): void
    {
        $this->connection()->sRem('monitoring', $tag);
    }

    /**
     * Store the tags for the given job.
     */
    public function add(string $id, array $tags): void
    {
        $this->pipeline(function ($pipe) use ($id, $tags) {
            foreach ($tags as $tag) {
                $pipe->zAdd($tag, str_replace(',', '.', (string) microtime(true)), $id);
            }
        });
    }

    /**
     * Store the tags for the given job temporarily.
     */
    public function addTemporary(int $minutes, string $id, array $tags): void
    {
        $this->pipeline(function ($pipe) use ($minutes, $id, $tags) {
            foreach ($tags as $tag) {
                $pipe->zAdd($tag, str_replace(',', '.', (string) microtime(true)), $id);

                $pipe->expire($tag, $minutes * 60);
            }
        });
    }

    /**
     * Get the number of jobs matching a given tag.
     */
    public function count(string $tag): int
    {
        // @phpstan-ignore return.type (the count requires an immediate integer reply)
        return $this->connection()->ensureNotQueueing()->zCard($tag);
    }

    /**
     * Get all of the job IDs for a given tag.
     */
    public function jobs(string $tag): array
    {
        // @phpstan-ignore return.type (the immediate reply is a list without scores)
        return $this->connection()->ensureNotQueueing()->zRange($tag, 0, -1);
    }

    /**
     * Paginate the job IDs for a given tag.
     */
    public function paginate(string $tag, int $startingAt = 0, int $limit = 25): array
    {
        $ids = $this->connection()->ensureNotQueueing()->zRevRange(
            $tag,
            $startingAt,
            $startingAt + $limit - 1
        );

        // Casting false to [false] would advance the tag cleanup cursor.
        if (! is_array($ids)) {
            throw new RedisException('Redis ZREVRANGE failed.');
        }

        $page = [];
        foreach ($ids as $id) {
            $page[$startingAt++] = $id;
        }

        return $page;
    }

    /**
     * Remove the given job IDs from the given tag.
     *
     * @param array<array-key, string>|string $tags
     * @param array<int, string>|string $ids
     */
    public function forgetJobs(array|string $tags, array|string $ids): void
    {
        $this->pipeline(function ($pipe) use ($tags, $ids) {
            foreach ((array) $tags as $tag) {
                foreach ((array) $ids as $id) {
                    $pipe->zrem($tag, $id);
                }
            }
        });
    }

    /**
     * Delete the given tag from storage.
     */
    public function forget(string $tag): void
    {
        $this->connection()->del($tag);
    }

    /**
     * Get the Redis connection instance.
     */
    protected function connection(): RedisProxy
    {
        return $this->redis->connection('horizon');
    }
}
