<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use BadMethodCallException;
use Hypervel\Cache\Redis\Operations\Add;
use Hypervel\Cache\Redis\Operations\Forever;
use Hypervel\Cache\Redis\Operations\Forget;
use Hypervel\Cache\Redis\Operations\Get;
use Hypervel\Cache\Redis\Operations\Increment;
use Hypervel\Cache\Redis\Operations\Many;
use Hypervel\Cache\Redis\Operations\Put;
use Hypervel\Cache\Redis\Operations\PutMany;
use Hypervel\Cache\Redis\Operations\Touch;
use Hypervel\Cache\Redis\ReplicaConnection;
use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Cache\Redis\TagIndex;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\CanPruneStaleTags;
use Hypervel\Contracts\Cache\CoordinationStore;
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Contracts\Redis\Factory as Redis;
use Hypervel\Redis\Operations\FlushByPattern;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisPattern;
use Hypervel\Redis\RedisProxy;
use InvalidArgumentException;
use ReflectionMethod;

use function array_fill;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_bool;
use function str_starts_with;

class RedisStore implements TaggableStore, CoordinationStore, CanFlushLocks, CanPruneStaleTags, ProvidesReplicaReads
{
    private ?TagIndex $index = null;

    private ?StoreContext $context = null;

    /**
     * Cached Serialization instance.
     */
    private ?Serialization $serialization = null;

    /**
     * Cached shared operation instances.
     */
    private ?Get $getOperation = null;

    private ?Many $manyOperation = null;

    private ?Put $putOperation = null;

    private ?PutMany $putManyOperation = null;

    private ?Add $addOperation = null;

    private ?Forever $foreverOperation = null;

    private ?Forget $forgetOperation = null;

    private ?Touch $touchOperation = null;

    private ?Increment $incrementOperation = null;

    /** @param null|array<array-key, class-string>|bool $serializableClasses */
    public function __construct(
        private readonly Redis $redis,
        private readonly string $prefix = '',
        private readonly string $connection = 'default',
        private readonly array|bool|null $serializableClasses = null,
        private readonly ?SerializableClassPolicy $serializableClassPolicy = null,
        private readonly ?string $lockConnection = null,
        private readonly bool $tags = false,
        private readonly ?ReplicaConnection $replica = null,
    ) {
        RedisConfig::validateConnectionName($connection);
        if ($lockConnection !== null) {
            RedisConfig::validateConnectionName($lockConnection);
        }
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        return $this->getGetOperation()->execute($this->tags ? $this->index()->dataKey($key) : $this->prefix . $key);
    }

    /**
     * Retrieve multiple items from the cache by key.
     * Items not found in the cache will have a null value.
     */
    public function many(array $keys): array
    {
        return $this->getManyOperation()->execute($keys, $this->tags ? $this->index() : null);
    }

    /** @internal */
    public function replicaStore(): ReplicaStore
    {
        $reader = $this->replica ?? throw new InvalidArgumentException('Set replica_connection on this Redis cache store before using replicaReader().');
        $layout = $reader->resolve($this->connection);
        $context = new StoreContext($this->redis, $reader->name, $this->prefix, replica: true);
        $serialization = $this->getSerialization();
        $index = $this->tags ? new TagIndex($context, $serialization, $layout['cluster'], $layout['prefix']) : null;
        $get = new Get($context, $serialization);
        $many = new Many($context, $serialization);

        return new ReplicaStore(
            fn (string $key): mixed => $get->execute($index?->dataKey($key) ?? $this->prefix . $key),
            static fn (array $keys): array => $many->execute($keys, $index),
        );
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        $index = $this->tags || $tags !== null ? $this->index() : null;
        if ($seconds !== null && $seconds <= 0) {
            return $this->forget($key);
        }

        if ($index !== null) {
            return $index->write('put', $key, $value, $seconds, $tags) === 1;
        }

        return $seconds === null ? $this->forever($key, $value) : $this->getPutOperation()->execute($key, $value, $seconds);
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool
    {
        $index = $this->tags || $tags !== null ? $this->index() : null;
        if ($values === []) {
            return true;
        }
        if ($seconds !== null && $seconds <= 0) {
            return ! in_array(false, $this->forgetManyKeys(array_map(strval(...), array_keys($values))), true);
        }

        if ($index !== null) {
            return $index->putMany($values, $seconds, $tags);
        }

        return $seconds === null
            ? ! in_array(false, $this->foreverMany($values), true)
            : $this->getPutManyOperation()->execute($values, $seconds);
    }

    /**
     * Store an item in the cache if the key doesn't exist.
     */
    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Cache add requires positive seconds or null for a permanent entry.');
        }

        return $this->tags || $tags !== null
            ? $this->index()->write('add', $key, $value, $seconds, $tags) === 1
            : $this->getAddOperation()->execute($key, $value, $seconds);
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1, ?array $tags = null): int|false
    {
        return $this->tags || $tags !== null
            ? $this->index()->write('increment', $key, $value, null, $tags)
            : $this->getIncrementOperation()->execute($key, $value);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->tags ? $this->put($key, $value, null) : $this->getForeverOperation()->execute($key, $value);
    }

    /**
     * Store multiple items in the cache indefinitely.
     *
     * @internal
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, bool>
     */
    public function foreverMany(array $values): array
    {
        if ($this->tags && $this->usesOwnMethod('forever')) {
            $this->index()->putMany($values, null, null);

            return array_fill_keys(array_keys($values), true);
        }

        if (count($values) < 2 || $this->getContext()->isCluster() || ! $this->usesOwnMethod('forever')) {
            $results = [];

            foreach ($values as $key => $value) {
                $results[$key] = $this->forever((string) $key, $value);
            }

            return $results;
        }

        return $this->getForeverOperation()->executeMany($values);
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /** @internal */
    public function lockKey(string $name): string
    {
        return $this->prefix . '_lock:' . $name;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): RedisLock
    {
        return new RedisLock($this->lockConnection(), $this->lockKey($name), $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): RedisLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        if ($seconds <= 0) {
            return $this->forget($key);
        }

        if ($this->tags) {
            return $this->index()->touch($key, $seconds);
        }

        return $this->getTouchOperation()->execute($key, $seconds);
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        if ($this->tags) {
            $this->index()->forget([$key]);

            return true;
        }

        return $this->getForgetOperation()->execute($key);
    }

    /**
     * Remove multiple items from the cache.
     *
     * @internal
     *
     * @param array<array-key, string> $keys
     * @return list<bool>
     */
    public function forgetManyKeys(array $keys): array
    {
        $keys = array_values($keys);

        if ($this->tags && $this->usesOwnMethod('forget')) {
            $this->index()->forget($keys);

            return array_fill(0, count($keys), true);
        }

        if (count($keys) < 2 || $this->getContext()->isCluster() || ! $this->usesOwnMethod('forget')) {
            return array_map($this->forget(...), $keys);
        }

        return $this->getForgetOperation()->executeMany($keys);
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        return $this->flushForPrefix('');
    }

    /** @internal */
    public function flushForPrefix(string $prefix): bool
    {
        if ($this->tags) {
            $this->index()->flushForPrefix($prefix);

            return true;
        }

        $pattern = RedisPattern::escape($this->prefix . $prefix) . '*';
        $lockPrefix = $this->lockKey('');
        $indexPrefix = $this->prefix . TagIndex::SEGMENT;

        $this->getContext()->withConnection(
            static fn (RedisConnection $connection): int => (new FlushByPattern($connection))->execute(
                $pattern,
                static fn (string $key): bool => ! str_starts_with($key, $lockPrefix) && ! str_starts_with($key, $indexPrefix),
            ),
        );

        return true;
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return true;
    }

    /**
     * Remove all locks from the store.
     */
    public function flushLocks(): bool
    {
        return $this->flushLocksForPrefix('');
    }

    /** @internal */
    public function flushLocksForPrefix(string $prefix): bool
    {
        $this->lockConnection()->flushByPattern(RedisPattern::escape($this->lockKey($prefix)) . '*');

        return true;
    }

    /**
     * @internal
     * @param array<array-key, mixed> $config
     */
    public static function indexesTags(array $config): bool
    {
        if (array_key_exists('tag_mode', $config)) {
            throw new InvalidArgumentException('Replace tag_mode with tags => true to index a Redis cache store, or false for a plain store.');
        }
        if (array_key_exists('tags', $config) && ! is_bool($config['tags'])) {
            throw new InvalidArgumentException('The Redis cache store tags setting must be a boolean.');
        }

        return $config['tags'] ?? false;
    }

    public function supportsTags(): bool
    {
        return $this->tags;
    }

    public function invalidateTags(array $tags): bool
    {
        $this->index()->invalidate($tags);

        return true;
    }

    /** @return array<string, int> */
    public function flushStaleTags(): array
    {
        return $this->index()->prune();
    }

    private function index(): TagIndex
    {
        if (! $this->tags) {
            throw new BadMethodCallException('Enable tags on this Redis cache store before using its index.');
        }

        return $this->index ??= new TagIndex(
            $this->getContext(),
            $this->getSerialization(),
            $this->connection()->isCluster(),
            $this->connection()->keyPrefix(),
        );
    }

    /**
     * Pin a pool connection for the duration of a callback.
     *
     * All Redis operations inside the callback reuse the same connection,
     * avoiding multiple pool checkouts.
     *
     * @template T
     *
     * @param callable(): T $callback
     * @return T
     */
    public function withPinnedConnection(callable $callback): mixed
    {
        return $this->connection()->withPinnedConnection($callback);
    }

    /**
     * Get the Redis connection instance.
     */
    public function connection(): RedisProxy
    {
        return $this->redis->connection($this->connection)->ensurePrimaryReads('Cache');
    }

    /**
     * Get the Redis connection instance that should be used to manage locks.
     */
    public function lockConnection(): RedisProxy
    {
        return $this->redis->connection($this->lockConnection ?? $this->connection)->ensurePrimaryReads('Cache locking');
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Get the Redis database instance.
     */
    public function getRedis(): Redis
    {
        return $this->redis;
    }

    /**
     * Get the StoreContext instance.
     */
    public function getContext(): StoreContext
    {
        return $this->context ??= new StoreContext(
            $this->redis,
            $this->connection,
            $this->prefix,
        );
    }

    /**
     * Get the Serialization instance.
     */
    public function getSerialization(): Serialization
    {
        return $this->serialization ??= new Serialization(
            serializableClasses: $this->serializableClasses,
            serializableClassPolicy: $this->serializableClassPolicy,
        );
    }

    /**
     * Determine if the store's own implementation of the given method is used.
     *
     * Bulk writes and deletes use per-key calls when a subclass overrides the single-key method.
     */
    private function usesOwnMethod(string $method): bool
    {
        return static::class === self::class || (new ReflectionMethod($this, $method))->class === self::class;
    }

    private function getGetOperation(): Get
    {
        return $this->getOperation ??= new Get(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getManyOperation(): Many
    {
        return $this->manyOperation ??= new Many(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getPutOperation(): Put
    {
        return $this->putOperation ??= new Put(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getPutManyOperation(): PutMany
    {
        return $this->putManyOperation ??= new PutMany(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getAddOperation(): Add
    {
        return $this->addOperation ??= new Add(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getForeverOperation(): Forever
    {
        return $this->foreverOperation ??= new Forever(
            $this->getContext(),
            $this->getSerialization()
        );
    }

    private function getForgetOperation(): Forget
    {
        return $this->forgetOperation ??= new Forget($this->getContext());
    }

    private function getTouchOperation(): Touch
    {
        return $this->touchOperation ??= new Touch($this->getContext());
    }

    private function getIncrementOperation(): Increment
    {
        return $this->incrementOperation ??= new Increment($this->getContext());
    }
}
