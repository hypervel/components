<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_map;
use function array_unique;
use function count;

/**
 * Flush scanned tag members without deleting concurrently added memberships.
 *
 * A hash can still list a key after another tag flushed it. Only the current
 * reverse index can confirm that a reused key belongs to this tag.
 */
class Flush
{
    private const int CHUNK_SIZE = 1000;

    /**
     * Create a new flush operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly GetTaggedKeys $getTaggedKeys,
        private readonly RemoveEmptyTags $removeEmptyTags,
    ) {
    }

    /**
     * Execute the lazy flush.
     *
     * @param array<int, int|string> $tags Array of tag names to flush
     * @return bool True if successful, false on failure
     */
    public function execute(array $tags): bool
    {
        if ($tags === []) {
            return true;
        }

        $tags = array_unique(array_map(strval(...), $tags));
        $isCluster = $this->context->isCluster();

        // Flush one tag at a time so each chunk is only removed from the tag it was scanned
        // from. Removing every chunk from every requested tag multiplies the work by the tag
        // count and blocks Redis when many tags are flushed together.
        foreach ($tags as $tag) {
            $tagKey = $this->context->tagHashKey($tag);
            $buffer = [];

            foreach ($this->getTaggedKeys->execute($tag) as $key) {
                $buffer[] = $key;

                if (count($buffer) === self::CHUNK_SIZE) {
                    $this->flushChunk($buffer, $tag, $tagKey, $isCluster);
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                $this->flushChunk($buffer, $tag, $tagKey, $isCluster);
            }
        }

        $this->context->withConnection(
            fn (RedisConnection $connection): array => $this->removeEmptyTags->execute($connection, $tags),
        );

        return true;
    }

    /**
     * Delete a bounded chunk of values and their scanned memberships.
     *
     * @param list<string> $keys Cache keys without the store prefix
     */
    private function flushChunk(array $keys, string $tag, string $tagKey, bool $isCluster): void
    {
        $reverseIndexKeys = array_map($this->context->reverseIndexKey(...), $keys);
        $valueKeys = $this->context->prefixedKeys($keys);

        $this->context->withConnection(function (RedisConnection $connection) use ($keys, $tag, $tagKey, $reverseIndexKeys, $valueKeys, $isCluster): void {
            if ($isCluster) {
                // Remove memberships before values so racing writers leave only
                // orphaned metadata for Prune, never unindexed live values.
                $connection->hdel($tagKey, ...$keys);
                foreach ($reverseIndexKeys as $i => $index) {
                    if (! $connection->sismember($index, $tag)) {
                        unset($reverseIndexKeys[$i], $valueKeys[$i]);
                    }
                }

                if ($reverseIndexKeys !== []) {
                    $connection->del(...$reverseIndexKeys);
                    $connection->unlink(...$valueKeys);
                }

                return;
            }

            $connection->evalWithShaCache(
                $this->flushChunkScript(),
                [$tagKey, ...$reverseIndexKeys, ...$valueKeys],
                [$tag, ...$keys],
            );
        });
    }

    /**
     * Remove only scanned fields, their reverse indexes and values atomically.
     */
    protected function flushChunkScript(): string
    {
        return <<<'LUA'
            local n = #ARGV - 1
            local indexes, values = {}, {}
            for i = 2, #ARGV do
                if redis.call('SISMEMBER', KEYS[i], ARGV[1]) == 1 then
                    indexes[#indexes + 1] = KEYS[i]
                    values[#values + 1] = KEYS[n + i]
                end
            end

            redis.call('HDEL', KEYS[1], unpack(ARGV, 2))
            if #indexes > 0 then
                redis.call('DEL', unpack(indexes))
                redis.call('UNLINK', unpack(values))
            end

            return 1
            LUA;
    }
}
