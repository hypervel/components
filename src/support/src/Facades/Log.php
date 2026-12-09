<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static void alert(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static \Psr\Log\LoggerInterface build(array<string, mixed> $config)
 * @method static \Psr\Log\LoggerInterface channel(\UnitEnum|string|null $channel = null)
 * @method static void critical(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static void debug(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static \Psr\Log\LoggerInterface driver(\UnitEnum|string|null $driver = null)
 * @method static void emergency(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static void error(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static \Hypervel\Log\LogManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Log\LogManager flushSharedContext()
 * @method static void forgetChannel(\UnitEnum|string|null $driver = null)
 * @method static array<array-key, \Hypervel\Log\Logger> getChannels()
 * @method static string|null getDefaultDriver()
 * @method static void info(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static void log(string $level, array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static void notice(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static \Hypervel\Log\LogManager setApplication(\Hypervel\Contracts\Foundation\Application $app)
 * @method static void setDefaultDriver(\UnitEnum|string $name)
 * @method static \Hypervel\Log\LogManager shareContext(array<array-key, mixed> $context)
 * @method static array<array-key, mixed> sharedContext()
 * @method static \Psr\Log\LoggerInterface stack(array<int, null|\Psr\Log\LoggerInterface|string|\UnitEnum> $channels, string|null $channel = null)
 * @method static void warning(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, mixed[] $context = [])
 * @method static \Hypervel\Log\LogManager withoutContext(null|array<int, int|string> $keys = null)
 * @method static array<array-key, mixed> getContext()
 * @method static \Hypervel\Contracts\Events\Dispatcher|null getEventDispatcher()
 * @method static \Psr\Log\LoggerInterface getLogger()
 * @method static void listen(\Closure $callback)
 * @method static void setEventDispatcher(\Hypervel\Contracts\Events\Dispatcher $dispatcher)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Log\Logger|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Log\Logger, bool>|TUnlessReturnType : \Hypervel\Log\Logger|TUnlessReturnType) : \Hypervel\Log\Logger|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Log\Logger): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Log\Logger, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Log\Logger, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Log\Logger|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Log\Logger, bool>|TWhenReturnType : \Hypervel\Log\Logger|TWhenReturnType) : \Hypervel\Log\Logger|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Log\Logger): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Log\Logger, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Log\Logger, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 * @method static \Hypervel\Log\Logger withContext(array<array-key, mixed> $context = [])
 * @method static \Hypervel\Log\Logger withName(string $name)
 * @method static void write(string $level, array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable|\Hypervel\Contracts\Support\Jsonable|string|\Stringable $message, array<array-key, mixed> $context = [])
 *
 * @see \Hypervel\Log\LogManager
 */
class Log extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'log';
    }
}
