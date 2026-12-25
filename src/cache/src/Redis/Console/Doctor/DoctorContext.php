<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor;

use Hypervel\Cache\NamespacedTaggedCache;
use Hypervel\Cache\Redis\Console\Concerns\CleansUpRedisData;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\TagMode;
use Hypervel\Redis\RedisProxy;
use LogicException;

use function is_array;

/**
 * Context object holding shared state for Doctor checks.
 *
 * Bundles all dependencies needed by functional checks to avoid
 * passing many parameters to each check's run() method.
 */
final class DoctorContext
{
    use CleansUpRedisData;

    /**
     * Unique prefix to prevent collision with production data.
     * Mode-agnostic - just identifies doctor test data.
     */
    private const string TEST_PREFIX = '_doctor:test:';

    /**
     * Create a new doctor context instance.
     */
    public function __construct(
        public readonly Repository $cache,
        public readonly RedisStore $store,
        public readonly RedisProxy $redis,
        public readonly string $cachePrefix,
        public readonly string $storeName,
    ) {
    }

    /**
     * Get a value prefixed with the unique doctor test prefix.
     * Used for both cache keys and tag names to ensure complete isolation from production data.
     */
    public function prefixed(string $value): string
    {
        return self::TEST_PREFIX . $value;
    }

    /**
     * Get the full Redis key for a tag hash/ZSET.
     *
     * Format: "{cachePrefix}_any:tag:{tagName}:entries" or "{cachePrefix}_all:tag:{tagName}:entries"
     */
    public function tagHashKey(string $tag): string
    {
        return $this->store->getContext()->tagHashKey($tag);
    }

    /**
     * Read a single hash field's TTL or return false if Redis refused the command.
     */
    public function hashFieldTtl(string $hash, string $field): int|false
    {
        $reply = $this->redis->httl($hash, [$field]);

        return is_array($reply) ? $reply[0] : false;
    }

    /**
     * Compute the namespaced key for a tagged cache item in all mode.
     *
     * In all mode, cache keys are prefixed with xxh128 of tag IDs in the requested order.
     * Format: "{xxh128}:{key}"
     *
     * @param array<string> $tags The tag names
     * @param string $key The cache key
     * @return string The namespaced key
     */
    public function namespacedKey(array $tags, string $key): string
    {
        $taggedCache = $this->cache->tags($tags);

        if (! $taggedCache instanceof NamespacedTaggedCache) {
            throw new LogicException('Namespaced keys are only available for namespaced tagged caches.');
        }

        return $taggedCache->taggedItemKey($key);
    }

    /**
     * Get the test prefix constant for cleanup operations.
     */
    public function getTestPrefix(): string
    {
        return self::TEST_PREFIX;
    }

    /**
     * Check if the store is configured for 'any' tag mode.
     * In this mode, flushing any matching tag removes the item.
     */
    public function isAnyMode(): bool
    {
        return $this->store->getTagMode() === TagMode::Any;
    }

    /**
     * Check if the store is configured for 'all' tag mode.
     * In this mode, items must match all specified tags.
     */
    public function isAllMode(): bool
    {
        return $this->store->getTagMode() === TagMode::All;
    }

    /**
     * Get the current tag mode.
     */
    public function getTagMode(): TagMode
    {
        return $this->store->getTagMode();
    }

    /**
     * Get the current tag mode as a string value.
     */
    public function getTagModeValue(): string
    {
        return $this->store->getTagMode()->value;
    }

    /**
     * Get the cache prefix.
     */
    public function getCachePrefix(): string
    {
        return $this->cachePrefix;
    }
}
