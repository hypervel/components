<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AllTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Redis;

use function is_int;

/**
 * Increment a value in the cache with all tag tracking.
 *
 * Combines the ZADD NX operations for tag tracking with INCRBY
 * in a single connection checkout for efficiency.
 *
 * Uses ZADD NX (only add if not exists) to avoid overwriting existing
 * tag entries that may have TTL information.
 */
class Increment
{
    /**
     * Score for increment operations (no TTL - persists until deleted).
     */
    private const int FOREVER_SCORE = -1;

    /**
     * Create a new increment operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Execute the increment operation with tag tracking.
     *
     * @param string $key The cache key (already namespaced by caller)
     * @param int $value The value to increment by
     * @param array<int, string> $tagIds Array of tag identifiers
     * @return false|int The new value after incrementing, or false on failure
     */
    public function execute(string $key, int $value, array $tagIds): int|false
    {
        if ($this->context->isCluster()) {
            return $this->executeCluster($key, $value, $tagIds);
        }

        return $this->executePipeline($key, $value, $tagIds);
    }

    /**
     * Execute using pipeline for standard Redis (non-cluster).
     *
     * @param array<int, string> $tagIds
     */
    private function executePipeline(string $key, int $value, array $tagIds): int|false
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tagIds): int|false {
            $prefix = $this->context->prefix();

            $results = $this->context->pipeline($connection, function (Redis $pipeline) use ($prefix, $key, $value, $tagIds): void {
                // Publish the counter before its memberships so concurrent pruning
                // cannot mistake a newly written member for an orphan.
                $pipeline->incrBy($prefix . $key, $value);

                // ZADD NX to each tag's sorted set (only add if not exists)
                foreach ($tagIds as $tagId) {
                    $pipeline->zadd($prefix . $tagId, ['NX'], self::FOREVER_SCORE, $key);
                }
            });

            // First result is the INCRBY result
            return $results[0] ?? false;
        });
    }

    /**
     * Execute using sequential commands for Redis Cluster.
     *
     * @param array<int, string> $tagIds
     */
    private function executeCluster(string $key, int $value, array $tagIds): int|false
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tagIds): int|false {
            $prefix = $this->context->prefix();

            // Publish tag memberships only after Redis confirms the counter write.
            $newValue = $connection->incrBy($prefix . $key, $value);

            if (! is_int($newValue)) {
                return false;
            }

            // ZADD NX to each tag's sorted set (sequential - cross-slot)
            foreach ($tagIds as $tagId) {
                $connection->zadd($prefix . $tagId, ['NX'], self::FOREVER_SCORE, $key);
            }

            return $newValue;
        });
    }
}
