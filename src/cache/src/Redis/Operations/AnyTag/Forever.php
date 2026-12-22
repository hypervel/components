<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_diff;
use function array_map;
use function is_array;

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
        if ($this->context->isCluster()) {
            return $this->executeCluster($key, $value, $tags);
        }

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

            $tagsKey = $this->context->reverseIndexKey($key);
            $oldTags = $connection->smembers($tagsKey);

            if (! is_array($oldTags)) {
                return false;
            }

            if (! $connection->set($prefix . $key, $this->serialization->serialize($connection, $value))) {
                return false;
            }

            $indexed = ClusterTagIndex::replace($connection, $tagsKey, $tags, null);
            foreach (array_diff($oldTags, $tags) as $tag) {
                $connection->hdel($this->context->tagHashKey((string) $tag), $key);
            }

            return ClusterTagIndex::publish($this->context, $connection, [$key], $tags, null) && $indexed;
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
