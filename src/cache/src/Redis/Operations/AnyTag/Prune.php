<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use RedisClusterException;
use RedisException;

use function array_keys;
use function array_map;
use function count;
use function max;
use function time;

/**
 * Prune orphaned fields and registry entries from any-mode tag hashes.
 *
 * Lazy flush can leave hash fields behind when cache values are deleted
 * directly instead of through the tagged cache.
 */
class Prune
{
    /**
     * Default number of hash fields to process per HSCAN iteration.
     */
    private const int DEFAULT_SCAN_COUNT = 1000;

    /**
     * Create a new prune operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly RemoveEmptyTags $removeEmptyTags,
    ) {
    }

    /**
     * Execute the prune operation.
     *
     * The empty_hashes_deleted statistic includes hashes found already empty or
     * absent. Redis deletes a hash automatically when its final field is removed.
     *
     * @param int $scanCount Number of fields per HSCAN iteration
     * @return array{hashes_scanned: int, fields_checked: int, orphans_removed: int, empty_hashes_deleted: int, expired_tags_removed: int, orphaned_tags_removed: int}
     */
    public function execute(int $scanCount = self::DEFAULT_SCAN_COUNT): array
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($scanCount): array {
            $registryKey = $this->context->registryKey();
            $expired = $connection->zRemRangeByScore($registryKey, '-inf', (string) time());
            $stats = [
                'hashes_scanned' => 0,
                'fields_checked' => 0,
                'orphans_removed' => 0,
                'empty_hashes_deleted' => 0,
                'expired_tags_removed' => $this->context->countReply($connection, $expired),
                'orphaned_tags_removed' => 0,
            ];

            $distributed = $this->context->spansSlots($connection);

            foreach ($this->context->registeredTags($connection, $scanCount) as $tags) {
                foreach ($tags as $tag) {
                    $tagHash = $this->context->tagHashKey($tag);
                    [$member] = $this->context->anyTagMembers($connection, [$tag]);
                    $iterator = null;

                    do {
                        $fields = $this->context->scanPage($connection, static function () use ($connection, $tagHash, &$iterator, $scanCount): mixed {
                            return $connection->hScan($tagHash, $iterator, null, $scanCount);
                        });

                        if ($fields === []) {
                            continue;
                        }

                        $keys = array_map(strval(...), array_keys($fields));
                        $stats['fields_checked'] += count($keys);
                        $stats['orphans_removed'] += $distributed
                            ? $this->pruneAcrossSlots($connection, $tagHash, $tag, $member, $keys)
                            : $this->pruneInSlot($connection, $tagHash, $member, $keys);
                    } while ($iterator !== 0);
                }

                $finalized = $this->removeEmptyTags->execute($connection, $tags);
                $stats['hashes_scanned'] += count($tags);
                $stats['empty_hashes_deleted'] += $finalized['empty'];
                $stats['orphaned_tags_removed'] += $finalized['removed'];
            }

            return $stats;
        });
    }

    /**
     * Check and remove orphaned fields atomically when the tag hash shares the slot.
     *
     * @param list<string> $keys
     */
    private function pruneInSlot(RedisConnection $connection, string $tagHash, string $member, array $keys): int
    {
        $prefix = $this->context->prefix();
        $scriptKeys = [$tagHash];

        foreach ($keys as $key) {
            $scriptKeys[] = $prefix . $key;
            $scriptKeys[] = $this->context->reverseIndexKey($key);
        }

        return $connection->evalWithShaCache($this->removeOrphanedFieldsScript(), $scriptKeys, [$member, ...$keys]);
    }

    /**
     * Check each group before removing orphaned fields from a separate tag hash.
     *
     * @param list<string> $keys
     */
    private function pruneAcrossSlots(RedisConnection $connection, string $tagHash, string $tag, string $member, array $keys): int
    {
        $prefix = $this->context->prefix();
        $orphaned = [];

        foreach ($this->context->hashTagGroups($connection, $keys) as $hashTag => $positions) {
            if ($hashTag === '') {
                foreach ($positions as $position) {
                    $key = $keys[$position];
                    if (! $this->belongsToTag($connection, $key, $tag)) {
                        $orphaned[] = $key;
                    }
                }

                continue;
            }

            $pairs = [];
            foreach ($positions as $position) {
                $key = $keys[$position];
                $pairs[] = $prefix . $key;
                $pairs[] = $this->context->reverseIndexKey($key);
            }

            $missing = $connection->evalWithShaCache($this->orphanedOffsetsScript(), $pairs, [$member]);
            foreach ($missing as $offset) {
                $orphaned[] = $keys[$positions[$offset]];
            }
        }

        if ($orphaned === []) {
            return 0;
        }

        $removed = $this->context->countReply($connection, $connection->hDel($tagHash, ...$orphaned));
        $repaired = 0;
        $failure = null;

        foreach ($orphaned as $key) {
            // A writer may have republished this entry before HDEL. After a failed recheck,
            // restore the rest without waiting on an unreachable node for each key.
            try {
                if ($failure === null && ! $this->belongsToTag($connection, $key, $tag)) {
                    continue;
                }
            } catch (RedisException|RedisClusterException $exception) {
                $failure = $exception;
            }

            $restored = $connection->hsetnx($tagHash, $key, StoreContext::TAG_FIELD_VALUE);
            // @phpstan-ignore argument.type (the store requires an immediate, untransformed reply)
            $this->context->clusterBoolean($connection, $restored);
            ++$repaired;
        }

        if ($failure !== null) {
            throw $failure;
        }

        // A batch cannot identify which field each concurrent repair replaced.
        return max(0, $removed - $repaired);
    }

    /**
     * Return the zero-based positions of missing values and stale memberships.
     */
    private function orphanedOffsetsScript(): string
    {
        return <<<'LUA'
            local missing = {}

            for i = 1, #KEYS, 2 do
                if redis.call('EXISTS', KEYS[i]) == 0 or redis.call('SISMEMBER', KEYS[i + 1], ARGV[1]) == 0 then
                    missing[#missing + 1] = (i - 1) / 2
                end
            end

            return missing
            LUA;
    }

    /**
     * Remove fields whose value is missing or no longer belongs to the tag.
     */
    protected function removeOrphanedFieldsScript(): string
    {
        return <<<'LUA'
            local tagHash = KEYS[1]
            local removed = 0

            for i = 2, #KEYS, 2 do
                if redis.call('EXISTS', KEYS[i]) == 0 or redis.call('SISMEMBER', KEYS[i + 1], ARGV[1]) == 0 then
                    removed = removed + redis.call('HDEL', tagHash, ARGV[i / 2 + 1])
                end
            end

            return removed
            LUA;
    }

    /**
     * Check the current Redis state without treating consecutive reads as stable.
     *
     * @phpstan-impure Redis may change between calls.
     */
    private function belongsToTag(RedisConnection $connection, string $key, string $tag): bool
    {
        $exists = $connection->exists($this->context->prefix() . $key);
        if ($this->context->countReply($connection, $exists) === 0) {
            return false;
        }

        $belongs = $connection->sismember($this->context->reverseIndexKey($key), $tag);

        // @phpstan-ignore argument.type (the store requires an immediate, untransformed reply)
        return $this->context->clusterBoolean($connection, $belongs);
    }
}
