<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static string|null blockDriver()
 * @method static int defaultRouteBlockLockSeconds()
 * @method static int defaultRouteBlockWaitSeconds()
 * @method static mixed driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Session\SessionManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Session\SessionManager forgetDrivers()
 * @method static \Hypervel\Session\UserSessions forUser(\Hypervel\Contracts\Auth\Authenticatable|string|int $user, \UnitEnum|string|null $guard = null)
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static array<string, mixed> getSessionConfig()
 * @method static \Hypervel\Session\SessionManager setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static void setDefaultDriver(\UnitEnum|string $name)
 * @method static bool shouldBlock()
 * @method static bool supportsUserSessionManagement()
 * @method static void ageFlashData()
 * @method static array<array-key, mixed> all()
 * @method static \Hypervel\Contracts\Cache\Repository cache()
 * @method static int|float decrement(\UnitEnum|string $key, int $amount = 1)
 * @method static array<array-key, mixed> except(array<int, string|\UnitEnum> $keys)
 * @method static bool exists(array<int, string|\UnitEnum>|string|\UnitEnum $key)
 * @method static void flash(\UnitEnum|string $key, mixed $value = true)
 * @method static void flashInput(array<array-key, mixed> $value)
 * @method static void flush()
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void forget(array<int, string|\UnitEnum>|string|\UnitEnum $keys)
 * @method static mixed get(\UnitEnum|string $key, mixed $default = null)
 * @method static \SessionHandlerInterface getHandler()
 * @method static string getId()
 * @method static string getName()
 * @method static mixed getOldInput(\UnitEnum|string|null $key = null, mixed $default = null)
 * @method static bool handlerNeedsRequest()
 * @method static bool has(array<int, string|\UnitEnum>|string|\UnitEnum $key)
 * @method static bool hasAny(array<int, string|\UnitEnum>|string|\UnitEnum $key)
 * @method static bool hasMacro(string $name)
 * @method static bool hasOldInput(\UnitEnum|string|null $key = null)
 * @method static bool hasPreviousUri()
 * @method static string id()
 * @method static int|float increment(\UnitEnum|string $key, int $amount = 1)
 * @method static bool invalidate()
 * @method static bool isReadOnly()
 * @method static bool isStarted()
 * @method static bool isValidId(string|null $id)
 * @method static void keep(null|array<int, string|\UnitEnum>|string|\UnitEnum $keys = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void markAsReadOnly()
 * @method static bool migrate(bool $destroy = false)
 * @method static bool missing(array<int, string|\UnitEnum>|string|\UnitEnum $key)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void now(\UnitEnum|string $key, mixed $value)
 * @method static array<array-key, mixed> only(array<int, string|\UnitEnum> $keys)
 * @method static void passwordConfirmed(string|null $guard = null)
 * @method static string|null previousRoute()
 * @method static \Hypervel\Support\Uri previousUri()
 * @method static string|null previousUrl()
 * @method static mixed pull(\UnitEnum|string $key, mixed $default = null)
 * @method static void push(\UnitEnum|string $key, mixed $value)
 * @method static void put(array<array-key, mixed>|string|\UnitEnum $key, mixed $value = null)
 * @method static void reflash()
 * @method static bool regenerate(bool $destroy = false)
 * @method static void regenerateToken()
 * @method static TValue remember<TValue>(\UnitEnum|string $key, (\Closure(): TValue) $callback)
 * @method static mixed remove(\UnitEnum|string $key)
 * @method static void replace(array<array-key, mixed> $attributes)
 * @method static void save()
 * @method static void setExists(bool $value)
 * @method static \SessionHandlerInterface setHandler(\SessionHandlerInterface $handler)
 * @method static void setId(string|null $id)
 * @method static void setName(string $name)
 * @method static void setPreviousRoute(string|null $route)
 * @method static void setPreviousUrl(string $url)
 * @method static void setRequestOnHandler(\Hypervel\Http\Request $request)
 * @method static bool start()
 * @method static string|null token()
 *
 * @see \Hypervel\Session\SessionManager
 */
class Session extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'session';
    }
}
