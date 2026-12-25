<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use __PHP_Incomplete_Class;
use ArrayAccess;
use BadMethodCallException;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Events\CacheFlushed;
use Hypervel\Cache\Events\CacheFlushFailed;
use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheLocksFlushed;
use Hypervel\Cache\Events\CacheLocksFlushFailed;
use Hypervel\Cache\Events\CacheLocksFlushing;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgetFailed;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\Events\KeyRetrievalFailed;
use Hypervel\Cache\Events\KeyWriteFailed;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\ManyKeysRetrievalFailed;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\Events\WritingManyKeys;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\Limiters\ConcurrencyLimiterBuilder;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Lock as LockContract;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\LockTimeoutException;
use Hypervel\Contracts\Cache\RawReadable;
use Hypervel\Contracts\Cache\Repository as CacheContract;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;
use UnitEnum;

use function array_keys;
use function array_map;
use function array_values;
use function ceil;
use function count;
use function filter_var;
use function func_get_args;
use function gettype;
use function Hypervel\Support\defer;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_null;
use function is_string;
use function iterator_to_array;
use function method_exists;
use function sprintf;

/**
 * @implements ArrayAccess<string|UnitEnum, mixed>
 *
 * @mixin Store
 */
class Repository implements ArrayAccess, AuthoritativeRawReadable, CacheContract, RawReadable
{
    use InteractsWithTime;
    use Macroable {
        __call as macroCall;
    }

    /**
     * The cache key prefix used to track when a flexible cache value was last refreshed.
     */
    public const string FLEXIBLE_CREATED_KEY_PREFIX = 'hypervel:cache:flexible:created:';

    /**
     * The number of keys removed together by a batched deleteMultiple() call.
     */
    private const int FORGET_BATCH_SIZE = 1000;

    /**
     * The cache store implementation.
     */
    protected Store $store;

    /**
     * The event dispatcher implementation.
     */
    protected ?Dispatcher $events = null;

    /**
     * The default number of seconds to store items.
     */
    protected ?int $default = 3600;

    /**
     * The cache store configuration.
     *
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * The callback to invoke when an unserializable class is encountered.
     */
    protected static ?Closure $unserializableClassHandler = null;

    /**
     * Create a new cache repository instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(Store $store, array $config = [])
    {
        $this->store = $store;
        $this->config = $config;
    }

    /**
     * Determine if an item exists in the cache.
     */
    public function has(array|UnitEnum|string $key): bool
    {
        if (is_array($key)) {
            $keys = [];

            foreach ($key as $name => $value) {
                $keys[] = is_string($name) ? $name : $value;
            }

            return ! in_array(null, $this->many($keys), true);
        }

        return ! is_null($this->get($key));
    }

    /**
     * Determine if an item doesn't exist in the cache.
     */
    public function missing(UnitEnum|string $key): bool
    {
        return ! $this->has($key);
    }

    /**
     * Retrieve an item from the cache by key.
     *
     * When an array is given, return a key-value map. Numeric entries are
     * requested keys, while string-keyed entries use their values as defaults.
     */
    public function get(array|UnitEnum|string $key, mixed $default = null): mixed
    {
        if (is_array($key)) {
            return $this->many($key);
        }

        // NullSentinel::unwrap collapses a cached sentinel to null, so a sentinel
        // and a genuine miss both resolve to the default — matching Laravel's
        // convention that `put('k', null)` + `get('k', 'default')` returns 'default'.
        return NullSentinel::unwrap($this->getRaw($key)) ?? value($default);
    }

    /**
     * Retrieve multiple items from the cache by key.
     *
     * Numeric entries are requested keys, while string-keyed entries use their
     * values as defaults. Missing keys without a default resolve to null.
     */
    public function many(array $keys): array
    {
        $resolvedKeys = [];

        foreach ($keys as $key => $value) {
            $resolvedKeys[] = is_string($key) ? $key : (string) ($value instanceof UnitEnum ? enum_value($value) : $value);
        }

        $results = [];

        foreach ($this->manyRaw($resolvedKeys) as $key => $value) {
            $results[$key] = $this->handleManyResult($keys, (string) $key, $value);
        }

        return $results;
    }

    /**
     * Retrieve multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     * @return iterable<array-key, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $resolvedKeys = [];

        foreach ($keys as $key) {
            $resolvedKeys[] = $key instanceof UnitEnum
                ? (string) enum_value($key)
                : (string) $key;
        }

        $values = $this->many($resolvedKeys);

        if ($default === null) {
            return $values;
        }

        $results = [];

        foreach ($values as $key => $value) {
            $results[$key] = $value ?? value($default);
        }

        return $results;
    }

    /**
     * Retrieve an item from the cache and delete it.
     */
    public function pull(UnitEnum|string $key, mixed $default = null): mixed
    {
        return tap($this->get($key, $default), function () use ($key) {
            $this->forget($key);
        });
    }

    /**
     * Retrieve a string item from the cache.
     *
     * @param null|(Closure(): (null|string))|string $default
     *
     * @throws InvalidArgumentException
     */
    public function string(UnitEnum|string $key, callable|string|null $default = null): string
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                sprintf('Cache value for key [%s] must be a string, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Retrieve an integer item from the cache.
     *
     * @param null|(Closure(): (null|int))|int $default
     *
     * @throws InvalidArgumentException
     */
    public function integer(UnitEnum|string $key, callable|int|null $default = null): int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (is_int($value)) {
            return $value;
        }

        // Use the filtered value for numeric Stringables; casting the object directly fails.
        $integer = is_float($value)
            ? Number::tryConvertFloatToInteger($value)
            : filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        if ($integer !== null) {
            return $integer;
        }

        throw new InvalidArgumentException(
            sprintf('Cache value for key [%s] must be an integer, %s given.', $key, gettype($value))
        );
    }

    /**
     * Retrieve a float item from the cache.
     *
     * @param null|(Closure(): (null|float))|float $default
     *
     * @throws InvalidArgumentException
     */
    public function float(UnitEnum|string $key, callable|float|null $default = null): float
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (is_float($value)) {
            return $value;
        }

        // Return the filtered value: a numeric Stringable passes the filter, but casting it to float fails.
        if (($float = filter_var($value, FILTER_VALIDATE_FLOAT)) !== false) {
            return $float;
        }

        throw new InvalidArgumentException(
            sprintf('Cache value for key [%s] must be a float, %s given.', $key, gettype($value))
        );
    }

    /**
     * Retrieve a boolean item from the cache.
     *
     * @param null|bool|(Closure(): (null|bool)) $default
     *
     * @throws InvalidArgumentException
     */
    public function boolean(UnitEnum|string $key, callable|bool|null $default = null): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (! is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Cache value for key [%s] must be a boolean, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Retrieve an array item from the cache.
     *
     * @param null|array<array-key, mixed>|(Closure(): (null|array<array-key, mixed>)) $default
     *
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function array(UnitEnum|string $key, callable|array|null $default = null): array
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (! is_array($value)) {
            throw new InvalidArgumentException(
                sprintf('Cache value for key [%s] must be an array, %s given.', $key, gettype($value))
            );
        }

        return $value;
    }

    /**
     * Store an item in the cache.
     */
    public function put(array|UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool
    {
        if (is_array($key)) {
            return $this->putMany($key, $value);
        }

        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($ttl === null) {
            return $this->forever($key, $value);
        }

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->forget($key);
        }

        if ($this->events?->hasListeners(WritingKey::class)) {
            $this->event(new WritingKey($this->getName(), $key, NullSentinel::unwrap($value), $seconds));
        }

        try {
            $result = $this->store->put($this->itemKey($key), $value, $seconds);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyWriteFailed::class)) {
                $this->event(new KeyWriteFailed(
                    $this->getName(),
                    $key,
                    NullSentinel::unwrap($value),
                    $seconds,
                    exception: $exception,
                ));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyWritten::class)) {
                $this->event(new KeyWritten($this->getName(), $key, NullSentinel::unwrap($value), $seconds));
            }
        } elseif ($this->events?->hasListeners(KeyWriteFailed::class)) {
            $this->event(new KeyWriteFailed($this->getName(), $key, NullSentinel::unwrap($value), $seconds));
        }

        return $result;
    }

    /**
     * Store an item in the cache.
     */
    public function set(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool
    {
        return $this->put($key, $value, $ttl);
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, DateInterval|DateTimeInterface|int|null $ttl = null): bool
    {
        if ($values === []) {
            return true;
        }

        if ($ttl === null) {
            return $this->putManyForever($values);
        }

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->deleteMultiple(array_map(static fn ($key) => (string) $key, array_keys($values)));
        }

        return $this->writeMany($values, $seconds);
    }

    /**
     * Store multiple items across every backing store when a failover store is present.
     *
     * Ordinary stores and custom repository overrides remain on put().
     *
     * @internal
     *
     * @param array<array-key, mixed> $values
     */
    public function putManyAcrossBackends(array $values, DateInterval|DateTimeInterface|int $ttl): bool
    {
        $store = $this->store;

        if (! ($store instanceof FailoverStore || $store instanceof StackStore || $store instanceof MemoizedStore)
            || ! $this->usesOwnMethod('put')
            || ! $this->usesOwnMethod('putMany')
            || ! $this->storeContainsFailoverStore()) {
            return $this->put($values, $ttl);
        }

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->deleteMultiple(array_map(static fn ($key) => (string) $key, array_keys($values)));
        }

        return $this->writeMany($values, $seconds, $store);
    }

    /**
     * Dispatch batch write events around a multi-key store write.
     *
     * @param array<array-key, mixed> $values
     */
    private function writeMany(
        array $values,
        int $seconds,
        FailoverStore|MemoizedStore|StackStore|null $acrossBackendsStore = null,
    ): bool {
        if ($this->events?->hasListeners(WritingManyKeys::class)) {
            $this->event(new WritingManyKeys(
                $this->getName(),
                array_map(static fn ($key) => (string) $key, array_keys($values)),
                array_map(NullSentinel::unwrap(...), array_values($values)),
                $seconds
            ));
        }

        try {
            $result = $acrossBackendsStore !== null
                ? $acrossBackendsStore->putManyAcrossBackends($values, $seconds)
                : $this->store->putMany($values, $seconds);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyWriteFailed::class)) {
                foreach ($values as $key => $value) {
                    $this->event(new KeyWriteFailed(
                        $this->getName(),
                        (string) $key,
                        NullSentinel::unwrap($value),
                        $seconds,
                        exception: $exception,
                    ));
                }
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyWritten::class)) {
                foreach ($values as $key => $value) {
                    $this->event(new KeyWritten($this->getName(), (string) $key, NullSentinel::unwrap($value), $seconds));
                }
            }
        } elseif ($this->events?->hasListeners(KeyWriteFailed::class)) {
            foreach ($values as $key => $value) {
                $this->event(new KeyWriteFailed($this->getName(), (string) $key, NullSentinel::unwrap($value), $seconds));
            }
        }

        return $result;
    }

    /**
     * Determine whether this repository's store graph contains a failover store.
     */
    private function storeContainsFailoverStore(): bool
    {
        $store = $this->store;

        while ($store instanceof MemoizedStore) {
            $store = $store->getInnerStore();
        }

        return $store instanceof FailoverStore
            || ($store instanceof StackStore && $store->containsFailoverStore());
    }

    /**
     * Store multiple items in the cache.
     */
    public function setMultiple(iterable $values, DateInterval|DateTimeInterface|int|null $ttl = null): bool
    {
        return $this->putMany(is_array($values) ? $values : iterator_to_array($values), $ttl);
    }

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl = null): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        // A memoized value may be stale, so the underlying repository decides.
        if ($this->store instanceof MemoizedStore) {
            return $this->store->add($this->itemKey($key), $value, $ttl);
        }

        $seconds = null;

        if ($ttl !== null) {
            $seconds = $this->getSeconds($ttl);

            if ($seconds <= 0) {
                return false;
            }

            // If the store has an "add" method we will call the method on the store so it
            // has a chance to override this logic. Some drivers better support the way
            // this operation should work with a total "atomic" implementation of it.
            if (method_exists($this->store, 'add')) {
                return $this->store->add(
                    $this->itemKey($key),
                    $value,
                    $seconds
                );
            }
        }

        // If the value did not exist in the cache, we will put the value in the cache
        // so it exists for subsequent requests. Then, we will return true so it is
        // easy to know if the value gets added. Otherwise, we will return false.
        // A cached null sentinel means the key exists, as it does for native adds.
        if (is_null($this->getRaw($key))) {
            return $this->put($key, $value, $seconds);
        }

        return false;
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->increment($key, $value);
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(UnitEnum|string $key, int $value = 1): bool|int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->store->decrement($key, $value);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(UnitEnum|string $key, mixed $value): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($this->events?->hasListeners(WritingKey::class)) {
            $this->event(new WritingKey($this->getName(), $key, NullSentinel::unwrap($value)));
        }

        try {
            $result = $this->store->forever($this->itemKey($key), $value);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyWriteFailed::class)) {
                $this->event(new KeyWriteFailed(
                    $this->getName(),
                    $key,
                    NullSentinel::unwrap($value),
                    exception: $exception,
                ));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyWritten::class)) {
                $this->event(new KeyWritten($this->getName(), $key, NullSentinel::unwrap($value)));
            }
        } elseif ($this->events?->hasListeners(KeyWriteFailed::class)) {
            $this->event(new KeyWriteFailed($this->getName(), $key, NullSentinel::unwrap($value)));
        }

        return $result;
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function remember(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
    ): mixed {
        return $this->rememberWithWarmth($key, $ttl, $callback)[0];
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return array{TCacheValue, bool} the cached value and whether it was warm
     */
    public function rememberWithWarmth(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
    ): array {
        $value = $this->getRawForRemember($key);

        if (! is_null($value)) {
            // Cached null sentinels are hits and remain internal to the repository.
            return [NullSentinel::unwrap($value), true];
        }

        // rememberNullable wraps null in a sentinel before it reaches this boundary.
        $value = $callback();

        $this->put($key, $value, value($ttl, $value));

        return [NullSentinel::unwrap($value), false];
    }

    /**
     * Retrieve an item for remember operations without unwrapping sentinels.
     */
    protected function getRawForRemember(UnitEnum|string $key): mixed
    {
        return $this->getRaw($key);
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result.
     *
     * Unlike remember(), a null return from $callback is stored (as the internal
     * NullSentinel::VALUE marker) and returned as null on subsequent calls rather
     * than triggering re-execution. Public accessors (get, many, pull, has, etc.)
     * unwrap the sentinel automatically — callers never see it.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function rememberNullable(UnitEnum|string $key, DateInterval|DateTimeInterface|int|null $ttl, Closure $callback): mixed
    {
        // @phpstan-ignore return.type (the underlying method unwraps the internal null marker)
        return $this->remember($key, $ttl, fn () => $callback() ?? NullSentinel::VALUE);
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function sear(UnitEnum|string $key, Closure $callback): mixed
    {
        return $this->rememberForever($key, $callback);
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * Alias for rememberForeverNullable().
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function searNullable(UnitEnum|string $key, Closure $callback): mixed
    {
        return $this->rememberForeverNullable($key, $callback);
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function rememberForever(UnitEnum|string $key, Closure $callback): mixed
    {
        $value = $this->getRawForRemember($key);

        if (! is_null($value)) {
            return NullSentinel::unwrap($value);
        }

        $this->forever($key, $value = $callback());

        return NullSentinel::unwrap($value);
    }

    /**
     * Get an item from the cache, or execute the given Closure and store the result forever.
     *
     * Unlike rememberForever(), a null return from $callback is stored (as the
     * internal NullSentinel::VALUE marker) and returned as null on subsequent
     * calls rather than triggering re-execution. Public accessors unwrap the
     * sentinel automatically.
     *
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function rememberForeverNullable(UnitEnum|string $key, Closure $callback): mixed
    {
        // @phpstan-ignore return.type (the underlying method unwraps the internal null marker)
        return $this->rememberForever($key, fn () => $callback() ?? NullSentinel::VALUE);
    }

    /**
     * Retrieve an item from the cache by key, refreshing it in the background if it is stale.
     *
     * @template TCacheValue
     *
     * @param array{ 0: DateInterval|DateTimeInterface|int, 1: DateInterval|DateTimeInterface|int } $ttl
     * @param (Closure(): TCacheValue)|TCacheValue $callback
     * @param null|array{ seconds?: int, owner?: string } $lock
     * @return TCacheValue
     */
    public function flexible(UnitEnum|string $key, array $ttl, mixed $callback, ?array $lock = null, bool $alwaysDefer = false): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $markerKey = self::FLEXIBLE_CREATED_KEY_PREFIX . $key;

        [$key => $value, $markerKey => $created] = $this->manyRaw([$key, $markerKey]);

        if (in_array(null, [$value, $created], true)) {
            $stored = value($callback);

            $this->putMany([
                $key => $stored,
                $markerKey => CarbonImmutable::now()->getTimestamp(),
            ], $ttl[1]);

            return NullSentinel::unwrap($stored);
        }

        if (($created + $this->getSeconds($ttl[0])) > CarbonImmutable::now()->getTimestamp()) {
            return NullSentinel::unwrap($value);
        }

        $refresh = function () use ($key, $markerKey, $ttl, $callback, $lock, $created) {
            $this->lock(
                "hypervel:cache:flexible:lock:{$this->itemKey($key)}",
                $lock['seconds'] ?? 0,
                $lock['owner'] ?? null,
            )->get(function () use ($key, $markerKey, $callback, $created, $ttl) {
                if ($created !== $this->getAuthoritativeRaw($markerKey)) {
                    return;
                }

                $this->putMany([
                    $key => value($callback),
                    $markerKey => CarbonImmutable::now()->getTimestamp(),
                ], $ttl[1]);
            });
        };

        defer($refresh, "hypervel:cache:flexible:{$this->itemKey($key)}", $alwaysDefer);

        return NullSentinel::unwrap($value);
    }

    /**
     * Retrieve an item from the cache by key, refreshing it in the background if it is stale.
     *
     * Unlike flexible(), a null return from $callback is stored (as the internal
     * NullSentinel::VALUE marker) and returned as null on subsequent calls rather
     * than triggering re-execution. Public accessors unwrap the sentinel
     * automatically.
     *
     * Inherits flexible()'s support matrix: unsupported on any-mode tagged caches
     * (tags()->flexibleNullable() on a TagMode::Any store throws the same
     * BadMethodCallException that tags()->flexible() does, because flexible()
     * internally reads via manyRaw() (initial batched read) and
     * getAuthoritativeRaw() (acquired-lock refresh read), both of which
     * AnyTaggedCache overrides to throw in any-mode).
     *
     * @template TCacheValue
     *
     * @param array{ 0: DateInterval|DateTimeInterface|int, 1: DateInterval|DateTimeInterface|int } $ttl
     * @param (Closure(): TCacheValue)|TCacheValue $callback
     * @param null|array{ seconds?: int, owner?: string } $lock
     * @return TCacheValue
     */
    public function flexibleNullable(UnitEnum|string $key, array $ttl, mixed $callback, ?array $lock = null, bool $alwaysDefer = false): mixed
    {
        // @phpstan-ignore return.type (the underlying method unwraps the internal null marker)
        return $this->flexible($key, $ttl, fn () => value($callback) ?? NullSentinel::VALUE, $lock, $alwaysDefer);
    }

    /**
     * Set the expiration of a cached item.
     */
    public function touch(UnitEnum|string $key, DateInterval|DateTimeInterface|int $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->forget($key);
        }

        return $this->store->touch($this->itemKey($key), $seconds);
    }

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
    public function withoutOverlapping(UnitEnum|string $key, callable $callback, int $lockFor = 0, int $waitFor = 10, ?string $owner = null): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        return $this->lock($key, $lockFor, $owner)->block($waitFor, $callback);
    }

    /**
     * Funnel a callback for a maximum number of simultaneous executions.
     */
    public function funnel(UnitEnum|string $name): ConcurrencyLimiterBuilder
    {
        if (! $this->supportsLocks()) {
            throw new BadMethodCallException('This cache store does not support locks.');
        }

        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        return new ConcurrencyLimiterBuilder($this, $name);
    }

    /**
     * Determine if the current store supports locks.
     */
    public function supportsLocks(): bool
    {
        return $this->store instanceof LockProvider && $this->store->supportsLocks();
    }

    /**
     * Get a lock instance.
     *
     * @throws BadMethodCallException
     * @throws NotSupportedException
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): LockContract
    {
        $store = $this->store;

        if (! $store instanceof LockProvider) {
            throw new BadMethodCallException('This cache store does not support locks.');
        }

        return $store->lock($name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     *
     * @throws BadMethodCallException
     * @throws NotSupportedException
     */
    public function restoreLock(string $name, string $owner): LockContract
    {
        $store = $this->store;

        if (! $store instanceof LockProvider) {
            throw new BadMethodCallException('This cache store does not support locks.');
        }

        return $store->restoreLock($name, $owner);
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(array|UnitEnum|string $key): bool
    {
        if (is_array($key)) {
            return $this->deleteMultiple($key);
        }

        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($this->events?->hasListeners(ForgettingKey::class)) {
            $this->event(new ForgettingKey($this->getName(), $key));
        }

        try {
            $result = $this->store->forget($this->itemKey($key));
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyForgetFailed::class)) {
                $this->event(new KeyForgetFailed($this->getName(), $key, exception: $exception));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyForgotten::class)) {
                $this->event(new KeyForgotten($this->getName(), $key));
            }
        } elseif ($this->events?->hasListeners(KeyForgetFailed::class)) {
            $this->event(new KeyForgetFailed($this->getName(), $key));
        }

        return $result;
    }

    /**
     * Remove an item from the cache.
     */
    public function delete(UnitEnum|string $key): bool
    {
        return $this->forget($key);
    }

    /**
     * Determine if this repository keeps the repository's own implementation of the given method.
     *
     * Items are only written or removed together when no subclass needs to see each one.
     */
    protected function usesOwnMethod(string $method): bool
    {
        return static::class === self::class || (new ReflectionMethod($this, $method))->class === self::class;
    }

    /**
     * Delete multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        $result = true;

        // Batched deletes dispatch no per-key events, so observed deletes keep the single-key path,
        // as do stores whose bulk method is only magic or not public.
        if (! method_exists($this->store, 'forgetManyKeys')
            || ! (new ReflectionMethod($this->store, 'forgetManyKeys'))->isPublic()
            || ! $this->usesOwnMethod('forget')
            || $this->hasListenersForAny(ForgettingKey::class, KeyForgotten::class, KeyForgetFailed::class)) {
            foreach ($keys as $key) {
                if (! $this->forget($key)) {
                    $result = false;
                }
            }

            return $result;
        }

        $batch = [];

        // Bounded batches keep a generator's keys streaming instead of holding them all.
        foreach ($keys as $key) {
            $batch[] = $this->itemKey($key instanceof UnitEnum ? (string) enum_value($key) : $key);

            if (count($batch) === self::FORGET_BATCH_SIZE) {
                $result = ! in_array(false, $this->store->forgetManyKeys($batch), true) && $result;
                $batch = [];
            }
        }

        return ($batch === [] || ! in_array(false, $this->store->forgetManyKeys($batch), true)) && $result;
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        // Forward through clear() so flush() emits the same events instead of bypassing them via __call().
        return $this->clear();
    }

    /**
     * Remove all items from the cache.
     */
    public function clear(): bool
    {
        if ($this->events?->hasListeners(CacheFlushing::class)) {
            $this->event(new CacheFlushing($this->getName()));
        }

        try {
            $result = $this->store->flush();
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(CacheFlushFailed::class)) {
                $this->event(new CacheFlushFailed($this->getName(), exception: $exception));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(CacheFlushed::class)) {
                $this->event(new CacheFlushed($this->getName()));
            }
        } elseif ($this->events?->hasListeners(CacheFlushFailed::class)) {
            $this->event(new CacheFlushFailed($this->getName()));
        }

        return $result;
    }

    /**
     * Flush all locks from the cache store.
     *
     * @throws BadMethodCallException
     */
    public function flushLocks(): bool
    {
        $store = $this->getStore();

        if (! $store instanceof CanFlushLocks || ! $store->supportsFlushingLocks()) {
            throw new BadMethodCallException('This cache store does not support flushing locks.');
        }

        if ($this->events?->hasListeners(CacheLocksFlushing::class)) {
            $this->event(new CacheLocksFlushing($this->getName()));
        }

        try {
            $result = $store->flushLocks();
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(CacheLocksFlushFailed::class)) {
                $this->event(new CacheLocksFlushFailed($this->getName(), exception: $exception));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(CacheLocksFlushed::class)) {
                $this->event(new CacheLocksFlushed($this->getName()));
            }
        } elseif ($this->events?->hasListeners(CacheLocksFlushFailed::class)) {
            $this->event(new CacheLocksFlushFailed($this->getName()));
        }

        return $result;
    }

    /**
     * Begin executing a new tags operation if the store supports it.
     *
     * @throws BadMethodCallException
     * @throws NotSupportedException
     */
    public function tags(mixed $names): TaggedCache
    {
        $store = $this->store;

        if (! $store instanceof TaggableStore) {
            throw new BadMethodCallException('This cache store does not support tagging.');
        }

        $names = is_array($names) ? $names : func_get_args();
        $names = array_map(
            fn (mixed $name): string => $name instanceof UnitEnum ? (string) enum_value($name) : (string) $name,
            $names
        );

        $cache = $store->tags($names);

        $cache->config = $this->config;

        if (! is_null($this->events)) {
            $cache->setEventDispatcher($this->events);
        }

        return $cache->setDefaultCacheTime($this->default);
    }

    /**
     * Determine if the current store supports tags.
     */
    public function supportsTags(): bool
    {
        return $this->store instanceof TaggableStore && $this->store->supportsTags();
    }

    /**
     * Determine if the current store supports flushing locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return $this->store instanceof CanFlushLocks && $this->store->supportsFlushingLocks();
    }

    /**
     * Get the default cache time.
     */
    public function getDefaultCacheTime(): ?int
    {
        return $this->default;
    }

    /**
     * Set the default cache time in seconds.
     *
     * Persists on the cached repository for the worker lifetime and
     * applies to every subsequent write that falls back to the default
     * TTL; per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setDefaultCacheTime(?int $seconds): static
    {
        $this->default = $seconds;

        return $this;
    }

    /**
     * Get the cache store implementation.
     */
    public function getStore(): Store
    {
        return $this->store;
    }

    /**
     * Set the cache store implementation.
     *
     * Replaces the backing store on the cached repository for the worker
     * lifetime; per-request use races and every concurrent read/write
     * through this repository would hit the wrong store.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setStore(Store $store): static
    {
        $this->store = $store;

        return $this;
    }

    /**
     * Get the event dispatcher instance.
     */
    public function getEventDispatcher(): ?Dispatcher
    {
        return $this->events;
    }

    /**
     * Set the event dispatcher instance.
     *
     * Persists on the cached repository for the worker lifetime; per-request
     * use races across coroutines. Reached by
     * CacheManager::refreshEventDispatcher() from Event::fake() / fakeFor().
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setEventDispatcher(Dispatcher $events): void
    {
        $this->events = $events;
    }

    /**
     * Register a callback to be invoked when an unserializable class is encountered.
     *
     * The callback persists for the worker lifetime and affects every
     * subsequent cache read.
     */
    #[BootOrTestsOnly]
    public static function handleUnserializableClassUsing(?callable $callback): void
    {
        static::$unserializableClassHandler = $callback === null
            ? null
            : Closure::fromCallable($callback);
    }

    /**
     * Get the cache store name.
     */
    public function getName(): ?string
    {
        return $this->config['store'] ?? null;
    }

    /**
     * Set the cache store name before sharing the repository.
     *
     * Changing a shared repository's name affects cache events
     * and queued unique-lock cleanup in every coroutine using that repository.
     *
     * @internal
     * @return $this
     */
    public function setName(string $name): static
    {
        $this->config['store'] = $name;

        return $this;
    }

    /**
     * Determine if a cached value exists.
     *
     * @param string|UnitEnum $offset
     */
    public function offsetExists($offset): bool
    {
        return $this->has($offset);
    }

    /**
     * Retrieve an item from the cache by key.
     *
     * @param string|UnitEnum $offset
     */
    public function offsetGet($offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Store an item in the cache for the default time.
     *
     * @param string|UnitEnum $offset
     * @param mixed $value
     */
    public function offsetSet($offset, $value): void
    {
        $this->put($offset, $value, $this->default);
    }

    /**
     * Remove an item from the cache.
     *
     * @param string|UnitEnum $offset
     */
    public function offsetUnset($offset): void
    {
        $this->forget($offset);
    }

    /**
     * Handle a result for the "many" method.
     *
     * @param array<array-key, mixed> $keys
     */
    protected function handleManyResult(array $keys, string $key, mixed $value): mixed
    {
        // Events are fired by manyRaw(). This method is a pure default resolver:
        // genuine miss (null) and cached-null (sentinel) both resolve to the
        // per-key default, matching get()'s convention.
        if (is_null($value) || $value === NullSentinel::VALUE) {
            // PHP stores canonical integer strings as integer keys, which are requested keys rather than defaults.
            return isset($keys[$key]) && (string) (int) $key !== $key ? value($keys[$key]) : null;
        }

        return $value;
    }

    /**
     * Store multiple items in the cache indefinitely.
     *
     * @param array<array-key, mixed> $values
     */
    protected function putManyForever(array $values): bool
    {
        // Batched writes dispatch no per-key events, so observed writes keep the single-key path,
        // as do stores whose bulk method is only magic or not public.
        if (count($values) > 1
            && method_exists($this->store, 'foreverMany')
            && (new ReflectionMethod($this->store, 'foreverMany'))->isPublic()
            && $this->usesOwnMethod('forever')
            && ! $this->hasListenersForAny(WritingKey::class, KeyWritten::class, KeyWriteFailed::class)) {
            $items = [];

            foreach ($values as $key => $value) {
                $items[$this->itemKey((string) $key)] = $value;
            }

            return ! in_array(false, $this->store->foreverMany($items), true);
        }

        $result = true;

        foreach ($values as $key => $value) {
            if (! $this->forever((string) $key, $value)) {
                $result = false;
            }
        }

        return $result;
    }

    /**
     * Format the key for a cache item.
     */
    protected function itemKey(string $key): string
    {
        return $key;
    }

    /**
     * Handle a cache value that contains an incomplete class.
     */
    protected function handleIncompleteClass(string $key, mixed $value): mixed
    {
        if (! $value instanceof __PHP_Incomplete_Class) {
            return $value;
        }

        $class = ((array) $value)['__PHP_Incomplete_Class_Name'] ?? null;

        if (static::$unserializableClassHandler !== null) {
            (static::$unserializableClassHandler)($key, $class);
        }

        return $value;
    }

    /**
     * Calculate the number of seconds for the given TTL.
     */
    protected function getSeconds(DateInterval|DateTimeInterface|int $ttl): int
    {
        $duration = $this->parseDateInterval($ttl);

        if ($duration instanceof DateTimeInterface) {
            $duration = (int) ceil(
                CarbonImmutable::now()->diffInMilliseconds($duration, false) / 1000
            );
        }

        return (int) ($duration > 0 ? $duration : 0);
    }

    /**
     * Fire an event for this cache instance.
     */
    protected function event(object $event): void
    {
        $this->events?->dispatch($event);
    }

    /**
     * Determine if any of the given events has listeners.
     *
     * @param class-string ...$events
     */
    private function hasListenersForAny(string ...$events): bool
    {
        foreach ($events as $event) {
            if ($this->events?->hasListeners($event)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retrieve an item from the cache by key without unwrapping sentinels.
     *
     * @internal For cache-layer sentinel-aware reads. Application code should
     *   use get(), which unwraps NullSentinel::VALUE to null.
     *
     * Fires the same RetrievingKey / CacheHit / CacheMissed events as get(),
     * so observability is unchanged — cached-null entries still fire CacheHit,
     * but the event payload is unwrapped to null to match the public API.
     *
     * Delegates to $this->store->getRaw() when the underlying store implements
     * RawReadable (wrapper stores that need to preserve sentinels across their
     * own internal indirection). Otherwise calls $this->store->get(), which
     * plain stores already implement as a raw read.
     *
     * See getAuthoritativeRaw() for coordination reads that must bypass a
     * non-authoritative wrapper layer.
     */
    public function getRaw(UnitEnum|string $key): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($this->events?->hasListeners(RetrievingKey::class)) {
            $this->event(new RetrievingKey($this->getName(), $key));
        }

        try {
            // Raw-readable wrappers already passed the value through an inner Repository.
            if ($this->store instanceof RawReadable) {
                $value = $this->store->getRaw($this->itemKey($key));
            } else {
                $value = $this->handleIncompleteClass(
                    $key,
                    $this->store->get($this->itemKey($key))
                );
            }
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyRetrievalFailed::class)) {
                $this->event(new KeyRetrievalFailed($this->getName(), $key, $exception));
            }

            throw $exception;
        }

        if (is_null($value)) {
            if ($this->events?->hasListeners(CacheMissed::class)) {
                $this->event(new CacheMissed($this->getName(), $key));
            }
        } elseif ($this->events?->hasListeners(CacheHit::class)) {
            $this->event(new CacheHit($this->getName(), $key, NullSentinel::unwrap($value)));
        }

        return $value;
    }

    /**
     * Retrieve an item without serving it from a non-authoritative read layer.
     *
     * @internal Used by cache coordination. Application code should use get().
     *
     * See getRaw() for ordinary sentinel-aware reads that may use an upper layer.
     */
    public function getAuthoritativeRaw(UnitEnum|string $key): mixed
    {
        $store = $this->store;

        if (! $store instanceof AuthoritativeRawReadable) {
            return $this->getRaw($key);
        }

        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($this->events?->hasListeners(RetrievingKey::class)) {
            $this->event(new RetrievingKey($this->getName(), $key));
        }

        try {
            $value = $store->getAuthoritativeRaw($this->itemKey($key));
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyRetrievalFailed::class)) {
                $this->event(new KeyRetrievalFailed($this->getName(), $key, $exception));
            }

            throw $exception;
        }

        if (is_null($value)) {
            if ($this->events?->hasListeners(CacheMissed::class)) {
                $this->event(new CacheMissed($this->getName(), $key));
            }
        } elseif ($this->events?->hasListeners(CacheHit::class)) {
            $this->event(new CacheHit($this->getName(), $key, NullSentinel::unwrap($value)));
        }

        return $value;
    }

    /**
     * Retrieve multiple items from the cache by key without unwrapping sentinels.
     *
     * @internal For cache-layer internal use. App code should use many(), which
     *   unwraps sentinels via handleManyResult().
     *
     * Batched raw-read counterpart to getRaw(). Used by flexible() to preserve
     * its single batched store read (avoiding a hot-path regression from
     * splitting into sequential get() calls), while still returning raw
     * sentinels so the caller can distinguish "cached sentinel = hit" from
     * "genuinely absent = miss".
     *
     * Applies itemKey() to each key so tag-namespacing works correctly on
     * TaggedCache / AllTaggedCache (which prepend hash('xxh128', $tagNamespace) . ':').
     * AnyTaggedCache overrides this method to throw, preserving the any-mode
     * invariant that reads through tags are rejected.
     *
     * Fires RetrievingManyKeys + per-key CacheHit/CacheMissed events, matching
     * the event shape of public many() calls. Store-read and incomplete-class
     * handler failures emit ManyKeysRetrievalFailed; success-listener failures
     * occur after retrieval has completed and are not relabeled as read failures.
     *
     * Delegates to $this->store->manyRaw() when the underlying store implements
     * RawReadable (MemoizedStore / FailoverStore). Otherwise calls
     * $this->store->many(), which plain stores already implement as a raw read.
     *
     * @param list<string> $keys
     * @return array<array-key, mixed> keyed by the input keys (not itemKey-prefixed);
     *                                 value may be null (miss), NullSentinel::VALUE (cached-null), or a real value
     */
    public function manyRaw(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        if ($this->events?->hasListeners(RetrievingManyKeys::class)) {
            $this->event(new RetrievingManyKeys($this->getName(), $keys));
        }

        $itemKeys = $keys;

        if (static::class !== self::class) {
            $itemKeys = [];

            foreach ($keys as $key) {
                $itemKeys[] = $this->itemKey($key);
            }
        }

        $rawReadable = $this->store instanceof RawReadable;

        try {
            $storeValues = $rawReadable
                ? $this->store->manyRaw($itemKeys)
                : $this->store->many($itemKeys);

            $result = [];
            foreach ($keys as $index => $key) {
                $value = $storeValues[$itemKeys[$index]] ?? null;

                // Raw-readable wrappers already passed the value through an inner Repository.
                if (! $rawReadable) {
                    $value = $this->handleIncompleteClass($key, $value);
                }

                $result[$key] = $value;
            }
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(ManyKeysRetrievalFailed::class)) {
                $this->event(new ManyKeysRetrievalFailed($this->getName(), $keys, $exception));
            }

            throw $exception;
        }

        // Defer terminals until every value is normalized so handler failure cannot follow partial success.
        // The outer fast path cannot miss a new listener because nothing yields before this method returns.
        if (
            $this->events?->hasListeners(CacheMissed::class)
            || $this->events?->hasListeners(CacheHit::class)
        ) {
            // PHP stores numeric-string keys as integers; event keys must be strings.
            foreach ($result as $key => $value) {
                // Keep the per-class checks live: an earlier hit listener may register
                // a miss listener, or vice versa, before a later result is dispatched.
                if (is_null($value)) {
                    if ($this->events?->hasListeners(CacheMissed::class)) {
                        $this->event(new CacheMissed($this->getName(), (string) $key));
                    }
                } elseif ($this->events?->hasListeners(CacheHit::class)) {
                    $this->event(new CacheHit($this->getName(), (string) $key, NullSentinel::unwrap($value)));
                }
            }
        }

        return $result;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        static::$unserializableClassHandler = null;
    }

    /**
     * Handle dynamic calls into macros or pass missing methods to the store.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->store->{$method}(...$parameters);
    }

    /**
     * Clone cache repository instance.
     */
    public function __clone(): void
    {
        $this->store = clone $this->store;
    }
}
