<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Support\Attributes\TestsOnly;
use Mockery;
use Mockery\MockInterface;
use UnitEnum;
use WeakMap;

/**
 * @method static \Hypervel\Cache\CacheManager allowSerializableClassesUsing((\Closure(): array<array-key, class-string>) $resolver)
 * @method static \Hypervel\Contracts\Cache\Repository build(array<string, mixed> $config)
 * @method static \Hypervel\Contracts\Cache\Repository coordinationStore()
 * @method static \Hypervel\Cache\CacheManager extend(string $driver, \Closure $callback)
 * @method static void handleUnserializableClassUsing(callable|null $callback)
 * @method static \Hypervel\Contracts\Cache\Repository memo(UnitEnum|string|null $store = null)
 * @method static void refreshEventDispatcher()
 * @method static \Hypervel\Cache\ReplicaCacheReader replicaReader(UnitEnum|string $store)
 * @method static \Hypervel\Cache\Repository repository(\Hypervel\Contracts\Cache\Store $store, array<string, mixed> $config = [])
 * @method static \Hypervel\Cache\CacheManager setApplication(\Hypervel\Contracts\Container\Container $app)
 * @method static \Hypervel\Contracts\Cache\Repository store(UnitEnum|string|null $name = null)
 * @method static bool add(UnitEnum|string $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static array<array-key, mixed> array(UnitEnum|string $key, null|array<array-key, mixed>|(\Closure(): (null|array<array-key, mixed>)) $default = null)
 * @method static bool boolean(UnitEnum|string $key, null|bool|(\Closure(): (null|bool)) $default = null)
 * @method static float float(UnitEnum|string $key, null|(\Closure(): (null|float))|float $default = null)
 * @method static void flush()
 * @method static void flushLocks()
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void forget(UnitEnum|string $key)
 * @method static void forgetMany(iterable<string|UnitEnum> $keys)
 * @method static \Hypervel\Cache\Limiters\ConcurrencyLimiterBuilder funnel(UnitEnum|string $name)
 * @method static mixed get(array<array-key, mixed>|string|UnitEnum $key, mixed $default = null)
 * @method static \Hypervel\Contracts\Events\Dispatcher|null getEventDispatcher()
 * @method static array<array-key, mixed> getMany(iterable<string|UnitEnum> $keys, mixed $default = null)
 * @method static string|null getName()
 * @method static \Hypervel\Contracts\Cache\Store getStore()
 * @method static bool has(array<array-key, mixed>|string|UnitEnum $key)
 * @method static bool hasMacro(string $name)
 * @method static int increment(UnitEnum|string $key, int $value = 1, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static int integer(UnitEnum|string $key, null|(\Closure(): (null|int))|int $default = null)
 * @method static void invalidateTags(array<int, \BackedEnum|non-empty-string> $tags)
 * @method static \Hypervel\Contracts\Cache\Lock lock(string $name, int $seconds = 0, string|null $owner = null)
 * @method static void macro(string $name, callable $macro)
 * @method static array<array-key, mixed> many(array<array-key, mixed> $keys)
 * @method static bool missing(UnitEnum|string $key)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static mixed pull(UnitEnum|string $key, mixed $default = null)
 * @method static void put(UnitEnum|string $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static void putMany(array<array-key, mixed> $values, \DateInterval|\DateTimeInterface|int|null $ttl, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static TCacheValue remember<TCacheValue>(UnitEnum|string $key, \Closure|\DateInterval|\DateTimeInterface|int|null $ttl, (\Closure(): TCacheValue) $callback, null|non-empty-list<\BackedEnum|non-empty-string> $tags = null)
 * @method static TCacheValue rememberNullable<TCacheValue>(UnitEnum|string $key, null|\Closure(TCacheValue): (null|\DateInterval|\DateTimeInterface|int)|\DateInterval|\DateTimeInterface|int $ttl, (\Closure(): TCacheValue) $callback, null|non-empty-list<\BackedEnum|non-empty-string> $tags = null)
 * @method static array{TCacheValue, bool} rememberWithWarmth<TCacheValue>(UnitEnum|string $key, \Closure|\DateInterval|\DateTimeInterface|int|null $ttl, (\Closure(): TCacheValue) $callback, null|non-empty-list<\BackedEnum|non-empty-string> $tags = null)
 * @method static \Hypervel\Contracts\Cache\Lock restoreLock(string $name, string $owner)
 * @method static void setEventDispatcher(\Hypervel\Contracts\Events\Dispatcher $events)
 * @method static TCacheValue staleWhileRevalidate<TCacheValue>(UnitEnum|string $key, int $freshFor, int $expireAfter, int $lockFor, (\Closure(): TCacheValue) $callback, bool $alwaysDefer = false, null|non-empty-list<\BackedEnum|non-empty-string> $tags = null)
 * @method static TCacheValue staleWhileRevalidateNullable<TCacheValue>(UnitEnum|string $key, int $freshFor, int $expireAfter, int $lockFor, (\Closure(): TCacheValue) $callback, bool $alwaysDefer = false, null|non-empty-list<\BackedEnum|non-empty-string> $tags = null)
 * @method static string string(UnitEnum|string $key, null|(\Closure(): (null|string))|string $default = null)
 * @method static bool supportsFlushingLocks()
 * @method static bool supportsLocks()
 * @method static bool supportsTags()
 * @method static bool touch(UnitEnum|string $key, \DateInterval|\DateTimeInterface|int $ttl)
 * @method static bool tryPut(UnitEnum|string $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static bool tryPutMany(array<array-key, mixed> $values, \DateInterval|\DateTimeInterface|int|null $ttl, null|array<int, \BackedEnum|non-empty-string> $tags = null)
 * @method static TReturn withoutOverlapping<TReturn>(UnitEnum|string $key, (callable(): TReturn) $callback, int $lockFor, int $waitFor = 10, string|null $owner = null)
 *
 * @see \Hypervel\Cache\CacheManager
 * @see \Hypervel\Cache\Repository
 */
class Cache extends Facade
{
    /**
     * Initiate a spy on the cache facade.
     *
     * Uses a partial spy on the real instance so that methods like `memo()`
     * execute their real implementation while still recording calls.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     */
    #[TestsOnly]
    public static function spy(): ?MockInterface
    {
        if (! static::isMock()) {
            $class = static::getMockableClass();
            $instance = static::getFacadeRoot();

            if ($class && $instance) {
                return tap(Mockery::spy($instance)->makePartial(), function ($spy) use ($instance) {
                    $repositories = new WeakMap;
                    $spy->allows('memo')->andReturnUsing(static function (UnitEnum|string|null $store = null) use ($instance, $repositories) {
                        $repository = $instance->memo($store);

                        return $repositories[$repository] ??= Mockery::spy($repository);
                    });

                    static::swap($spy);
                });
            }

            return tap($class ? Mockery::spy($class) : Mockery::spy(), function ($spy) {
                static::swap($spy);
            });
        }

        return null;
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'cache';
    }
}
