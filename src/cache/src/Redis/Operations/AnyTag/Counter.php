<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_diff;
use function array_map;
use function assert;
use function ceil;
use function is_array;
use function is_int;
use function is_object;

abstract class Counter
{
    protected const string SCRIPT = <<<'LUA'
        local key, tagsKey = KEYS[1], KEYS[2]
        local amount, prefix, registry, rawKey, suffix = unpack(ARGV, 1, 5)
        local oldTags = redis.call('SMEMBERS', tagsKey)

        -- Keep both the argument and the result out of Lua's floating-point numbers.
        local result = redis.pcall(command, key, amount)
        if type(result) == 'table' then
            if result.err == 'ERR value is not an integer or out of range'
                or result.err == 'ERR increment or decrement would overflow'
                or result.err == 'ERR decrement would overflow' then
                return false
            end
            return result
        end
        local expiresAt = redis.call('PEXPIRETIME', key)
        local score = expiresAt > 0 and math.ceil(expiresAt / 1000) or 253402300799

        local wanted = {}
        for i = 6, #ARGV do
            wanted[ARGV[i]] = true
        end

        for _, tag in ipairs(oldTags) do
            if not wanted[tag] then
                redis.call('HDEL', prefix .. tag .. suffix, rawKey)
            end
        end

        redis.call('DEL', tagsKey)
        if #ARGV >= 6 then
            for first = 6, #ARGV, 1000 do
                redis.call('SADD', tagsKey, unpack(ARGV, first, math.min(first + 999, #ARGV)))
            end
            if expiresAt > 0 then
                redis.call('PEXPIREAT', tagsKey, expiresAt)
            end
        end

        for tag in pairs(wanted) do
            local hash = prefix .. tag .. suffix
            if expiresAt > 0 then
                redis.call('HSETEX', hash, 'PXAT', expiresAt, 'FIELDS', 1, rawKey, '1')
            else
                redis.call('HSET', hash, rawKey, '1')
            end
            redis.call('ZADD', registry, 'GT', score, tag)
        end

        return redis.call('GET', key)
        LUA;

    /**
     * Create a tagged counter operation.
     */
    public function __construct(
        protected readonly StoreContext $context,
    ) {
    }

    /**
     * Update the counter and read its deadline in one transaction.
     *
     * Update the tags separately because their keys can live in other slots.
     *
     * @param array<int, int|string> $tags
     * @param 'decrBy'|'incrBy' $method
     */
    protected function executeCluster(string $key, int $value, array $tags, string $method): int|false
    {
        $tags = array_map(strval(...), $tags);

        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tags, $method) {
            $tagsKey = $this->context->reverseIndexKey($key);
            $oldTags = $connection->smembers($tagsKey);

            if (! is_array($oldTags)) {
                return false;
            }

            $cacheKey = $this->context->prefix() . $key;
            $multi = $connection->multi();
            assert(is_object($multi));
            $multi->{$method}($cacheKey, $value);
            $multi->pexpiretime($cacheKey);
            $results = $multi->exec();

            if (! is_array($results) || ! is_int($results[0] ?? null) || ! is_int($results[1] ?? null)) {
                return false;
            }

            [$newValue, $expiresAt] = $results;

            $multi = $connection->multi();
            assert(is_object($multi));
            $multi->del($tagsKey);

            if ($tags !== []) {
                $multi->sadd($tagsKey, ...$tags);

                if ($expiresAt > 0) {
                    $multi->pexpireAt($tagsKey, $expiresAt);
                }
            }

            $multi->exec();

            foreach (array_diff($oldTags, $tags) as $tag) {
                $connection->hdel($this->context->tagHashKey((string) $tag), $key);
            }

            if ($tags !== []) {
                $score = $expiresAt > 0 ? (int) ceil($expiresAt / 1000) : StoreContext::MAX_EXPIRY;
                $members = [];

                foreach ($tags as $tag) {
                    $hash = $this->context->tagHashKey($tag);

                    if ($expiresAt > 0) {
                        $connection->hsetex($hash, [$key => StoreContext::TAG_FIELD_VALUE], ['PXAT' => $expiresAt]);
                    } else {
                        $connection->hSet($hash, $key, StoreContext::TAG_FIELD_VALUE);
                    }

                    $members[] = $score;
                    $members[] = $tag;
                }

                $connection->zadd($this->context->registryKey(), ['GT'], ...$members);
            }

            return $newValue;
        });
    }

    /**
     * Update the counter and its tag memberships in one Redis script.
     *
     * @param array<int, int|string> $tags
     */
    protected function executeUsingLua(string $key, int $value, array $tags, string $script): int|false
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $value, $tags, $script) {
            $result = $connection->evalWithShaCache(
                $script,
                [$this->context->prefix() . $key, $this->context->reverseIndexKey($key)],
                [
                    $value,
                    $this->context->fullTagPrefix($connection),
                    $this->context->fullRegistryKey($connection),
                    $key,
                    $this->context->tagHashSuffix(),
                    ...$tags,
                ],
            );

            return $result === false ? false : (int) $result;
        });
    }
}
