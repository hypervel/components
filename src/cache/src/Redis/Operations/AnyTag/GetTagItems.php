<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Generator;
use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_fill;
use function array_map;
use function array_unique;
use function count;
use function is_string;

/**
 * Get all items (keys and values) for the given tags.
 *
 * Iterates through all keys associated with the given tags,
 * fetching their values in batches for efficiency.
 */
class GetTagItems
{
    private const int CHUNK_SIZE = 1000;

    /**
     * Create a new tag items query instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
        private readonly GetTaggedKeys $getTaggedKeys,
    ) {
    }

    /**
     * Execute the query.
     *
     * @param array<int, int|string> $tags Array of tag names
     * @return Generator<string, mixed, void, void> Yields key => value pairs
     */
    public function execute(array $tags): Generator
    {
        return $this->matching($tags, withValues: true);
    }

    /**
     * List current members without fetching or restoring their values.
     *
     * @param array<int, int|string> $tags
     * @return Generator<int, string>
     */
    public function keys(array $tags): Generator
    {
        foreach ($this->matching($tags, withValues: false) as $key => $value) {
            yield $key;
        }
    }

    /**
     * Yield each current member once across all tags.
     *
     * A stale field in one tag must not hide a valid membership in another.
     *
     * @param array<int, int|string> $tags
     * @return Generator<string, mixed>
     */
    private function matching(array $tags, bool $withValues): Generator
    {
        $seen = [];

        foreach (array_unique($tags) as $tag) {
            $tag = (string) $tag;
            $buffer = [];

            foreach ($this->getTaggedKeys->execute($tag) as $key) {
                $previous = $seen[$key] ?? null;
                if ($previous === true || $previous === $tag) {
                    continue;
                }

                $seen[$key] = $tag;
                $buffer[] = $key;

                if (count($buffer) === self::CHUNK_SIZE) {
                    yield from $this->fetch($tag, $buffer, $withValues, $seen);
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                yield from $this->fetch($tag, $buffer, $withValues, $seen);
            }
        }
    }

    /**
     * Check a batch of memberships and release the connection before yielding.
     *
     * @param list<string> $keys
     * @param array<array-key, string|true> $seen
     * @return Generator<string, mixed>
     */
    private function fetch(string $tag, array $keys, bool $withValues, array &$seen): Generator
    {
        [$values, $native] = $this->context->withConnection(function (RedisConnection $connection) use ($keys, $tag, $withValues): array {
            $native = $withValues && $connection->serialized();
            $unpack = $withValues && ($native || $connection->compressed());
            [$member] = $this->context->anyTagMembers($connection, [$tag]);

            if (! $this->context->spansSlots($connection)) {
                return [$this->readMembers($connection, $member, $keys, $withValues, $unpack), $native];
            }

            // Groups can interleave in the hash scan. Restore its order before yielding.
            $values = array_fill(0, count($keys), false);

            foreach ($this->context->hashTagGroups($connection, $keys) as $hashTag => $positions) {
                $group = [];
                foreach ($positions as $position) {
                    $group[] = $keys[$position];
                }

                if ($hashTag === '' || (! $withValues && count($group) === 1)) {
                    $items = $withValues ? $this->context->mget($connection, $this->context->prefixedKeys($group)) : [];

                    foreach ($group as $offset => $key) {
                        $value = $withValues ? $items[$offset] : true;
                        if ($value === false || $value === null) {
                            continue;
                        }

                        $belongs = $connection->sismember($this->context->reverseIndexKey($key), $tag);
                        // @phpstan-ignore argument.type (the store requires an immediate, untransformed reply)
                        if ($this->context->clusterBoolean($connection, $belongs)) {
                            $values[$positions[$offset]] = $value;
                        }
                    }

                    continue;
                }

                $items = $this->readMembers($connection, $member, $group, $withValues, $unpack);
                foreach ($positions as $offset => $position) {
                    $values[$position] = $items[$offset];
                }
            }

            return [$values, $native];
        });

        foreach ($values as $index => $value) {
            if ($value !== false && $value !== null) {
                $key = $keys[$index];
                $seen[$key] = true;
                yield $key => $withValues ? $this->serialization->unserialize($value, $native) : true;
            }
        }
    }

    /**
     * Fetch a batch whose indexes and values can be read in one script.
     *
     * @param list<string> $keys
     * @return array<int, mixed>
     */
    private function readMembers(RedisConnection $connection, string $member, array $keys, bool $withValues, bool $unpack): array
    {
        $indexes = array_map($this->context->reverseIndexKey(...), $keys);
        $values = $connection->evalWithShaCache(
            $this->membersScript(),
            $withValues ? [...$indexes, ...$this->context->prefixedKeys($keys)] : $indexes,
            [$member, count($keys)],
        );

        // Lua replies bypass PhpRedis's normal MGET decoding.
        if ($unpack) {
            $client = $connection->client();
            foreach ($values as $index => $value) {
                if (is_string($value)) {
                    // @phpstan-ignore method.nonObject (a connection given to the callback is connected)
                    $values[$index] = $client->_unpack($value);
                }
            }
        }

        return $values;
    }

    /**
     * Test membership and read each value in the same Redis operation.
     */
    private function membersScript(): string
    {
        return <<<'LUA'
            local n = tonumber(ARGV[2])
            local withValues = #KEYS > n
            local result = withValues and redis.call('MGET', unpack(KEYS, n + 1)) or {}

            for i = 1, n do
                if result[i] ~= false and redis.call('SISMEMBER', KEYS[i], ARGV[1]) == 0 then
                    result[i] = false
                elseif not withValues then
                    result[i] = true
                end
            end

            return result
            LUA;
    }
}
