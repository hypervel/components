<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_chunk;
use function array_diff;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_unique;
use function is_array;
use function max;
use function time;

/**
 * Store multiple items in the cache with tags support.
 *
 * Publish each batch and its tag memberships together on standalone Redis.
 */
class PutMany
{
    private const int CHUNK_SIZE = 1000;

    /**
     * Create a new put many with tags operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /**
     * Execute the putMany operation.
     *
     * @param array<array-key, mixed> $values Array of key => value pairs
     * @param int $seconds TTL in seconds; values below one are stored for one second
     * @param array<int, int|string> $tags Array of tag names
     * @return bool True if successful, false on failure
     */
    public function execute(array $values, int $seconds, array $tags): bool
    {
        if (empty($values)) {
            return true;
        }

        $seconds = max(1, $seconds);

        $tags = array_unique(array_map(strval(...), $tags));

        if ($this->context->isCluster()) {
            return $this->executeCluster($values, $seconds, $tags);
        }

        return $this->executeUsingLua($values, $seconds, $tags);
    }

    /**
     * Execute for cluster using sequential commands.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, string> $tags
     */
    private function executeCluster(array $values, int $seconds, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tags) {
            $prefix = $this->context->prefix();
            $registryKey = $this->context->registryKey();
            $expiry = time() + $seconds;

            foreach (array_chunk($values, self::CHUNK_SIZE, true) as $chunk) {
                // Fail the whole chunk before writing if a reverse index cannot be read.
                $oldTagsResults = [];

                foreach ($chunk as $key => $value) {
                    $oldTags = $connection->smembers($this->context->reverseIndexKey((string) $key));

                    if (! is_array($oldTags)) {
                        return false;
                    }

                    $oldTagsResults[$key] = $oldTags;
                }

                $keysToRemoveByTag = [];

                foreach ($chunk as $key => $value) {
                    $key = (string) $key;

                    foreach (array_diff($oldTagsResults[$key], $tags) as $tag) {
                        $keysToRemoveByTag[$tag][] = $key;
                    }

                    $connection->setex(
                        $prefix . $key,
                        $seconds,
                        $this->serialization->serialize($connection, $value)
                    );

                    $tagsKey = $this->context->reverseIndexKey($key);

                    // Use multi() for reverse index updates (same slot)
                    $multi = $connection->multi();
                    $multi->del($tagsKey); // Clear old tags

                    if (! empty($tags)) {
                        $multi->sadd($tagsKey, ...$tags);
                        $multi->expire($tagsKey, $seconds);
                    }

                    $multi->exec();
                }

                foreach ($keysToRemoveByTag as $tag => $keys) {
                    $tag = (string) $tag;
                    $connection->hdel($this->context->tagHashKey($tag), ...$keys);
                }

                if ($tags !== []) {
                    $fields = array_fill_keys(array_keys($chunk), StoreContext::TAG_FIELD_VALUE);
                    $zaddArgs = [];

                    foreach ($tags as $tag) {
                        $connection->hsetex($this->context->tagHashKey($tag), $fields, ['EX' => $seconds]);
                        $zaddArgs[] = $expiry;
                        $zaddArgs[] = $tag;
                    }

                    $connection->zadd($registryKey, ['GT'], ...$zaddArgs);
                }
            }

            return true;
        });
    }

    /**
     * Store raw tag names to match single writes even with native serialization.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, string> $tags
     */
    private function executeUsingLua(array $values, int $seconds, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tags): bool {
            $tagPrefix = $this->context->fullTagPrefix($connection);
            $registry = $this->context->fullRegistryKey($connection);

            foreach (array_chunk($values, self::CHUNK_SIZE, true) as $chunk) {
                $keys = array_map(strval(...), array_keys($chunk));
                $result = $connection->evalWithShaCache(
                    $this->storeWithTagsScript(),
                    [
                        ...$this->context->prefixedKeys($keys),
                        ...array_map($this->context->reverseIndexKey(...), $keys),
                    ],
                    [
                        $seconds, $tagPrefix, $this->context->tagHashSuffix(), $registry, time() + $seconds,
                        ...$keys,
                        ...$this->serialization->serializeManyForLua($connection, $chunk),
                        ...$tags,
                    ],
                );

                if (! $result) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Get the script for replacing a batch of values and their memberships.
     *
     * KEYS contains the value keys followed by their reverse indexes. After the
     * five fixed arguments come the logical keys, packed values and tag names.
     */
    private function storeWithTagsScript(): string
    {
        return <<<'LUA'
            local n = #KEYS / 2
            local ttl, prefix, suffix, registry, expiry = unpack(ARGV, 1, 5)
            local tags, wanted, removals, fields = {}, {}, {}, {}

            for i = 6 + 2 * n, #ARGV do
                wanted[ARGV[i]] = true
                tags[#tags + 1] = ARGV[i]
            end

            -- Read every reverse index before changing anything in this chunk.
            for i = 1, n do
                local old = redis.pcall('SMEMBERS', KEYS[n + i])
                if old.err then return 0 end

                for _, tag in ipairs(old) do
                    if not wanted[tag] then
                        local keys = removals[tag] or {}
                        keys[#keys + 1] = ARGV[5 + i]
                        removals[tag] = keys
                    end
                end
            end

            local function write(...)
                local result = redis.pcall(...)
                return type(result) ~= 'table' or not result.err
            end

            for i = 1, n do
                local index = KEYS[n + i]
                if not write('SETEX', KEYS[i], ttl, ARGV[5 + n + i]) then return 0 end
                if not write('DEL', index) then return 0 end

                if #tags > 0 then
                    for first = 1, #tags, 1000 do
                        if not write('SADD', index, unpack(tags, first, math.min(first + 999, #tags))) then return 0 end
                    end
                    if not write('EXPIRE', index, ttl) then return 0 end
                    fields[#fields + 1] = ARGV[5 + i]
                    fields[#fields + 1] = '1'
                end
            end

            for tag, keys in pairs(removals) do
                if not write('HDEL', prefix .. tag .. suffix, unpack(keys)) then return 0 end
            end

            for _, tag in ipairs(tags) do
                if not write('HSETEX', prefix .. tag .. suffix, 'EX', ttl, 'FIELDS', n, unpack(fields)) then return 0 end
                if not write('ZADD', registry, 'GT', expiry, tag) then return 0 end
            end

            return 1
            LUA;
    }
}
