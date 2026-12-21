<?php

declare(strict_types=1);

namespace Hypervel\Socialite;

use Closure;
use Hypervel\Socialite\Contracts\Factory;
use Hypervel\Socialite\Contracts\User as UserContract;
use Hypervel\Socialite\Testing\SocialiteFake;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Facades\Facade;

/**
 * @method static TProvider buildOAuth2Provider<TProvider of \Hypervel\Socialite\Two\AbstractProvider>(class-string<TProvider> $provider, null|array<array-key, mixed> $config)
 * @method static \Hypervel\Socialite\Contracts\Provider driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Socialite\SocialiteManager extend(string $driver, Closure $callback)
 * @method static \Hypervel\Socialite\SocialiteManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static \Hypervel\Socialite\SocialiteManager setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static \Hypervel\Socialite\Contracts\Provider with(string $driver)
 *
 * @see \Hypervel\Socialite\SocialiteManager
 */
class Socialite extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return Factory::class;
    }

    /**
     * Register a fake Socialite instance.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     */
    #[TestsOnly]
    public static function fake(string $driver, UserContract|Closure|null $user = null): SocialiteFake
    {
        $root = static::getFacadeRoot();

        if ($root instanceof SocialiteFake) {
            $fake = $root;
        } else {
            $fake = new SocialiteFake($root);

            static::swap($fake);
        }

        return $fake->fake($driver, $user);
    }
}
