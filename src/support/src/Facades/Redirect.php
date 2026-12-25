<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static \Hypervel\Http\RedirectResponse action(array<int, string>|string $action, mixed $parameters = [], int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse away(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse back(int $status = 302, array<string, mixed> $headers = [], string|false $fallback = false, bool $enforceSameOrigin = true)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static string|null getIntendedUrl()
 * @method static \Hypervel\Routing\UrlGenerator getUrlGenerator()
 * @method static \Hypervel\Http\RedirectResponse guest(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Http\RedirectResponse intended((\Closure(): string)|string $default = '/', int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 * @method static void macro(string $name, callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Http\RedirectResponse refresh(int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse route(\BackedEnum|string $route, mixed $parameters = [], int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse secure(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Routing\Redirector setIntendedUrl(string $url)
 * @method static void setSession(\Hypervel\Session\Store $session)
 * @method static \Hypervel\Http\RedirectResponse signedRoute(\BackedEnum|string $route, mixed $parameters = [], \DateInterval|\DateTimeInterface|int|null $expiration = null, int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse temporarySignedRoute(\BackedEnum|string $route, \DateInterval|\DateTimeInterface|int $expiration, mixed $parameters = [], int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse to(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 *
 * @see \Hypervel\Routing\Redirector
 */
class Redirect extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'redirect';
    }
}
