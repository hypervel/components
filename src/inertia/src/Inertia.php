<?php

declare(strict_types=1);

namespace Hypervel\Inertia;

use Hypervel\Support\Facades\Facade;

/**
 * @method static \Hypervel\Inertia\AlwaysProp always(mixed $value)
 * @method static \Hypervel\Http\RedirectResponse back(int $status = 302, array<string, string> $headers = [], string|false $fallback = false)
 * @method static array{__inertia: array{props: array<array-key, mixed>}} broadcastProps(array<array-key, mixed> $props)
 * @method static void clearHistory()
 * @method static void configureSsrRequestUsing(\Closure|null $callback = null)
 * @method static \Hypervel\Inertia\MergeProp deepMerge(mixed $value)
 * @method static \Hypervel\Inertia\DeferProp defer(callable $callback, string $group = 'default', bool $rescue = false)
 * @method static void disableSsr(\Closure|bool $condition = true)
 * @method static void encryptHistory(bool $encrypt = true)
 * @method static \Hypervel\Inertia\ResponseFactory flash(array<array-key, mixed>|\BackedEnum|string|\UnitEnum $key, mixed $value = null)
 * @method static void flushMacros()
 * @method static void flushShared()
 * @method static void flushState()
 * @method static \Hypervel\Inertia\ResponseFactory forgetFlashed(array<int, \BackedEnum|string|\UnitEnum>|\BackedEnum|string|\UnitEnum $keys, \Hypervel\Http\Request|null $request = null)
 * @method static array<array-key, mixed> getFlashed(\Hypervel\Http\Request|null $request = null)
 * @method static mixed getShared(string|null $key = null, mixed $default = null)
 * @method static string getVersion()
 * @method static void handleExceptionsUsing(callable $callback)
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Inertia\LiveProp live(mixed $value, null|array<int, string|object>|string|object $on = null, null|array<int, \Hypervel\Broadcasting\Channel|string>|\Hypervel\Broadcasting\Channel|string $channel = null, int|null $throttle = null)
 * @method static \Symfony\Component\HttpFoundation\Response location(\Symfony\Component\HttpFoundation\RedirectResponse|string $url)
 * @method static void macro(string $name, callable $macro)
 * @method static \Hypervel\Inertia\MergeProp merge(mixed $value)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Inertia\OnceProp once(callable $value)
 * @method static \Hypervel\Inertia\OptionalProp optional(callable $callback)
 * @method static void preserveFragment()
 * @method static array<array-key, mixed> pullFlashed(\Hypervel\Http\Request|null $request = null)
 * @method static \Hypervel\Inertia\Response render(\BackedEnum|string|\UnitEnum $component, array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>>|\Hypervel\Inertia\ProvidesInertiaProperties $props = [])
 * @method static void resolveUrlUsing(\Closure|null $urlResolver = null)
 * @method static \Hypervel\Inertia\ScrollProp<T> scroll<T>(T $value, string $wrapper = 'data', \Hypervel\Inertia\ProvidesScrollMetadata|callable|null $metadata = null)
 * @method static void setRootView(string $name)
 * @method static void share(array<array-key, mixed>|\Hypervel\Contracts\Support\Arrayable<array<array-key, mixed>>|\Hypervel\Inertia\ProvidesInertiaProperties|string $key, mixed $value = null)
 * @method static \Hypervel\Inertia\OnceProp shareOnce(string $key, callable $callback)
 * @method static void transformComponentUsing(\Closure|null $componentTransformer = null)
 * @method static void version(\Closure|string|null $version)
 * @method static void withoutSsr(array<int, string>|string $paths)
 *
 * @see \Hypervel\Inertia\ResponseFactory
 */
class Inertia extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ResponseFactory::class;
    }
}
