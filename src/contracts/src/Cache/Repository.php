<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

use BackedEnum;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Limiters\ConcurrencyLimiterBuilder;
use InvalidArgumentException;
use UnitEnum;

interface Repository extends LockProvider
{
    /**
     * Retrieve an item from the cache by key.
     *
     * When an array is given, return a key-value map. Numeric entries are
     * requested keys, while string-keyed entries use their values as defaults.
     *
     * @param array<array-key, mixed>|string|UnitEnum $key
     */
    public function get(array|UnitEnum|string $key, mixed $default = null): mixed;

    /**
     * Retrieve a string item from the cache.
     *
     * @param null|(Closure(): (null|string))|string $default
     *
     * @throws InvalidArgumentException
     */
    public function string(UnitEnum|string $key, Closure|string|null $default = null): string;

    /**
     * Retrieve an integer item from the cache.
     *
     * @param null|(Closure(): (null|int))|int $default
     *
     * @throws InvalidArgumentException
     */
    public function integer(UnitEnum|string $key, Closure|int|null $default = null): int;

    /**
     * Retrieve a float item from the cache.
     *
     * @param null|(Closure(): (null|float))|float $default
     *
     * @throws InvalidArgumentException
     */
    public function float(UnitEnum|string $key, Closure|float|null $default = null): float;

    /**
     * Retrieve a boolean item from the cache.
     *
     * @param null|bool|(Closure(): (null|bool)) $default
     *
     * @throws InvalidArgumentException
     */
    public function boolean(UnitEnum|string $key, Closure|bool|null $default = null): bool;

    /**
     * Retrieve an array item from the cache.
     *
     * @param null|array<array-key, mixed>|(Closure(): (null|array<array-key, mixed>)) $default
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function array(UnitEnum|string $key, Closure|array|null $default = null): array;

    /**
     * Retrieve multiple items from the cache by key.
     *
     * Numeric entries are requested keys, while string-keyed entries use their
     * values as defaults. Missing keys without a default resolve to null.
     *
     * @param array<array-key, mixed> $keys
     * @return array<array-key, mixed>
     */
    public function many(array $keys): array;

    /**
     * Retrieve multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     * @return array<array-key, mixed>
     */
    public function getMany(iterable $keys, mixed $default = null): array;

    /**
     * Determine if an item exists in the cache.
     *
     * @param array<array-key, mixed>|string|UnitEnum $key
     */
    public function has(array|UnitEnum|string $key): bool;

    /**
     * Determine if an item doesn't exist in the cache.
     */
    public function missing(UnitEnum|string $key): bool;

    /**
     * Retrieve an item from the cache and delete it.
     */
    public function pull(UnitEnum|string $key, mixed $default = null): mixed;

    /**
     * Use null for a permanent entry. Throws if the store refuses the write.
     *
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function put(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): void;

    /**
     * Return false on refusal. Store exceptions still propagate.
     *
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function tryPut(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool;

    /**
     * Throws on rejection. Some entries may already have been stored.
     *
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function putMany(array $values, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): void;

    /**
     * Return false on refusal. Some entries may already have been stored.
     *
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function tryPutMany(array $values, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool;

    /**
     * Store an item in the cache if the key does not exist.
     *
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool;

    /**
     * Add a signed amount or throw on failure. Omitted tags preserve existing membership.
     *
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function increment(UnitEnum|string $key, int $value = 1, ?array $tags = null): int;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     * @return TCacheValue
     */
    public function remember(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
        ?array $tags = null,
    ): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     * @return array{TCacheValue, bool} the cached value and whether it was warm
     */
    public function rememberWithWarmth(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
        ?array $tags = null,
    ): array;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * Unlike remember(), a null return from $callback is stored and returned on
     * subsequent calls rather than triggering re-execution.
     *
     * @template TCacheValue
     *
     * @param null|(Closure(TCacheValue): (null|DateInterval|DateTimeInterface|int))|DateInterval|DateTimeInterface|int $ttl
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     * @return TCacheValue
     */
    public function rememberNullable(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
        ?array $tags = null,
    ): mixed;

    /**
     * Serve stale values while refreshing in the background.
     * All durations are in seconds. Both freshFor and expireAfter run from storage,
     * so expireAfter includes the fresh period.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     * @return TCacheValue
     */
    public function staleWhileRevalidate(
        UnitEnum|string $key,
        int $freshFor,
        int $expireAfter,
        int $lockFor,
        Closure $callback,
        bool $alwaysDefer = false,
        ?array $tags = null,
    ): mixed;

    /**
     * Serve stale values while refreshing in the background. Cache null results.
     * All durations are in seconds. Both freshFor and expireAfter run from storage,
     * so expireAfter includes the fresh period.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<BackedEnum|non-empty-string> $tags
     * @return TCacheValue
     */
    public function staleWhileRevalidateNullable(
        UnitEnum|string $key,
        int $freshFor,
        int $expireAfter,
        int $lockFor,
        Closure $callback,
        bool $alwaysDefer = false,
        ?array $tags = null,
    ): mixed;

    /**
     * Set the expiration of a cached item.
     */
    public function touch(UnitEnum|string $key, DateInterval|DateTimeInterface|int $ttl): bool;

    /**
     * Execute a callback while holding an atomic lock on a cache mutex to prevent overlapping calls.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     *
     * @throws LockTimeoutException
     */
    public function withoutOverlapping(UnitEnum|string $key, callable $callback, int $lockFor, int $waitFor = 10, ?string $owner = null): mixed;

    /**
     * Funnel a callback for a maximum number of simultaneous executions.
     */
    public function funnel(UnitEnum|string $name): ConcurrencyLimiterBuilder;

    /**
     * An absent key succeeds. A rejected deletion throws.
     */
    public function forget(UnitEnum|string $key): void;

    /**
     * Throws on rejection. Some keys may already have been removed.
     *
     * @param iterable<string|UnitEnum> $keys
     */
    public function forgetMany(iterable $keys): void;

    /**
     * Remove all items from the cache.
     */
    public function flush(): void;

    /**
     * Flush all locks from the cache store.
     */
    public function flushLocks(): void;

    /**
     * Remove every entry matching at least one tag. Throw on failure.
     *
     * @param non-empty-list<BackedEnum|non-empty-string> $tags
     */
    public function invalidateTags(array $tags): void;

    /**
     * Determine if the current store supports tags.
     */
    public function supportsTags(): bool;

    /**
     * Determine if the current store supports flushing locks.
     */
    public function supportsFlushingLocks(): bool;

    /**
     * Get the cache store name.
     */
    public function getName(): ?string;

    /**
     * Get the cache store implementation.
     */
    public function getStore(): Store;
}
