<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use __PHP_Incomplete_Class;
use BackedEnum;
use BadMethodCallException;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Concerns\ReadsCacheEntries;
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
use Hypervel\Cache\Events\RetrievingKey;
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
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use UnitEnum;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function filter_var;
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
use function max;
use function method_exists;
use function sprintf;

class Repository implements AuthoritativeRawReadable, CacheContract, RawReadable
{
    use InteractsWithTime;
    use Macroable;
    use ReadsCacheEntries;

    private const int FORGET_BATCH_SIZE = 1000;

    /**
     * The cache store implementation.
     */
    protected readonly Store $store;

    /**
     * The event dispatcher implementation.
     */
    protected ?Dispatcher $events = null;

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

        // A cached null and a missing key both resolve to the default.
        return StoredValue::unwrap($this->getRaw($key)) ?? value($default);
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
            $name = is_string($key) ? $key : (string) ($value instanceof UnitEnum ? enum_value($value) : $value);
            $resolvedKeys[$name] = $name;
        }

        $resolvedKeys = array_values($resolvedKeys);
        $results = [];

        foreach ($this->manyRaw($resolvedKeys) as $key => $value) {
            $results[$key] = $this->handleManyResult($keys, (string) $key, $value);
        }

        return $results;
    }

    /**
     * Retrieve an item from the cache and delete it.
     */
    public function pull(UnitEnum|string $key, mixed $default = null): mixed
    {
        $value = $this->get($key);
        $this->forget($key);

        return $value ?? value($default);
    }

    /**
     * Retrieve a string item from the cache.
     *
     * @param null|(Closure(): (null|string))|string $default
     *
     * @throws InvalidArgumentException
     */
    public function string(UnitEnum|string $key, Closure|string|null $default = null): string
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
    public function integer(UnitEnum|string $key, Closure|int|null $default = null): int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (is_int($value)) {
            return $value;
        }

        $integer = match (true) {
            is_float($value) => Number::tryConvertFloatToInteger($value),
            is_bool($value) => null,
            default => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
        };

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
    public function float(UnitEnum|string $key, Closure|float|null $default = null): float
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $value = $this->get($key, $default);

        if (is_float($value)) {
            return $value;
        }

        if (! is_bool($value) && ($float = filter_var($value, FILTER_VALIDATE_FLOAT)) !== false) {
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
    public function boolean(UnitEnum|string $key, Closure|bool|null $default = null): bool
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
    public function array(UnitEnum|string $key, Closure|array|null $default = null): array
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

    public function put(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): void
    {
        if (! $this->tryPut($key, $value, $ttl, $tags)) {
            $this->rejected(__FUNCTION__);
        }
    }

    public function tryPut(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool
    {
        $tagged = $tags === null ? null : $this->prepareTags($tags);
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $seconds = $ttl === null ? null : $this->getSeconds($ttl);

        if ($seconds !== null && $seconds <= 0) {
            return $this->tryForget($key);
        }

        if ($this->events?->hasListeners(WritingKey::class)) {
            $this->event(new WritingKey($this->getName(), $key, StoredValue::unwrap($value), $seconds, $tags ?? []));
        }

        try {
            $result = match (true) {
                $tagged !== null => $tagged->put($key, $value, $seconds, $tags),
                $seconds === null => $this->store->forever($key, $value),
                default => $this->store->put($key, $value, $seconds),
            };
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyWriteFailed::class)) {
                $this->event(new KeyWriteFailed(
                    $this->getName(),
                    $key,
                    StoredValue::unwrap($value),
                    $seconds,
                    $tags ?? [],
                    exception: $exception,
                ));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyWritten::class)) {
                $this->event(new KeyWritten($this->getName(), $key, StoredValue::unwrap($value), $seconds, $tags ?? []));
            }
        } elseif ($this->events?->hasListeners(KeyWriteFailed::class)) {
            $this->event(new KeyWriteFailed($this->getName(), $key, StoredValue::unwrap($value), $seconds, $tags ?? []));
        }

        return $result;
    }

    public function putMany(array $values, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): void
    {
        if (! $this->tryPutMany($values, $ttl, $tags)) {
            $this->rejected(__FUNCTION__);
        }
    }

    public function tryPutMany(array $values, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool
    {
        $tagged = $tags === null ? null : $this->prepareTags($tags);
        if ($values === []) {
            return true;
        }

        if ($ttl === null && $tagged === null) {
            return $this->putManyForever($values);
        }

        $seconds = $ttl === null ? null : $this->getSeconds($ttl);

        if ($seconds !== null && $seconds <= 0) {
            return $this->tryForgetMany(array_map(static fn ($key) => (string) $key, array_keys($values)));
        }

        if ($this->events?->hasListeners(WritingManyKeys::class)) {
            $this->event(new WritingManyKeys(
                $this->getName(),
                array_map(static fn ($key) => (string) $key, array_keys($values)),
                array_map(StoredValue::unwrap(...), array_values($values)),
                $seconds,
                $tags ?? [],
            ));
        }

        try {
            $result = $tagged !== null
                ? $tagged->putMany($values, $seconds, $tags)
                : $this->store->putMany($values, $seconds);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyWriteFailed::class)) {
                foreach ($values as $key => $value) {
                    $this->event(new KeyWriteFailed(
                        $this->getName(),
                        (string) $key,
                        StoredValue::unwrap($value),
                        $seconds,
                        $tags ?? [],
                        exception: $exception,
                    ));
                }
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(KeyWritten::class)) {
                foreach ($values as $key => $value) {
                    $this->event(new KeyWritten($this->getName(), (string) $key, StoredValue::unwrap($value), $seconds, $tags ?? []));
                }
            }
        } elseif ($this->events?->hasListeners(KeyWriteFailed::class)) {
            foreach ($values as $key => $value) {
                $this->event(new KeyWriteFailed($this->getName(), (string) $key, StoredValue::unwrap($value), $seconds, $tags ?? []));
            }
        }

        return $result;
    }

    protected function rejected(string $operation): never
    {
        $store = $this->getName() ?? $this->store::class;

        throw new RuntimeException("Cache store [{$store}] rejected {$operation}().");
    }

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool
    {
        $tagged = $tags === null ? null : $this->prepareTags($tags);
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $seconds = $ttl === null ? null : $this->getSeconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            return false;
        }

        return $tagged !== null
            ? $tagged->add($key, $value, $seconds, $tags)
            : $this->store->add($key, $value, $seconds);
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(UnitEnum|string $key, int $value = 1, ?array $tags = null): int
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $result = $tags === null
            ? $this->store->increment($key, $value)
            : $this->prepareTags($tags)->increment($key, $value, $tags);

        if ($result === false) {
            $this->rejected(__FUNCTION__);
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
        ?array $tags = null,
    ): mixed {
        if ($tags !== null) {
            $this->prepareTags($tags);
        }

        $value = $this->getRaw($key);

        return $value === null
            ? $this->fill($key, $ttl, $callback, $tags)
            : StoredValue::unwrap($value);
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
        ?array $tags = null,
    ): array {
        if ($tags !== null) {
            $this->prepareTags($tags);
        }

        $value = $this->getRaw($key);

        return $value === null
            ? [$this->fill($key, $ttl, $callback, $tags), false]
            : [StoredValue::unwrap($value), true];
    }

    /**
     * @template TCacheValue
     *
     * @param null|(Closure(TCacheValue): (null|DateInterval|DateTimeInterface|int))|DateInterval|DateTimeInterface|int $ttl
     * @param Closure(): TCacheValue $callback
     * @param null|non-empty-list<non-empty-string> $tags
     * @return TCacheValue
     */
    private function fill(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
        ?array $tags,
        bool $cacheNull = false,
    ): mixed {
        $value = $callback();

        if ($value !== null || $cacheNull) {
            if ($ttl instanceof Closure) {
                $input = $value;
                $ttl = $ttl($input);
            }

            $this->tryPut($key, $value ?? StoredValue::NULL_SENTINEL, $ttl, $tags);
        }

        return $value;
    }

    /**
     * Cache the loader result even when it is null.
     *
     * @template TCacheValue
     *
     * @param null|(Closure(TCacheValue): (null|DateInterval|DateTimeInterface|int))|DateInterval|DateTimeInterface|int $ttl
     * @param Closure(): TCacheValue $callback
     *
     * @return TCacheValue
     */
    public function rememberNullable(
        UnitEnum|string $key,
        Closure|DateInterval|DateTimeInterface|int|null $ttl,
        Closure $callback,
        ?array $tags = null,
    ): mixed {
        if ($tags !== null) {
            $this->prepareTags($tags);
        }

        $value = $this->getRaw($key);

        return $value === null
            ? $this->fill($key, $ttl, $callback, $tags, cacheNull: true)
            : StoredValue::unwrap($value);
    }

    /**
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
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
    ): mixed {
        return $this->readRefreshable($key, $freshFor, $expireAfter, $lockFor, $callback, $alwaysDefer, $tags, cacheNull: false);
    }

    /**
     * @template TCacheValue
     *
     * @param Closure(): TCacheValue $callback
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
    ): mixed {
        return $this->readRefreshable($key, $freshFor, $expireAfter, $lockFor, $callback, $alwaysDefer, $tags, cacheNull: true);
    }

    /** @param null|non-empty-list<BackedEnum|non-empty-string> $tags */
    private function readRefreshable(
        UnitEnum|string $key,
        int $freshFor,
        int $expireAfter,
        int $lockFor,
        Closure $callback,
        bool $alwaysDefer,
        ?array $tags,
        bool $cacheNull,
    ): mixed {
        if ($freshFor < 0 || $freshFor >= $expireAfter) {
            throw new InvalidArgumentException('Require 0 <= freshFor < expireAfter in seconds. expireAfter includes the fresh period.');
        }

        $this->validateLockDuration($lockFor);
        if ($tags !== null) {
            $this->prepareTags($tags);
        }

        if (! $this->supportsLocks()) {
            throw new BadMethodCallException('This cache store does not support locks.');
        }

        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $entry = $this->getRaw($key);

        if (! StoredValue::isRefreshable($entry)) {
            return $this->fillRefreshable($key, $expireAfter, $callback, $cacheNull, $tags, replace: $entry !== null);
        }

        if ($entry['created'] + $freshFor <= CarbonImmutable::now()->getTimestamp()) {
            $generation = $entry['generation'];
            $refresh = function () use ($key, $generation, $expireAfter, $callback, $cacheNull, $tags): void {
                $current = $this->getAuthoritativeRaw($key);

                if (! StoredValue::isRefreshable($current) || $current['generation'] !== $generation) {
                    return;
                }

                unset($current);
                $this->fillRefreshable($key, $expireAfter, $callback, $cacheNull, $tags, replace: true);
            };

            defer(
                fn () => $this->lock("hypervel:cache:swr:lock:{$key}", $lockFor)->get($refresh),
                "hypervel:cache:swr:{$generation}",
                $alwaysDefer,
            );
        }

        return $entry['value'];
    }

    /** @param null|non-empty-list<non-empty-string> $tags */
    private function fillRefreshable(string $key, int $expireAfter, Closure $callback, bool $cacheNull, ?array $tags, bool $replace): mixed
    {
        $value = $callback();

        if ($value === null && ! $cacheNull) {
            if ($replace) {
                $this->forget($key);
            }

            return null;
        }

        $this->tryPut($key, StoredValue::refreshable($value), $expireAfter, $tags);

        return $value;
    }

    private function validateLockDuration(int $lockFor): void
    {
        if ($lockFor <= 0) {
            throw new InvalidArgumentException('lockFor must be a positive number of seconds.');
        }
    }

    /**
     * Set the expiration of a cached item.
     */
    public function touch(UnitEnum|string $key, DateInterval|DateTimeInterface|int $ttl): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        $seconds = $this->getSeconds($ttl);

        if ($seconds <= 0) {
            return $this->tryForget($key);
        }

        return $this->store->touch($key, $seconds);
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
    public function withoutOverlapping(UnitEnum|string $key, callable $callback, int $lockFor, int $waitFor = 10, ?string $owner = null): mixed
    {
        $this->validateLockDuration($lockFor);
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

    public function forget(UnitEnum|string $key): void
    {
        if (! $this->tryForget($key instanceof UnitEnum ? (string) enum_value($key) : $key)) {
            $this->rejected(__FUNCTION__);
        }
    }

    /** @internal Memoized stores and elapsed writes need the deletion result. */
    public function tryForget(string $key): bool
    {
        if ($this->events?->hasListeners(ForgettingKey::class)) {
            $this->event(new ForgettingKey($this->getName(), $key));
        }

        try {
            $result = $this->store->forget($key);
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
     * Determine if this repository keeps the repository's own implementation of the given method.
     *
     * Items are only written or removed together when no subclass needs to see each one.
     */
    protected function usesOwnMethod(string $method): bool
    {
        return static::class === self::class || (new ReflectionMethod($this, $method))->class === self::class;
    }

    public function forgetMany(iterable $keys): void
    {
        if (! $this->usesOwnMethod('forget')) {
            foreach ($keys as $key) {
                $this->forget($key);
            }

            return;
        }

        if (! $this->tryForgetMany($keys)) {
            $this->rejected(__FUNCTION__);
        }
    }

    /**
     * Delete multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     */
    private function tryForgetMany(iterable $keys): bool
    {
        $result = true;

        // Batched deletes dispatch no per-key events, so observed deletes keep the single-key path,
        // as do stores whose bulk method is only magic or not public.
        if (! method_exists($this->store, 'forgetManyKeys')
            || ! (new ReflectionMethod($this->store, 'forgetManyKeys'))->isPublic()
            || ! $this->usesOwnMethod('tryForget')
            || $this->hasListenersForAny(ForgettingKey::class, KeyForgotten::class, KeyForgetFailed::class)) {
            foreach ($keys as $key) {
                if (! $this->tryForget($key instanceof UnitEnum ? (string) enum_value($key) : $key)) {
                    $result = false;
                }
            }

            return $result;
        }

        $batch = [];

        // Bounded batches keep a generator's keys streaming instead of holding them all.
        foreach ($keys as $key) {
            $batch[] = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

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
    public function flush(): void
    {
        if (! $this->tryFlush()) {
            $this->rejected(__FUNCTION__);
        }
    }

    /** @internal */
    public function tryFlush(): bool
    {
        return $this->flushEntries(null);
    }

    /** @param null|non-empty-list<BackedEnum|non-empty-string> $tags */
    private function flushEntries(?array $tags): bool
    {
        if ($tags !== null) {
            $tagged = $this->prepareTags($tags);
        }

        if ($this->events?->hasListeners(CacheFlushing::class)) {
            $this->event(new CacheFlushing($this->getName(), $tags ?? []));
        }

        try {
            $result = $tags === null ? $this->store->flush() : $tagged->invalidateTags($tags);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(CacheFlushFailed::class)) {
                $this->event(new CacheFlushFailed($this->getName(), $tags ?? [], exception: $exception));
            }

            throw $exception;
        }

        if ($result) {
            if ($this->events?->hasListeners(CacheFlushed::class)) {
                $this->event(new CacheFlushed($this->getName(), $tags ?? []));
            }
        } elseif ($this->events?->hasListeners(CacheFlushFailed::class)) {
            $this->event(new CacheFlushFailed($this->getName(), $tags ?? []));
        }

        return $result;
    }

    /**
     * Flush all locks from the cache store.
     *
     * @throws BadMethodCallException
     */
    public function flushLocks(): void
    {
        if (! $this->tryFlushLocks()) {
            $this->rejected(__FUNCTION__);
        }
    }

    /** @internal */
    public function tryFlushLocks(): bool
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

    public function invalidateTags(array $tags): void
    {
        if (! $this->flushEntries($tags)) {
            $this->rejected(__FUNCTION__);
        }
    }

    /**
     * @param array<array-key, mixed> $tags
     * @param-out non-empty-list<non-empty-string> $tags
     */
    private function prepareTags(array &$tags): TaggableStore
    {
        if (! $this->store instanceof TaggableStore || ! $this->store->supportsTags()) {
            throw new BadMethodCallException('This cache store does not support tags. Use an array store or enable tags on a Redis store.');
        }

        if ($tags === [] || ! array_is_list($tags)) {
            throw new InvalidArgumentException('Cache tags must be a non-empty list.');
        }

        $names = [];
        foreach ($tags as $tag) {
            $name = $tag instanceof BackedEnum ? (string) $tag->value : $tag;
            if (! is_string($name) || $name === '') {
                throw new InvalidArgumentException('Use non-empty strings or backed enums for cache tags.');
            }

            $names[$name] = $name;
        }
        $tags = array_values($names);

        return $this->store;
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
     * Get the cache store implementation.
     */
    public function getStore(): Store
    {
        return $this->store;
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
     * Handle a result for the "many" method.
     *
     * @param array<array-key, mixed> $keys
     */
    protected function handleManyResult(array $keys, string $key, mixed $value): mixed
    {
        if (is_array($value)) {
            $value = StoredValue::unwrap($value);
        }

        if ($value === null) {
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
            && $this->usesOwnMethod('tryPut')
            && ! $this->hasListenersForAny(WritingKey::class, KeyWritten::class, KeyWriteFailed::class)) {
            return ! in_array(false, $this->store->foreverMany($values), true);
        }

        $result = true;

        foreach ($values as $key => $value) {
            if (! $this->tryPut((string) $key, $value, null)) {
                $result = false;
            }
        }

        return $result;
    }

    /**
     * Handle a cache value that contains an incomplete class.
     *
     * @internal
     */
    public function handleIncompleteClass(string $key, mixed $value): mixed
    {
        if (static::$unserializableClassHandler !== null) {
            $payload = StoredValue::unwrap($value);

            if ($payload instanceof __PHP_Incomplete_Class) {
                (static::$unserializableClassHandler)($key, ((array) $payload)['__PHP_Incomplete_Class_Name'] ?? null);
            }
        }

        return $value;
    }

    /**
     * Calculate the number of seconds for the given TTL.
     */
    protected function getSeconds(DateInterval|DateTimeInterface|int $ttl): int
    {
        return max(0, is_int($ttl) ? $ttl : $this->secondsUntilDeadline($ttl));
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
     * Retrieve an item without serving it from a non-authoritative read layer.
     *
     * @internal Used by cache coordination. Application code should use get().
     *
     * Use getRaw() when an upper layer may serve the value.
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
            $value = $store->getAuthoritativeRaw($key);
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
            $this->event(new CacheHit($this->getName(), $key, StoredValue::unwrap($value)));
        }

        return $value;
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
     * Clone cache repository instance.
     */
    public function __clone(): void
    {
        $this->store = clone $this->store;
    }
}
