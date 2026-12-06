<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static \Hypervel\Pipeline\Pipeline finally(\Closure $callback)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static bool hasMacro(string $name)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Pipeline\Pipeline pipe(mixed $pipes)
 * @method static \Hypervel\Pipeline\Pipeline send(mixed $passable)
 * @method static \Hypervel\Pipeline\Pipeline setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static mixed then(\Closure $destination)
 * @method static mixed thenReturn()
 * @method static \Hypervel\Pipeline\Pipeline through(mixed $pipes)
 * @method static \Closure toClosure(\Closure $destination)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Pipeline\Pipeline|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Pipeline\Pipeline, bool>|TUnlessReturnType : \Hypervel\Pipeline\Pipeline|TUnlessReturnType) : \Hypervel\Pipeline\Pipeline|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Pipeline\Pipeline): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Pipeline\Pipeline, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Pipeline\Pipeline, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static \Hypervel\Pipeline\Pipeline via(string $method)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Pipeline\Pipeline|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Pipeline\Pipeline, bool>|TWhenReturnType : \Hypervel\Pipeline\Pipeline|TWhenReturnType) : \Hypervel\Pipeline\Pipeline|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Pipeline\Pipeline): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Pipeline\Pipeline, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Pipeline\Pipeline, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 * @method static \Hypervel\Pipeline\Pipeline withinTransaction(\UnitEnum|string|false|null $withinTransaction = null)
 *
 * @see \Hypervel\Pipeline\Pipeline
 */
class Pipeline extends Facade
{
    /**
     * Indicates if the resolved instance should be cached.
     */
    protected static bool $cached = false;

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'pipeline';
    }
}
