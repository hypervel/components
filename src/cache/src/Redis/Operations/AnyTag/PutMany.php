<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Redis;

use function array_chunk;
use function array_diff;
use function array_fill_keys;
use function in_array;
use function is_array;
use function max;
use function time;

/**
 * Store multiple items in the cache with tags support.
 *
 * Efficiently stores many items in a single pipelined operation,
 * handling tag assignment and cleanup for all items.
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

        // 1. Cluster Mode: Must use sequential commands
        if ($this->context->isCluster()) {
            return $this->executeCluster($values, $seconds, $tags);
        }

        // 2. Standard Mode: Use Pipeline
        return $this->executeUsingPipeline($values, $seconds, $tags);
    }

    /**
     * Execute for cluster using sequential commands.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, int|string> $tags
     */
    private function executeCluster(array $values, int $seconds, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tags) {
            $prefix = $this->context->prefix();
            $registryKey = $this->context->registryKey();
            $expiry = time() + $seconds;

            foreach (array_chunk($values, self::CHUNK_SIZE, true) as $chunk) {
                // Step 1: Retrieve old tags for all keys in the chunk
                $oldTagsResults = [];

                foreach ($chunk as $key => $value) {
                    $oldTagsResults[] = $connection->smembers($this->context->reverseIndexKey($key));
                }

                // Step 2: Prepare updates
                $keysByNewTag = [];
                $keysToRemoveByTag = [];

                $i = 0;

                foreach ($chunk as $key => $value) {
                    $oldTags = $oldTagsResults[$i] ?? [];
                    ++$i;

                    // Calculate tags to remove (Old Tags - New Tags)
                    $tagsToRemove = array_diff($oldTags, $tags);

                    foreach ($tagsToRemove as $tag) {
                        $keysToRemoveByTag[$tag][] = $key;
                    }

                    // 1. Store the actual cache value
                    $connection->setex(
                        $prefix . $key,
                        $seconds,
                        $this->serialization->serialize($connection, $value)
                    );

                    // 2. Store reverse index of tags for this key
                    $tagsKey = $this->context->reverseIndexKey($key);

                    // Use multi() for reverse index updates (same slot)
                    $multi = $connection->multi();
                    $multi->del($tagsKey); // Clear old tags

                    if (! empty($tags)) {
                        $multi->sadd($tagsKey, ...$tags);
                        $multi->expire($tagsKey, $seconds);
                    }

                    $multi->exec();

                    // Collect keys for batch tag update (New Tags)
                    foreach ($tags as $tag) {
                        $keysByNewTag[$tag][] = $key;
                    }
                }

                // 3. Batch remove from old tags
                foreach ($keysToRemoveByTag as $tag => $keys) {
                    $tag = (string) $tag;
                    $connection->hdel($this->context->tagHashKey($tag), ...$keys);
                }

                // 4. Batch update new tag hashes
                //
                // Hash field names are the logical cache key only — the
                // store prefix is already on the hash's own Redis key path
                // (via tagHashKey) and is re-applied by readers
                // (Flush/Prune). Avoids duplicating the prefix in every
                // field.
                foreach ($keysByNewTag as $tag => $keys) {
                    $tag = (string) $tag;
                    $tagHashKey = $this->context->tagHashKey($tag);

                    $fields = array_fill_keys($keys, StoreContext::TAG_FIELD_VALUE);

                    $connection->hsetex($tagHashKey, $fields, ['EX' => $seconds]);
                }

                // 5. Batch update Registry (Same slot, single command optimization)
                if (! empty($keysByNewTag)) {
                    $zaddArgs = [];

                    foreach ($keysByNewTag as $tag => $keys) {
                        $zaddArgs[] = $expiry;
                        $zaddArgs[] = (string) $tag;
                    }

                    $connection->zadd($registryKey, ['GT'], ...$zaddArgs);
                }
            }

            return true;
        });
    }

    /**
     * Execute using Pipeline.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, int|string> $tags
     */
    private function executeUsingPipeline(array $values, int $seconds, array $tags): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tags) {
            $prefix = $this->context->prefix();
            $registryKey = $this->context->registryKey();
            $expiry = time() + $seconds;

            foreach (array_chunk($values, self::CHUNK_SIZE, true) as $chunk) {
                // Step 1: Retrieve old tags for all keys in the chunk
                $oldTagsResults = $this->context->pipeline($connection, function (Redis $pipeline) use ($chunk): void {
                    foreach ($chunk as $key => $value) {
                        $pipeline->smembers($this->context->reverseIndexKey($key));
                    }
                });

                // A failed read is not an empty tag list; writing on it would leave stale tag entries.
                if (! is_array($oldTagsResults) || in_array(false, $oldTagsResults, true)) {
                    return false;
                }

                $results = $this->context->pipeline($connection, function (Redis $pipeline) use ($chunk, $oldTagsResults, $tags, $prefix, $seconds, $connection, $registryKey, $expiry): void {
                    // Step 2: Prepare updates
                    $keysByNewTag = [];
                    $keysToRemoveByTag = [];

                    $i = 0;

                    foreach ($chunk as $key => $value) {
                        $oldTags = $oldTagsResults[$i];
                        ++$i;

                        // Calculate tags to remove (Old Tags - New Tags)
                        $tagsToRemove = array_diff($oldTags, $tags);

                        foreach ($tagsToRemove as $tag) {
                            $keysToRemoveByTag[$tag][] = $key;
                        }

                        // 1. Store the actual cache value
                        $pipeline->setex(
                            $prefix . $key,
                            $seconds,
                            $this->serialization->serialize($connection, $value)
                        );

                        // 2. Store reverse index of tags for this key
                        $tagsKey = $this->context->reverseIndexKey($key);
                        $pipeline->del($tagsKey); // Clear old tags

                        if (! empty($tags)) {
                            $pipeline->sadd($tagsKey, ...$tags);
                            $pipeline->expire($tagsKey, $seconds);
                        }

                        // Collect keys for batch tag update (New Tags)
                        foreach ($tags as $tag) {
                            $keysByNewTag[$tag][] = $key;
                        }
                    }

                    // 3. Batch remove from old tags
                    foreach ($keysToRemoveByTag as $tag => $keys) {
                        $tag = (string) $tag;
                        $pipeline->hdel($this->context->tagHashKey($tag), ...$keys);
                    }

                    // 4. Batch update new tag hashes
                    //
                    // Hash field names are the logical cache key only — the
                    // store prefix is already on the hash's own Redis key path
                    // (via tagHashKey) and is re-applied by readers
                    // (Flush/Prune). Avoids duplicating the prefix in every
                    // field.
                    foreach ($keysByNewTag as $tag => $keys) {
                        $tag = (string) $tag;
                        $tagHashKey = $this->context->tagHashKey($tag);

                        $fields = array_fill_keys($keys, StoreContext::TAG_FIELD_VALUE);

                        $pipeline->hsetex($tagHashKey, $fields, ['EX' => $seconds]);
                    }

                    // Update Registry in batch
                    if (! empty($keysByNewTag)) {
                        $zaddArgs = [];

                        foreach ($keysByNewTag as $tag => $keys) {
                            $zaddArgs[] = $expiry;
                            $zaddArgs[] = (string) $tag;
                        }

                        $pipeline->zadd($registryKey, ['GT'], ...$zaddArgs);
                    }
                });

                if (! is_array($results) || in_array(false, $results, true)) {
                    return false;
                }
            }

            return true;
        });
    }
}
