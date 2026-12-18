<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_diff;
use function array_map;
use function is_array;

/**
 * Store an item in the cache indefinitely with tags support.
 *
 * Stores the cache key and tag hash fields without expiration (TTL = -1).
 * Items must be manually deleted or flushed via tags.
 *
 * Optimization: Uses Lua script to perform set, tag cleanup (remove from old),
 * and tag addition (add to new) in a single network round trip (1 RTT).
 */
class Forever
{
    /**
     * Create a new forever with tags operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /**
     * Execute the forever operation.
     *
     * @param string $key The cache key (without prefix)
     * @param mixed $value The value to store (will be serialized)
     * @param array<int, int|string> $tags Array of tag names (will be cast to strings)
     * @return bool True if successful, false on failure
     */
    public function execute(string $key, mixed $value, array $tags): bool
    {
        // 1. Cluster Mode: Must use sequential commands
        if ($this->context->isCluster()) {
            return $this->executeCluster($key, $value, $tags);
        }

        // 2. Standard Mode: Use Lua for atomicity and performance
        return $this->executeUsingLua($key, $value, $tags);
    }

    /**
     * Execute for cluster using sequential commands.
     *
     * @param array<int, int|string> $tags
     */
    private function executeCluster(string $key, mixed $value, array $tags): bool
    {
        $tags = array_map(strval(...), $tags);

        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tags): bool {
            $prefix = $this->context->prefix();

            // Get old tags to handle replacement correctly (remove from old, add to new)
            $tagsKey = $this->context->reverseIndexKey($key);
            $oldTags = $connection->smembers($tagsKey);

            if (! is_array($oldTags)) {
                return false;
            }

            // Store the actual cache value without expiration
            $connection->set(
                $prefix . $key,
                $this->serialization->serialize($connection, $value)
            );

            // Store reverse index of tags for this key
            // Use multi() as these keys are in the same slot
            $multi = $connection->multi();
            $multi->del($tagsKey);

            if (! empty($tags)) {
                $multi->sadd($tagsKey, ...$tags);
            }

            $multi->exec();

            // Remove item from tags it no longer belongs to
            $tagsToRemove = array_diff($oldTags, $tags);

            foreach ($tagsToRemove as $tag) {
                $tag = (string) $tag;
                $connection->hdel($this->context->tagHashKey($tag), $key);
            }

            // Calculate expiry for the registry (Year 9999)
            $expiry = StoreContext::MAX_EXPIRY;
            $registryKey = $this->context->registryKey();

            // 1. Add to each tag's hash without expiration (cross-slot, sequential)
            foreach ($tags as $tag) {
                $connection->hSet($this->context->tagHashKey($tag), $key, StoreContext::TAG_FIELD_VALUE);
                // No HEXPIRE for forever items
            }

            // 2. Update registry (same slot, single command optimization)
            if (! empty($tags)) {
                $zaddArguments = [];

                foreach ($tags as $tag) {
                    $zaddArguments[] = $expiry;
                    $zaddArguments[] = $tag;
                }

                // Update registry: ZADD with GT (greater than) to only extend expiry
                $connection->zadd($registryKey, ['GT'], ...$zaddArguments);
            }

            return true;
        });
    }

    /**
     * Execute using Lua script for performance.
     *
     * @param array<int, int|string> $tags
     */
    private function executeUsingLua(string $key, mixed $value, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tags): bool {
            $prefix = $this->context->prefix();

            $keys = [
                $prefix . $key,                        // KEYS[1]
                $this->context->reverseIndexKey($key), // KEYS[2]
            ];

            $arguments = [
                $this->serialization->serializeForLua($connection, $value), // ARGV[1]
                $this->context->fullTagPrefix($connection),                 // ARGV[2]
                $this->context->fullRegistryKey($connection),               // ARGV[3]
                $key,                                                       // ARGV[4]
                $this->context->tagHashSuffix(),                            // ARGV[5]
                ...$tags,                                                   // ARGV[6...]
            ];

            $connection->evalWithShaCache($this->storeForeverWithTagsScript(), $keys, $arguments);

            return true;
        });
    }

    /**
     * Get the Lua script for storing a value forever with tag tracking.
     *
     * KEYS[1] - The cache key (prefixed)
     * KEYS[2] - The reverse index key (tracks which tags this key belongs to)
     * ARGV[1] - Serialized value
     * ARGV[2] - Tag prefix for building tag hash keys
     * ARGV[3] - Tag registry key
     * ARGV[4] - Raw key (without prefix, for hash field name)
     * ARGV[5] - Tag hash suffix (":entries")
     * ARGV[6...] - Tag names
     */
    protected function storeForeverWithTagsScript(): string
    {
        return <<<'LUA'
            local key = KEYS[1]
            local tagsKey = KEYS[2]
            local val = ARGV[1]
            local tagPrefix = ARGV[2]
            local registryKey = ARGV[3]
            local rawKey = ARGV[4]
            local tagHashSuffix = ARGV[5]

            -- 1. Set Value
            redis.call('SET', key, val)

            -- 2. Get Old Tags
            local oldTags = redis.call('SMEMBERS', tagsKey)
            local newTagsMap = {}
            local newTagsList = {}

            for i = 6, #ARGV do
                local tag = ARGV[i]
                newTagsMap[tag] = true
                table.insert(newTagsList, tag)
            end

            -- 3. Remove from Old Tags
            for _, tag in ipairs(oldTags) do
                if not newTagsMap[tag] then
                    local tagHash = tagPrefix .. tag .. tagHashSuffix
                    redis.call('HDEL', tagHash, rawKey)
                end
            end

            -- 4. Update Reverse Index
            redis.call('DEL', tagsKey)
            if #newTagsList > 0 then
                for first = 1, #newTagsList, 1000 do
                    redis.call('SADD', tagsKey, unpack(newTagsList, first, math.min(first + 999, #newTagsList)))
                end
            end

            -- 5. Add to New Tags
            local expiry = 253402300799 -- Must match StoreContext::MAX_EXPIRY.
            for _, tag in ipairs(newTagsList) do
                local tagHash = tagPrefix .. tag .. tagHashSuffix
                redis.call('HSET', tagHash, rawKey, '1')
                redis.call('ZADD', registryKey, 'GT', expiry, tag)
            end

            return true
            LUA;
    }
}
