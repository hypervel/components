<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_fill_keys;
use function assert;
use function in_array;
use function is_array;
use function is_object;
use function time;

/**
 * @internal
 */
class ClusterTagIndex
{
    /**
     * Replace the previous tag set atomically, even if its value expired before it did.
     *
     * @param array<int, string> $tags
     */
    public static function replace(RedisConnection $connection, string $tagsKey, array $tags, ?int $seconds): bool
    {
        $multi = $connection->multi();
        assert(is_object($multi));
        $multi->del($tagsKey);

        if ($tags !== []) {
            $multi->sadd($tagsKey, ...$tags);

            if ($seconds !== null) {
                $multi->expire($tagsKey, $seconds);
            }
        }

        $results = $multi->exec();

        return is_array($results) && ! in_array(false, $results, true);
    }

    /**
     * Publish the keys that were written, finishing the other tags if one write fails.
     *
     * @param list<string> $keys
     * @param array<int, string> $tags
     */
    public static function publish(StoreContext $context, RedisConnection $connection, array $keys, array $tags, ?int $seconds): bool
    {
        if ($tags === [] || $keys === []) {
            return true;
        }

        $success = true;
        $expiry = $seconds === null ? StoreContext::MAX_EXPIRY : time() + $seconds;
        $members = [];
        $fields = $seconds === null ? [] : array_fill_keys($keys, StoreContext::TAG_FIELD_VALUE);

        foreach ($tags as $tag) {
            $hash = $context->tagHashKey($tag);

            if ($seconds === null) {
                foreach ($keys as $key) {
                    $success = $connection->hset($hash, $key, StoreContext::TAG_FIELD_VALUE) !== false && $success;
                }
            } else {
                $success = $connection->hsetex($hash, $fields, ['EX' => $seconds]) !== false && $success;
            }

            $members[] = $expiry;
            $members[] = $tag;
        }

        // GT keeps a shorter-lived item from expiring the tag early.
        return $connection->zadd($context->registryKey(), ['GT'], ...$members) !== false && $success;
    }
}
