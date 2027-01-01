<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis;

use Generator;
use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\ClusterHashTag;
use Hypervel\Redis\Operations\FlushByPattern;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;
use InvalidArgumentException;
use RedisException;

use function array_chunk;
use function array_fill;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function hash;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function str_contains;
use function str_starts_with;
use function unpack;

/** @internal */
final readonly class TagIndex
{
    public const string SEGMENT = '_tagged:';

    // Hash tags targeting the center of each twelfth of the Cluster slot range.
    private const array SLOTS = [
        '{026308}:', '{009586}:', '{079387}:', '{009926}:',
        '{001858}:', '{088365}:', '{028313}:', '{055183}:',
        '{002072}:', '{069477}:', '{011195}:', '{000349}:',
    ];

    private const int BATCH = 256;

    /** @var non-empty-list<string> */
    private array $buckets;

    public function __construct(
        private StoreContext $context,
        private Serialization $serialization,
        bool $cluster,
        private string $clientPrefix,
    ) {
        $prefix = $context->prefix() . self::SEGMENT;
        $this->buckets = $cluster && ! self::usesSingleSlot($clientPrefix . $context->prefix())
            ? array_map(static fn (string $slot): string => $prefix . $slot, self::SLOTS)
            : [$prefix];
    }

    public static function usesSingleSlot(string $prefix): bool
    {
        if (! str_contains($prefix, '{')) {
            return false;
        }

        if (ClusterHashTag::extract($prefix) === '') {
            throw new InvalidArgumentException('Use a non-empty, closed Redis hash tag in the cache prefix or omit braces to distribute indexed entries.');
        }

        return true;
    }

    private function bucket(string $key): string
    {
        if (! isset($this->buckets[1])) {
            return $this->buckets[0];
        }

        // @phpstan-ignore offsetAccess.nonOffsetAccessible (A 16-byte xxh128 digest always contains a full unsigned 32-bit word.)
        $hash = unpack('N', hash('xxh128', $key, true))[1];

        return $this->buckets[$hash % count(self::SLOTS)];
    }

    public function dataKey(string $key): string
    {
        return $this->bucket($key) . 'd:' . $key;
    }

    /**
     * @param list<string> $keys
     * @return array{array<int, mixed>, bool}
     */
    public function readMany(array $keys): array
    {
        if (! isset($this->buckets[1])) {
            $prefix = $this->buckets[0] . 'd:';
            $physical = array_map(static fn (string $key): string => $prefix . $key, $keys);

            return $this->context->withConnection(fn (RedisConnection $connection): array => [
                $this->context->mget($connection, $physical),
                $connection->serialized(),
            ]);
        }

        $groups = [];
        foreach ($keys as $position => $key) {
            $bucket = $this->bucket($key);
            $groups[$bucket][$position] = $bucket . 'd:' . $key;
        }

        return $this->context->withConnection(function (RedisConnection $connection) use ($groups, $keys): array {
            $values = array_fill(0, count($keys), null);
            foreach ($groups as $group) {
                $reply = $this->context->mget($connection, array_values($group));
                $index = 0;
                foreach ($group as $position => $key) {
                    $values[$position] = $reply[$index++];
                }
            }

            return [$values, $connection->serialized()];
        });
    }

    /**
     * @param null|non-empty-list<non-empty-string> $tags
     * @param 'add'|'increment'|'put' $operation
     */
    public function write(string $operation, string $key, mixed $value, ?int $seconds, ?array $tags): int|false
    {
        $bucket = $this->bucket($key);
        $tags ??= [];

        return $this->context->withConnection(function (RedisConnection $connection) use ($operation, $bucket, $key, $value, $seconds, $tags): int|false {
            $payload = $operation === 'increment' ? (string) $value : $this->serialization->serializeForLua($connection, $value);
            $result = $connection->evalWithShaCache(
                TagIndexScripts::WRITE,
                [...$this->indexKeys($bucket, $tags), $bucket . 'd:' . $key, $bucket . 'r:' . $key],
                [$operation, $seconds ?? 0, count($tags), ...$tags, $key, $payload],
            );

            return $result === false ? false : (int) $result;
        });
    }

    /**
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function putMany(array $values, ?int $seconds, ?array $tags): bool
    {
        if ($values === []) {
            return true;
        }

        $tags ??= [];
        $groups = [];
        if (isset($this->buckets[1])) {
            foreach ($values as $key => $value) {
                $groups[$this->bucket((string) $key)][$key] = $value;
            }
        } else {
            $groups[$this->buckets[0]] = $values;
        }

        foreach ($groups as $bucket => $group) {
            $indexes = $this->indexKeys($bucket, $tags);
            $size = max(1, intdiv(self::BATCH, max(1, count($tags))));
            foreach (array_chunk($group, $size, true) as $batch) {
                $this->context->withConnection(function (RedisConnection $connection) use ($batch, $bucket, $indexes, $seconds, $tags): void {
                    $payloads = $this->serialization->serializeManyForLua($connection, $batch);
                    $keys = $indexes;
                    $arguments = ['put', $seconds ?? 0, count($tags), ...$tags];
                    $index = 0;
                    foreach ($batch as $key => $value) {
                        $keys[] = $bucket . 'd:' . $key;
                        $keys[] = $bucket . 'r:' . $key;
                        $arguments[] = (string) $key;
                        $arguments[] = $payloads[$index++];
                    }

                    if ($connection->evalWithShaCache(TagIndexScripts::WRITE, $keys, $arguments) !== 1) {
                        throw new RedisException('Redis rejected an indexed cache batch.');
                    }
                });
            }
        }

        return true;
    }

    public function touch(string $key, int $seconds): bool
    {
        $bucket = $this->bucket($key);
        $data = $bucket . 'd:' . $key;
        $reverse = $bucket . 'r:' . $key;

        return $this->context->withConnection(function (RedisConnection $connection) use ($key, $bucket, $data, $reverse, $seconds): bool {
            /** @var int|list<string> $tags TOUCH returns the reverse hash's field names or an integer result. */
            $tags = $connection->evalWithShaCache(TagIndexScripts::TOUCH, [$data, $reverse], [$seconds]);
            if (! is_array($tags)) {
                return $tags === 1;
            }

            return $connection->evalWithShaCache(
                TagIndexScripts::WRITE,
                [...$this->indexKeys($bucket, $tags), $data, $reverse],
                ['touch', $seconds, count($tags), ...$tags, $key],
            ) === 1;
        });
    }

    /** @param list<string> $keys */
    public function forget(array $keys): void
    {
        $groups = [];
        foreach ($keys as $key) {
            $bucket = $this->bucket($key);
            $groups[$bucket][] = $bucket . 'd:' . $key;
            $groups[$bucket][] = $bucket . 'r:' . $key;
        }

        foreach ($groups as $group) {
            foreach (array_chunk($group, self::BATCH * 2) as $chunk) {
                $deleted = $this->context->withConnection(static fn (RedisConnection $connection) => $connection->unlink(...$chunk));
                if (! is_int($deleted)) {
                    throw new RedisException('Redis rejected deletion of indexed cache entries.');
                }
            }
        }
    }

    /**
     * @param list<string> $tags
     * @return non-empty-list<string>
     */
    private function indexKeys(string $bucket, array $tags): array
    {
        $keys = [$bucket . 'registry'];
        foreach ($tags as $tag) {
            $keys[] = $bucket . 'f:' . $tag;
        }

        return $keys;
    }

    /** @param non-empty-list<non-empty-string> $tags */
    public function invalidate(array $tags): void
    {
        foreach ($this->buckets as $bucket) {
            foreach ($tags as $tag) {
                $this->sweep($bucket, $tag, TagIndexScripts::INVALIDATE);
            }
            foreach (array_chunk($tags, self::BATCH) as $batch) {
                $this->deregisterEmpty($bucket, $batch);
            }
        }
    }

    /** @return array<string, int> */
    public function prune(): array
    {
        $stats = ['hashes_scanned' => 0, 'fields_checked' => 0, 'orphans_removed' => 0, 'orphaned_tags_removed' => 0];

        foreach ($this->buckets as $bucket) {
            foreach ($this->scan($bucket . 'registry') as $tags) {
                foreach ($tags as $tag) {
                    [$checked, $removed] = $this->sweep($bucket, $tag, TagIndexScripts::PRUNE);
                    ++$stats['hashes_scanned'];
                    $stats['fields_checked'] += $checked;
                    $stats['orphans_removed'] += $removed;
                }
                $stats['orphaned_tags_removed'] += $this->deregisterEmpty($bucket, $tags);
            }
        }

        return $stats;
    }

    /** @return array{int, int} */
    private function sweep(string $bucket, string $tag, string $script): array
    {
        $forward = $bucket . 'f:' . $tag;
        $checked = $removed = 0;
        foreach ($this->scan($forward, hash: true) as $members) {
            $keys = [$forward];
            foreach ($members as $member) {
                $keys[] = $bucket . 'd:' . $member;
                $keys[] = $bucket . 'r:' . $member;
            }
            $checked += count($members);
            $removed += $this->context->withConnection(static fn (RedisConnection $connection): int => $connection->evalWithShaCache(
                $script,
                $keys,
                [$tag, ...$members],
            ));
        }

        return [$checked, $removed];
    }

    /**
     * @param list<string> $tags
     */
    private function deregisterEmpty(string $bucket, array $tags): int
    {
        $keys = $this->indexKeys($bucket, $tags);

        return $this->context->withConnection(static fn (RedisConnection $connection): int => $connection->evalWithShaCache(
            TagIndexScripts::DEREGISTER,
            $keys,
            $tags,
        ));
    }

    /** @return Generator<int, non-empty-list<string>> */
    private function scan(string $key, bool $hash = false): Generator
    {
        // NOVALUES returns binary field names as a list, without unpacking placeholder values.
        $physical = $this->clientPrefix . $key;
        $cursor = '0';
        do {
            [$cursor, $page] = $this->context->withConnection(static function (RedisConnection $connection) use ($physical, $hash, $cursor): array {
                // PhpRedis Cluster clears the previous error when it reads the next reply.
                if (! $connection->isCluster()) {
                    $connection->clearLastError();
                }

                $reply = $connection->executeRaw($hash
                    ? ['HSCAN', $physical, $cursor, 'COUNT', self::BATCH, 'NOVALUES']
                    : ['SSCAN', $physical, $cursor, 'COUNT', self::BATCH]);

                if (! is_array($reply) || ! is_string($reply[0] ?? null) || ! is_array($reply[1] ?? null)) {
                    throw new RedisException($connection->getLastError() ?? 'Redis tag scan failed.');
                }

                return $reply;
            }, transform: true);

            // Compact hashes can return all members regardless of COUNT.
            foreach (array_chunk($page, self::BATCH) as $batch) {
                yield $batch;
            }
        } while ($cursor !== '0');
    }

    public function flushForPrefix(string $prefix): void
    {
        $pattern = RedisPattern::escape($this->context->prefix() . self::SEGMENT);
        $pattern .= $prefix === '' ? '*' : (isset($this->buckets[1]) ? '{??????}:' : '') . '[dfr]:' . RedisPattern::escape($prefix) . '*';

        $this->context->withConnection(static fn (RedisConnection $connection): int => (new FlushByPattern($connection))->execute($pattern));
        if ($prefix === '') {
            return;
        }

        foreach ($this->buckets as $bucket) {
            foreach ($this->scan($bucket . 'registry') as $tags) {
                $matching = array_values(array_filter($tags, static fn (string $tag): bool => str_starts_with($tag, $prefix)));
                if ($matching !== []) {
                    $this->deregisterEmpty($bucket, $matching);
                }
            }
        }
    }
}
