<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static string action(array<int, string>|string $action, mixed $parameters = [], bool $absolute = true)
 * @method static string asset(string $path, bool|null $secure = null)
 * @method static string assetFrom(string $root, string $path, bool|null $secure = null)
 * @method static string current()
 * @method static void defaults(array<string, mixed> $defaults)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void forceHttps(bool $force = true)
 * @method static void forceScheme(string|null $scheme)
 * @method static string format(string $root, string $path, \Hypervel\Routing\Route|null $route = null)
 * @method static \Hypervel\Routing\UrlGenerator formatHostUsing((\Closure(string, ?\Hypervel\Routing\Route): string) $callback)
 * @method static array<array-key, mixed> formatParameters(mixed $parameters)
 * @method static \Hypervel\Routing\UrlGenerator formatPathUsing(\Closure $callback)
 * @method static string formatRoot(string $scheme, string|null $root = null)
 * @method static string formatScheme(bool|null $secure = null)
 * @method static string full()
 * @method static array<string, mixed> getDefaultParameterOverrides()
 * @method static array<string, mixed> getDefaultParameters()
 * @method static string|null getForcedAssetOrigin()
 * @method static string|null getForcedOrigin()
 * @method static string|null getForcedScheme()
 * @method static \Hypervel\Http\Request getRequest()
 * @method static string|null getRootControllerNamespace()
 * @method static bool hasCorrectSignature(\Hypervel\Http\Request $request, bool $absolute = true, array<int, string>|\Closure $ignoreQuery = [])
 * @method static bool hasMacro(string $name)
 * @method static bool hasValidRelativeSignature(\Hypervel\Http\Request $request, array<int, string>|\Closure $ignoreQuery = [])
 * @method static bool hasValidSignature(\Hypervel\Http\Request $request, bool $absolute = true, array<int, string>|\Closure $ignoreQuery = [])
 * @method static bool isValidUrl(string $path)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Closure pathFormatter()
 * @method static string previous(string|bool $fallback = false)
 * @method static string previousPath(string|bool $fallback = false)
 * @method static string query(string $path, array<array-key, mixed> $query = [], mixed $extra = [], bool|null $secure = null)
 * @method static void resolveDefaultsUsing(null|(\Closure(): ?array<string, mixed>) $resolver)
 * @method static \Hypervel\Routing\UrlGenerator resolveMissingNamedRoutesUsing(callable $missingNamedRouteResolver)
 * @method static void resolveOriginUsing(null|(\Closure(): ?string) $resolver)
 * @method static string route(\BackedEnum|string $name, mixed $parameters = [], bool $absolute = true)
 * @method static string secure(string $path, mixed $parameters = [])
 * @method static string secureAsset(string $path)
 * @method static \Hypervel\Routing\UrlGenerator setKeyResolver(callable $keyResolver)
 * @method static void setRequest(\Hypervel\Http\Request $request)
 * @method static \Hypervel\Routing\UrlGenerator setRootControllerNamespace(string $rootNamespace)
 * @method static \Hypervel\Routing\UrlGenerator setRoutes(\Hypervel\Routing\RouteCollectionInterface $routes)
 * @method static \Hypervel\Routing\UrlGenerator setSessionResolver(callable $sessionResolver)
 * @method static bool signatureHasNotExpired(\Hypervel\Http\Request $request)
 * @method static string signedRoute(\BackedEnum|string $name, mixed $parameters = [], \DateInterval|\DateTimeInterface|int|null $expiration = null, bool $absolute = true)
 * @method static string temporarySignedRoute(\BackedEnum|string $name, \DateInterval|\DateTimeInterface|int $expiration, mixed $parameters = [], bool $absolute = true)
 * @method static string to(string $path, mixed $extra = [], bool|null $secure = null)
 * @method static string toRoute(\Hypervel\Routing\Route $route, mixed $parameters, bool $absolute)
 * @method static void useAssetOrigin(string|null $root)
 * @method static void useDefaults(null|array<string, mixed> $defaults)
 * @method static void useOrigin(string|null $root)
 * @method static \Hypervel\Routing\UrlGenerator withKeyResolver(callable $keyResolver)
 *
 * @see \Hypervel\Routing\UrlGenerator
 */
class URL extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'url';
    }
}
