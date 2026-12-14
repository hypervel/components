<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static \Hypervel\Jwt\Contracts\BlacklistContract blacklist()
 * @method static \Hypervel\Jwt\Providers\Lcobucci createLcobucciDriver()
 * @method static array<string, mixed> decode(string $token, bool $validate = true, bool $checkBlacklist = true)
 * @method static \Hypervel\Jwt\Contracts\ProviderContract driver(\UnitEnum|string|null $driver = null)
 * @method static string encode(array<string, mixed> $payload)
 * @method static \Hypervel\Jwt\JwtManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Jwt\JwtManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static bool hasBlacklistEnabled()
 * @method static bool invalidate(string $token, bool $forceForever = false)
 * @method static string refresh(string $token, bool $forceForever = false, bool $resetClaims = false, array<string, mixed> $customClaims = [], int|false|null $ttl = false)
 * @method static \Hypervel\Jwt\JwtManager setContainer(\Hypervel\Contracts\Container\Container $container)
 *
 * @see \Hypervel\Jwt\JwtManager
 */
class Jwt extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'jwt';
    }
}
