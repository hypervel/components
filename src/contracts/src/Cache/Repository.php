<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Limiters\ConcurrencyLimiterBuilder;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;
use UnitEnum;

/**
 * Includes the shared public cache operations omitted by Laravel's contract so callers can depend on this interface.
 */
interface Repository extends CacheInterface, LockProvider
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
    public function string(UnitEnum|string $key, callable|string|null $default = null): string;

    /**
     * Retrieve an integer item from the cache.
     *
     * @param null|(Closure(): (null|int))|int $default
     *
     * @throws InvalidArgumentException
     */
    public function integer(UnitEnum|string $key, callable|int|null $default = null): int;

    /**
     * Retrieve a float item from the cache.
     *
     * @param null|(Closure(): (null|float))|float $default
     *
     * @throws InvalidArgumentException
     */
    public function float(UnitEnum|string $key, callable|float|null $default = null): float;

    /**
     * Retrieve a boolean item from the cache.
     *
     * @param null|bool|(Closure(): (null|bool)) $default
     *
     * @throws InvalidArgumentException
     */
    public function boolean(UnitEnum|string $key, callable|bool|null $default = null): bool;

    /**
     * Retrieve an array item from the cache.
     *
     * @param null|array<array-key, mixed>|(Closure(): (null|array<array-key, mixed>)) $default
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function array(UnitEnum|string $key, callable|array|null $default = null): array;

    /**
     * Store an item in the cache.
     */
    public function set(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool;

    /**
     * Remove an item from the cache.
     */
    public function delete(UnitEnum|string $key): bool;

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
     * @return iterable<array-key, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable;

    /**
     * Store multiple items in the cache.
     *
     * @param iterable<array-key, mixed> $values
     */
    public function setMultiple(iterable $values, DateInterval|DateTimeInterface|int|null $ttl = null): bool;

    /**
     * Remove multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     */
    public function deleteMultiple(iterable $keys): bool;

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
     * Store an item in the cache.
     *
     * @param array<array-key, mixed>|string|UnitEnum $key
     */
    public function put(array|UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool;

    /**
     * Store multiple items in the cache for a given number of seconds.
     *
     * @param array<array-key, mixed> $values
     */
    public function putMany(array $values, DateInterval|DateTimeInterface|int|null $ttl = null): bool;

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool;

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int;

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int;

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(UnitEnum|string $key, mixed $value): bool;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function remember(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
    ): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return array{TCacheValue, bool} the cached value and whether it was warm
     */
    public function rememberWithWarmth(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
    ): array;

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function sear(UnitEnum|string $key, Closure $callback): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function rememberForever(UnitEnum|string $key, Closure $callback): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * Unlike remember(), a null return from $callback is stored and returned on
     * subsequent calls rather than triggering re-execution.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function rememberNullable(UnitEnum|string $key, DateInterval|DateTimeInterface|int|null $ttl, Closure $callback): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * Unlike rememberForever(), a null return from $callback is stored and returned
     * on subsequent calls rather than triggering re-execution.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function searNullable(UnitEnum|string $key, Closure $callback): mixed;

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * Unlike rememberForever(), a null return from $callback is stored and returned
     * on subsequent calls rather than triggering re-execution.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     * @return TCacheValue
     */
    public function rememberForeverNullable(UnitEnum|string $key, Closure $callback): mixed;

    /**
     * Retrieve an item from the cache by key, refreshing it in the background if it is stale.
     *
     * @template TCacheValue
     *
     * @param array{0: DateInterval|DateTimeInterface|int, 1: DateInterval|DateTimeInterface|int} $ttl
     * @param (Closure(): TCacheValue)|TCacheValue $callback
     * @param null|array{seconds?: int, owner?: string} $lock
     * @return TCacheValue
     */
    public function flexible(UnitEnum|string $key, array $ttl, mixed $callback, ?array $lock = null, bool $alwaysDefer = false): mixed;

    /**
     * Retrieve an item from the cache by key, refreshing it in the background if it is stale.
     *
     * Unlike flexible(), a null return from $callback is stored and returned on
     * subsequent calls rather than triggering re-execution.
     *
     * @template TCacheValue
     *
     * @param array{0: DateInterval|DateTimeInterface|int, 1: DateInterval|DateTimeInterface|int} $ttl
     * @param (Closure(): TCacheValue)|TCacheValue $callback
     * @param null|array{seconds?: int, owner?: string} $lock
     * @return TCacheValue
     */
    public function flexibleNullable(UnitEnum|string $key, array $ttl, mixed $callback, ?array $lock = null, bool $alwaysDefer = false): mixed;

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
    public function withoutOverlapping(UnitEnum|string $key, callable $callback, int $lockFor = 0, int $waitFor = 10, ?string $owner = null): mixed;

    /**
     * Funnel a callback for a maximum number of simultaneous executions.
     */
    public function funnel(UnitEnum|string $name): ConcurrencyLimiterBuilder;

    /**
     * Remove an item from the cache.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum $key
     */
    public function forget(array|UnitEnum|string $key): bool;

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool;

    /**
     * Flush all locks from the cache store.
     */
    public function flushLocks(): bool;

    /**
     * Begin executing a new tags operation if the store supports it.
     */
    public function tags(mixed $names): Repository;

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
