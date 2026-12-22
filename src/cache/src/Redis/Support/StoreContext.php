<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Support;

use Generator;
use Hypervel\Cache\TagMode;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\ClusterHashTag;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;
use LogicException;
use Redis;
use RedisException;
use Throwable;

use function array_keys;
use function array_map;
use function in_array;
use function is_array;
use function is_int;

/**
 * Mode-aware context for Redis cache operations.
 */
class StoreContext
{
    /**
     * The maximum expiry timestamp (Year 9999) for "forever" items.
     * Used in the tag registry to represent items with no expiration.
     */
    public const int MAX_EXPIRY = 253402300799;

    /**
     * The value stored in tag hash fields.
     * We only need to track membership, so we use a minimal placeholder value.
     */
    public const string TAG_FIELD_VALUE = '1';

    private readonly TagKeyBuilder $tagKeyBuilder;

    /**
     * Create a new store context instance.
     */
    public function __construct(
        private readonly RedisFactory $redis,
        private readonly string $connectionName,
        private readonly string $prefix,
        private readonly TagMode $tagMode,
    ) {
        $this->tagKeyBuilder = new TagKeyBuilder($tagMode, $prefix);
    }

    /**
     * Get the cache key prefix.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Prefix the keys for a multi-key read in their original order.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function prefixedKeys(array $keys): array
    {
        $prefix = $this->prefix();

        if ($prefix === '') {
            return $keys;
        }

        $prefixed = [];

        foreach ($keys as $key) {
            $prefixed[] = $prefix . $key;
        }

        return $prefixed;
    }

    /**
     * Fetch the raw MGET reply and the serializer mode used for the entire batch.
     *
     * @param list<string> $keys
     * @return array{array<int, mixed>, bool}
     *
     * @throws RedisException
     */
    public function readMany(array $keys): array
    {
        $prefixedKeys = $this->prefixedKeys($keys);

        return $this->withConnection(fn (RedisConnection $connection): array => [
            $this->mget($connection, $prefixedKeys),
            $connection->serialized(),
        ]);
    }

    /**
     * Run MGET on the given connection and throw when Redis reports a command error.
     *
     * @param list<string> $prefixedKeys
     * @return array<int, mixed>
     *
     * @throws RedisException
     */
    public function mget(RedisConnection $connection, array $prefixedKeys): array
    {
        $values = $connection->mget($prefixedKeys);

        if (! is_array($values)) {
            throw new RedisException($connection->getLastError() ?: 'Redis MGET failed.');
        }

        return $values;
    }

    /**
     * Distinguish an empty result from a failed command.
     */
    public function countReply(RedisConnection $connection, mixed $reply): int
    {
        if (! is_int($reply)) {
            throw new RedisException($connection->getLastError() ?? 'Redis did not return a count.');
        }

        return $reply;
    }

    /**
     * Recognize a refused SISMEMBER or HSETNX without rejecting a valid false.
     * Only Cluster clears the previous error on every command.
     */
    public function clusterBoolean(RedisConnection $connection, bool $reply): bool
    {
        if (! $reply && ($error = $connection->getLastError()) !== null) {
            throw new RedisException($error);
        }

        return $reply;
    }

    /**
     * Read one page of members without applying the connection's key prefix to them.
     *
     * @param callable(): mixed $scan
     * @return array<array-key, mixed>
     */
    public function scanPage(RedisConnection $connection, callable $scan): array
    {
        if (! $connection->isCluster()) {
            $connection->clearLastError();
        }

        $page = $connection->withoutScanPrefix($scan);
        if (! is_array($page)) {
            throw new RedisException($connection->getLastError() ?? 'Redis tag scan failed.');
        }

        return $page;
    }

    /**
     * Read the any-mode registry in pages, even when diagnostics are running in all mode.
     *
     * @return Generator<int, list<string>>
     */
    public function registeredTags(RedisConnection $connection, int $count = 1000): Generator
    {
        $registry = (new TagKeyBuilder(TagMode::Any, $this->prefix))->registryKey();
        $cursor = null;
        $scan = static function () use ($connection, $registry, &$cursor, $count): mixed {
            return $connection->zscan($registry, $cursor, '*', $count);
        };

        // Standalone scripts write raw names. Restore normal decoding before yielding.
        $read = $connection->isCluster()
            ? $scan
            : static fn () => $connection->withoutSerializationOrCompression($scan);

        do {
            $page = $this->scanPage($connection, $read);

            if ($page !== []) {
                yield array_map(strval(...), array_keys($page));
            }
        } while ($cursor !== 0);
    }

    /**
     * Match the native ZADD member encoding when a Lua script updates a sorted set.
     *
     * @param array<int, string> $members
     * @return array<int, string>
     */
    public function packTagMembers(RedisConnection $connection, array $members): array
    {
        return $connection->serialized() || $connection->compressed()
            ? $connection->pack($members)
            : $members;
    }

    /**
     * Match native Cluster writes and the raw tag names used by standalone scripts.
     *
     * @internal
     * @param array<int, string> $tags
     * @return array<int, string>
     */
    public function anyTagMembers(RedisConnection $connection, array $tags): array
    {
        return $this->isCluster() ? $this->packTagMembers($connection, $tags) : $tags;
    }

    /**
     * Get the connection name.
     */
    public function connectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Get the tag mode.
     */
    public function tagMode(): TagMode
    {
        return $this->tagMode;
    }

    /**
     * Get the tag membership score for a cache lifetime.
     *
     * When values and tag memberships are written in separate commands, calculate
     * the score after issuing the value writes so a slow batch cannot shorten
     * tag membership.
     */
    public function expirationScore(int $seconds): int
    {
        return CarbonImmutable::now()->addSeconds($seconds)->ceilSecond()->getTimestamp();
    }

    /**
     * Get the tag identifier (without cache prefix).
     *
     * Used by all mode for namespace computation (xxh128 of tag IDs in requested order).
     * Format: "_any:tag:{tagName}:entries" or "_all:tag:{tagName}:entries"
     */
    public function tagId(string $tag): string
    {
        return $this->tagKeyBuilder->tagId($tag);
    }

    /**
     * Get the full tag hash key for a given tag.
     *
     * Format: "{prefix}_any:tag:{tagName}:entries" or "{prefix}_all:tag:{tagName}:entries"
     */
    public function tagHashKey(string $tag): string
    {
        return $this->tagKeyBuilder->tagKey($tag);
    }

    /**
     * Get the tag hash suffix (for Lua scripts that build keys dynamically).
     */
    public function tagHashSuffix(): string
    {
        return ':entries';
    }

    /**
     * Get the SCAN pattern for finding all tag sorted sets.
     *
     * Format: "{prefix}_any:tag:*:entries" or "{prefix}_all:tag:*:entries"
     */
    public function tagScanPattern(): string
    {
        return RedisPattern::escape($this->prefix) . $this->tagKeyBuilder->tagSegment() . '*:entries';
    }

    /**
     * Get the full reverse index key for a cache key.
     *
     * Format: "{prefix}{cacheKey}:_any:tags" or "{prefix}{cacheKey}:_all:tags"
     */
    public function reverseIndexKey(string $key): string
    {
        return $this->tagKeyBuilder->reverseIndexKey($key);
    }

    /**
     * Get the tag registry key (without OPT_PREFIX).
     *
     * Format: "{prefix}_any:tag:registry" or "{prefix}_all:tag:registry"
     */
    public function registryKey(): string
    {
        return $this->tagKeyBuilder->registryKey();
    }

    /**
     * Execute callback with a held connection from the pool.
     *
     * Delegates to Redis::withConnection(), so a connection held in coroutine context
     * is reused. Cache operations use raw phpredis behavior unless they explicitly
     * request Laravel-style transforms.
     *
     * @template T
     * @param callable(RedisConnection): T $callback
     * @return T
     */
    public function withConnection(callable $callback, bool $transform = false): mixed
    {
        $redis = $this->redis->connection($this->connectionName);

        static::ensureNotQueuing($redis);

        return $redis->withConnection($callback, transform: $transform);
    }

    /**
     * Run tag updates whose successful replies are counts, including zero.
     *
     * @param callable(Redis): void $commands
     */
    public function runTagPipeline(RedisConnection $connection, callable $commands): void
    {
        // Standalone PhpRedis retains the last error across successful commands.
        $connection->clearLastError();
        $results = $this->pipeline($connection, $commands);

        if ($results === false || in_array(false, $results, true)) {
            throw new RedisException($connection->getLastError() ?? 'Redis tag update failed.');
        }
    }

    /**
     * Run write commands in one pipeline.
     *
     * @param callable(Redis): void $commands
     * @return array<int, mixed>|false
     */
    public function pipeline(RedisConnection $connection, callable $commands): array|false
    {
        try {
            $pipeline = $connection->pipeline();
            $commands($pipeline);

            return $pipeline->exec();
        } catch (Throwable $exception) {
            // A failed pipeline can leave queued commands or unread replies on a connection a caller may still hold.
            $connection->invalidate();

            throw $exception;
        }
    }

    /**
     * Ensure a cache operation does not run on a connection queuing a caller's pipeline or transaction.
     *
     * Commands queued there return no replies until the caller's EXEC, so reads, results
     * and lock acquisition would be wrong while their writes still ran later.
     *
     * @internal
     *
     * @throws LogicException
     */
    public static function ensureNotQueuing(RedisProxy $redis): void
    {
        if ($redis->isQueueing()) {
            throw new LogicException(
                'Redis cache operations cannot run while their connection is queuing a pipeline or transaction. Run them before or after it.'
            );
        }
    }

    /**
     * Check if the connection is a Redis Cluster.
     */
    public function isCluster(): bool
    {
        return $this->redis
            ->connection($this->connectionName)
            ->isCluster();
    }

    /**
     * Determine whether the store can place its keys in different Cluster slots.
     *
     * @internal
     */
    public function spansSlots(RedisConnection $connection): bool
    {
        return $this->isCluster() && ! RedisConnection::hasHashTag($this->optPrefix($connection) . $this->prefix);
    }

    /**
     * Group positions whose values and reverse indexes share a Redis hash tag.
     * The empty group needs separate commands even for a single value and index.
     *
     * @internal
     * @param list<string> $keys
     * @return array<string, list<int>>
     */
    public function hashTagGroups(RedisConnection $connection, array $keys): array
    {
        $prefix = $this->optPrefix($connection) . $this->prefix;
        $groups = [];

        foreach ($keys as $position => $key) {
            $groups[ClusterHashTag::extract($prefix . $key)][] = $position;
        }

        return $groups;
    }

    /**
     * Get the OPT_PREFIX value from the Redis client.
     */
    public function optPrefix(RedisConnection $connection): string
    {
        // Prefix lookups must reuse the operation's connection, not borrow a second one.
        return (string) $connection->getOption(Redis::OPT_PREFIX);
    }

    /**
     * Get the full tag prefix including OPT_PREFIX (for Lua scripts).
     *
     * Format: "{optPrefix}{prefix}_any:tag:" or "{optPrefix}{prefix}_all:tag:"
     */
    public function fullTagPrefix(RedisConnection $connection): string
    {
        return $this->optPrefix($connection) . $this->prefix . $this->tagKeyBuilder->tagSegment();
    }

    /**
     * Get the full registry key including OPT_PREFIX (for Lua scripts).
     */
    public function fullRegistryKey(RedisConnection $connection): string
    {
        return $this->optPrefix($connection) . $this->tagKeyBuilder->registryKey();
    }
}
