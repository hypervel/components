<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Container\Container as ContainerContract;
use UnitEnum;

use function Hypervel\Support\enum_value;
use function is_null;

/**
 * @method static void expire(UnitEnum|string $name, string|null $path = null, string|null $domain = null)
 * @method static void flushMacros()
 * @method static \Hypervel\Cookie\CookieJar flushQueuedCookies()
 * @method static void flushState()
 * @method static \Symfony\Component\HttpFoundation\Cookie forever(UnitEnum|string $name, string $value, string|null $path = null, string|null $domain = null, bool|null $secure = null, bool $httpOnly = true, bool $raw = false, string|null $sameSite = null)
 * @method static \Symfony\Component\HttpFoundation\Cookie forget(UnitEnum|string $name, string|null $path = null, string|null $domain = null)
 * @method static string|null getDecrypted(UnitEnum|string $name)
 * @method static array<int, \Symfony\Component\HttpFoundation\Cookie> getQueuedCookies()
 * @method static bool hasMacro(string $name)
 * @method static bool hasQueued(UnitEnum|string $key, string|null $path = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static \Symfony\Component\HttpFoundation\Cookie make(UnitEnum|string $name, string|null $value, int $minutes = 0, string|null $path = null, string|null $domain = null, bool|null $secure = null, bool $httpOnly = true, bool $raw = false, string|null $sameSite = null)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void queue(mixed ...$parameters)
 * @method static ($default is null ? null|\Symfony\Component\HttpFoundation\Cookie : \Symfony\Component\HttpFoundation\Cookie|TQueuedDefault) queued<TQueuedDefault>(UnitEnum|string $key, \Closure(): TQueuedDefault|TQueuedDefault $default = null, string|null $path = null)
 * @method static \Hypervel\Cookie\CookieJar setDefaultPathAndDomain(string $path, string|null $domain, bool|null $secure = false, string|null $sameSite = null)
 * @method static void unqueue(UnitEnum|string $name, string|null $path = null)
 *
 * @see \Hypervel\Cookie\CookieJar
 */
class Cookie extends Facade
{
    /**
     * Determine if a cookie exists on the request.
     */
    public static function has(UnitEnum|string $key): bool
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        /** @var ContainerContract $app */
        $app = static::$app;

        return ! is_null($app->make('request')->cookie($key));
    }

    /**
     * Retrieve a cookie from the request.
     *
     * @phpstan-return ($default is null ? null|string|array<array-key, mixed> : mixed)
     */
    public static function get(UnitEnum|string|null $key = null, mixed $default = null): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        /** @var ContainerContract $app */
        $app = static::$app;

        return $app->make('request')->cookie($key) ?? $default;
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'cookie';
    }
}
