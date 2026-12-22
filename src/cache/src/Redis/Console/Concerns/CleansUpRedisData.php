<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Concerns;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Cache\Redis\Support\TagKeyBuilder;
use Hypervel\Cache\TagMode;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;

use function array_filter;
use function str_repeat;
use function str_starts_with;

trait CleansUpRedisData
{
    /**
     * Get the cache prefix without the connection's native prefix.
     */
    abstract public function getCachePrefix(): string;

    /**
     * Find tag storage left by either mode, including interrupted comparisons.
     *
     * @return list<string>
     */
    public function getTagStoragePatterns(string $tagNamePrefix): array
    {
        $prefix = RedisPattern::escape($this->getCachePrefix());
        $tags = RedisPattern::escape($tagNamePrefix) . '*';

        return [
            $prefix . TagKeyBuilder::tagSegmentFor(TagMode::Any) . $tags,
            $prefix . TagKeyBuilder::tagSegmentFor(TagMode::All) . $tags,
        ];
    }

    /**
     * Match plain keys and the xxh128 namespace used by AllTaggedCache.
     *
     * @return list<string>
     */
    public function getCacheValuePatterns(string $keyPrefix): array
    {
        $prefix = RedisPattern::escape($this->getCachePrefix());
        $keys = RedisPattern::escape($keyPrefix) . '*';

        return [
            $prefix . $keys,
            $prefix . str_repeat('[0-9a-f]', 32) . ':' . $keys,
        ];
    }

    /**
     * Remove only this command's tags from the shared any-mode registry.
     */
    public function cleanTagRegistry(StoreContext $context, RedisConnection $connection, string $prefix): void
    {
        $registry = (new TagKeyBuilder(TagMode::Any, $context->prefix()))->registryKey();

        foreach ($context->registeredTags($connection) as $tags) {
            $matches = array_filter($tags, static fn (string $tag): bool => str_starts_with($tag, $prefix));
            if ($matches === []) {
                continue;
            }

            $remove = static fn () => $connection->zrem($registry, ...$matches);
            $removed = $connection->isCluster() ? $remove() : $connection->withoutSerializationOrCompression($remove);
            $context->countReply($connection, $removed);
        }
    }
}
