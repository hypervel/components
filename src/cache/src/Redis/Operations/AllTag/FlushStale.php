<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AllTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Redis;

use function Hypervel\Support\now;

/**
 * Flushes stale entries from tag sorted sets.
 *
 * Uses ZREMRANGEBYSCORE to remove entries whose TTL timestamps have passed.
 * This is a cleanup operation that can be called on specific tags via
 * Cache::tags(['users'])->flushStale() or globally via the prune command.
 *
 * Entries with score -1 (forever items) are never flushed.
 */
class FlushStale
{
    /**
     * Create a new flush-stale operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Flush stale entries from the given tag sorted sets.
     *
     * Removes entries with TTL scores between 0 and current timestamp.
     * Entries with score -1 (forever items) are not affected.
     *
     * In cluster mode, uses sequential commands since RedisCluster
     * doesn't support pipeline mode and tags may be in different slots.
     *
     * @param array<int, string> $tagIds Array of tag identifiers (e.g., "_all:tag:users:entries")
     */
    public function execute(array $tagIds): void
    {
        if (empty($tagIds)) {
            return;
        }

        // Cluster mode: RedisCluster doesn't support pipeline, and tags
        // may be in different slots requiring sequential commands
        if ($this->context->isCluster()) {
            $this->executeCluster($tagIds);
            return;
        }

        $this->executePipeline($tagIds);
    }

    /**
     * Execute using pipeline for standard Redis (non-cluster).
     *
     * @param array<int, string> $tagIds
     */
    private function executePipeline(array $tagIds): void
    {
        $this->context->withConnection(function (RedisConnection $connection) use ($tagIds): void {
            $prefix = $this->context->prefix();
            $timestamp = (string) now()->getTimestamp();

            $this->context->pipeline($connection, function (Redis $pipeline) use ($prefix, $tagIds, $timestamp): void {
                foreach ($tagIds as $tagId) {
                    $pipeline->zRemRangeByScore(
                        $prefix . $tagId,
                        '0',
                        $timestamp
                    );
                }
            });
        });
    }

    /**
     * Execute sequentially for Redis Cluster.
     *
     * @param array<int, string> $tagIds
     */
    private function executeCluster(array $tagIds): void
    {
        $this->context->withConnection(function (RedisConnection $connection) use ($tagIds): void {
            $prefix = $this->context->prefix();
            $timestamp = (string) now()->getTimestamp();

            foreach ($tagIds as $tagId) {
                $connection->zRemRangeByScore(
                    $prefix . $tagId,
                    '0',
                    $timestamp
                );
            }
        });
    }
}
