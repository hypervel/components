<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Support\Attributes\TestsOnly;
use Mockery;
use Mockery\MockInterface;

/**
 * @method static \Hypervel\Cache\CacheManager allowSerializableClassesUsing((\Closure(): array<array-key, class-string>) $resolver)
 * @method static \Hypervel\Contracts\Cache\Repository build(array<string, mixed> $config)
 * @method static \Hypervel\Contracts\Cache\Repository driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Cache\CacheManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Cache\CacheManager forgetDriver(null|array<int, int|string|\UnitEnum>|string|\UnitEnum $name = null)
 * @method static string getDefaultDriver()
 * @method static void handleUnserializableClassUsing(callable|null $callback)
 * @method static \Hypervel\Contracts\Cache\Repository memo(\UnitEnum|string|null $driver = null)
 * @method static void purge(\UnitEnum|string|null $name = null)
 * @method static void refreshEventDispatcher()
 * @method static \Hypervel\Cache\Repository repository(\Hypervel\Contracts\Cache\Store $store, array<string, mixed> $config = [])
 * @method static \Hypervel\Contracts\Cache\Repository resolve(string $name)
 * @method static \Hypervel\Cache\CacheManager setApplication(\Hypervel\Contracts\Container\Container $app)
 * @method static void setDefaultDriver(\UnitEnum|string $name)
 * @method static \Hypervel\Contracts\Cache\Repository store(\UnitEnum|string|null $name = null)
 * @method static bool add(\UnitEnum|string $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl = null)
 * @method static array<array-key, mixed> array(\UnitEnum|string $key, null|array<array-key, mixed>|(\Closure(): (null|array<array-key, mixed>)) $default = null)
 * @method static bool boolean(\UnitEnum|string $key, null|bool|(\Closure(): (null|bool)) $default = null)
 * @method static bool clear()
 * @method static int|bool decrement(\UnitEnum|string $key, int $value = 1)
 * @method static bool delete(\UnitEnum|string $key)
 * @method static bool deleteMultiple(iterable<string|\UnitEnum> $keys)
 * @method static TCacheValue flexible<TCacheValue>(\UnitEnum|string $key, array{0: \DateInterval|\DateTimeInterface|int, 1: \DateInterval|\DateTimeInterface|int} $ttl, \Closure(): TCacheValue|TCacheValue $callback, null|array{seconds?: int, owner?: string} $lock = null, bool $alwaysDefer = false)
 * @method static TCacheValue flexibleNullable<TCacheValue>(\UnitEnum|string $key, array{0: \DateInterval|\DateTimeInterface|int, 1: \DateInterval|\DateTimeInterface|int} $ttl, \Closure(): TCacheValue|TCacheValue $callback, null|array{seconds?: int, owner?: string} $lock = null, bool $alwaysDefer = false)
 * @method static float float(\UnitEnum|string $key, null|(\Closure(): (null|float))|float $default = null)
 * @method static bool flush()
 * @method static bool flushLocks()
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static bool forever(\UnitEnum|string $key, mixed $value)
 * @method static bool forget(array<array-key, string|\UnitEnum>|string|\UnitEnum $key)
 * @method static \Hypervel\Cache\Limiters\ConcurrencyLimiterBuilder funnel(\UnitEnum|string $name)
 * @method static mixed get(array<array-key, mixed>|string|\UnitEnum $key, mixed $default = null)
 * @method static int|null getDefaultCacheTime()
 * @method static \Hypervel\Contracts\Events\Dispatcher|null getEventDispatcher()
 * @method static iterable<string, mixed> getMultiple(iterable<string|\UnitEnum> $keys, mixed $default = null)
 * @method static string|null getName()
 * @method static \Hypervel\Contracts\Cache\Store getStore()
 * @method static bool has(array<array-key, mixed>|string|\UnitEnum $key)
 * @method static bool hasMacro(string $name)
 * @method static int|bool increment(\UnitEnum|string $key, int $value = 1)
 * @method static int integer(\UnitEnum|string $key, null|(\Closure(): (null|int))|int $default = null)
 * @method static \Hypervel\Contracts\Cache\Lock lock(string $name, int $seconds = 0, string|null $owner = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static mixed macroCall(string $method, array<array-key, mixed> $parameters)
 * @method static array<array-key, mixed> many(array<array-key, mixed> $keys)
 * @method static bool missing(\UnitEnum|string $key)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static mixed pull(\UnitEnum|string $key, mixed $default = null)
 * @method static bool put(array<array-key, mixed>|string|\UnitEnum $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl = null)
 * @method static bool putMany(array<array-key, mixed> $values, \DateInterval|\DateTimeInterface|int|null $ttl = null)
 * @method static TCacheValue remember<TCacheValue>(\UnitEnum|string $key, \Closure|\DateInterval|\DateTimeInterface|int|null $ttl, (\Closure(): TCacheValue) $callback)
 * @method static TCacheValue rememberForever<TCacheValue>(\UnitEnum|string $key, (\Closure(): TCacheValue) $callback)
 * @method static TCacheValue rememberForeverNullable<TCacheValue>(\UnitEnum|string $key, (\Closure(): TCacheValue) $callback)
 * @method static TCacheValue rememberNullable<TCacheValue>(\UnitEnum|string $key, \DateInterval|\DateTimeInterface|int|null $ttl, (\Closure(): TCacheValue) $callback)
 * @method static array{TCacheValue, bool} rememberWithWarmth<TCacheValue>(\UnitEnum|string $key, \Closure|\DateInterval|\DateTimeInterface|int|null $ttl, (\Closure(): TCacheValue) $callback)
 * @method static \Hypervel\Contracts\Cache\Lock restoreLock(string $name, string $owner)
 * @method static TCacheValue sear<TCacheValue>(\UnitEnum|string $key, (\Closure(): TCacheValue) $callback)
 * @method static TCacheValue searNullable<TCacheValue>(\UnitEnum|string $key, (\Closure(): TCacheValue) $callback)
 * @method static bool set(\UnitEnum|string $key, mixed $value, \DateInterval|\DateTimeInterface|int|null $ttl = null)
 * @method static \Hypervel\Cache\Repository setDefaultCacheTime(int|null $seconds)
 * @method static void setEventDispatcher(\Hypervel\Contracts\Events\Dispatcher $events)
 * @method static bool setMultiple(iterable<array-key, mixed> $values, \DateInterval|\DateTimeInterface|int|null $ttl = null)
 * @method static \Hypervel\Cache\Repository setStore(\Hypervel\Contracts\Cache\Store $store)
 * @method static string string(\UnitEnum|string $key, null|(\Closure(): (null|string))|string $default = null)
 * @method static bool supportsFlushingLocks()
 * @method static bool supportsLocks()
 * @method static bool supportsTags()
 * @method static \Hypervel\Cache\TaggedCache tags(mixed $names)
 * @method static bool touch(\UnitEnum|string $key, \DateInterval|\DateTimeInterface|int $ttl)
 * @method static TReturn withoutOverlapping<TReturn>(\UnitEnum|string $key, (callable(): TReturn) $callback, int $lockFor = 0, int $waitFor = 10, string|null $owner = null)
 * @method static string getPrefix()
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
                return tap(Mockery::spy($instance)->makePartial(), function ($spy) {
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
