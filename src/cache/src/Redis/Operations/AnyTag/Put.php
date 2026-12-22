<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_diff;
use function array_map;
use function is_array;
use function max;
use function time;

class Put
{
    /**
     * Create a new put with tags operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /**
     * Execute the put operation.
     *
     * @param string $key The cache key (without prefix)
     * @param mixed $value The value to store (will be serialized)
     * @param int $seconds TTL in seconds; values below one are stored for one second
     * @param array<int, int|string> $tags Array of tag names (will be cast to strings)
     * @return bool True if successful, false on failure
     */
    public function execute(string $key, mixed $value, int $seconds, array $tags): bool
    {
        $seconds = max(1, $seconds);

        if ($this->context->isCluster()) {
            return $this->executeCluster($key, $value, $seconds, $tags);
        }

        return $this->executeUsingLua($key, $value, $seconds, $tags);
    }

    /**
     * Execute for cluster using sequential commands.
     *
     * @param array<int, int|string> $tags
     */
    private function executeCluster(string $key, mixed $value, int $seconds, array $tags): bool
    {
        $tags = array_map(strval(...), $tags);

        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $seconds, $tags): bool {
            $prefix = $this->context->prefix();

            $tagsKey = $this->context->reverseIndexKey($key);
            $oldTags = $connection->smembers($tagsKey);

            if (! is_array($oldTags)) {
                return false;
            }

            if (! $connection->setex($prefix . $key, $seconds, $this->serialization->serialize($connection, $value))) {
                return false;
            }

            $indexed = ClusterTagIndex::replace($connection, $tagsKey, $tags, $seconds);
            foreach (array_diff($oldTags, $tags) as $tag) {
                $connection->hdel($this->context->tagHashKey((string) $tag), $key);
            }

            return ClusterTagIndex::publish($this->context, $connection, [$key], $tags, $seconds) && $indexed;
        });
    }

    /**
     * Execute using Lua script for performance.
     *
     * @param array<int, int|string> $tags
     */
    private function executeUsingLua(string $key, mixed $value, int $seconds, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $seconds, $tags) {
            $prefix = $this->context->prefix();

            $keys = [
                $prefix . $key,                        // KEYS[1]
                $this->context->reverseIndexKey($key), // KEYS[2]
            ];

            $args = [
                $this->serialization->serializeForLua($connection, $value), // ARGV[1]
                $seconds,                                                   // ARGV[2]
                $this->context->fullTagPrefix($connection),                 // ARGV[3]
                $this->context->fullRegistryKey($connection),               // ARGV[4]
                time(),                                                     // ARGV[5]
                $key,                                                       // ARGV[6]
                $this->context->tagHashSuffix(),                            // ARGV[7]
                ...$tags,                                                   // ARGV[8...]
            ];

            $connection->evalWithShaCache($this->storeWithTagsScript(), $keys, $args);

            return true;
        });
    }

    /**
     * Get the Lua script for storing a value with tag tracking.
     *
     * KEYS[1] - The cache key (prefixed)
     * KEYS[2] - The reverse index key (tracks which tags this key belongs to)
     * ARGV[1] - Serialized value
     * ARGV[2] - TTL in seconds
     * ARGV[3] - Tag prefix for building tag hash keys
     * ARGV[4] - Tag registry key
     * ARGV[5] - Current timestamp
     * ARGV[6] - Raw key (without prefix, for hash field name)
     * ARGV[7] - Tag hash suffix (":entries")
     * ARGV[8...] - Tag names
     */
    protected function storeWithTagsScript(): string
    {
        return <<<'LUA'
            local key = KEYS[1]
            local tagsKey = KEYS[2]
            local val = ARGV[1]
            local ttl = ARGV[2]
            local tagPrefix = ARGV[3]
            local registryKey = ARGV[4]
            local now = ARGV[5]
            local rawKey = ARGV[6]
            local tagHashSuffix = ARGV[7]
            local expiry = now + ttl

            -- 1. Set Cache
            redis.call('SETEX', key, ttl, val)

            -- 2. Get Old Tags
            local oldTags = redis.call('SMEMBERS', tagsKey)
            local newTagsMap = {}
            local newTagsList = {}

            -- Parse new tags
            for i = 8, #ARGV do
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

            -- 4. Update Tags Key
            redis.call('DEL', tagsKey)
            if #newTagsList > 0 then
                for first = 1, #newTagsList, 1000 do
                    redis.call('SADD', tagsKey, unpack(newTagsList, first, math.min(first + 999, #newTagsList)))
                end
                redis.call('EXPIRE', tagsKey, ttl)
            end

            -- 5. Add to New Tags & Registry
            for _, tag in ipairs(newTagsList) do
                local tagHash = tagPrefix .. tag .. tagHashSuffix
                -- Use HSETEX for atomic field creation and expiration (Redis 8.0+)
                redis.call('HSETEX', tagHash, 'EX', ttl, 'FIELDS', 1, rawKey, '1')
                redis.call('ZADD', registryKey, 'GT', expiry, tag)
            end

            return true
            LUA;
    }
}
