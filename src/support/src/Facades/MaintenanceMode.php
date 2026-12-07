<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Foundation\MaintenanceModeManager;

/**
 * @method static mixed driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Foundation\MaintenanceModeManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Foundation\MaintenanceModeManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static \Hypervel\Foundation\MaintenanceModeManager setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static void activate(array<array-key, mixed> $payload)
 * @method static bool active()
 * @method static array<array-key, mixed> data()
 * @method static void deactivate()
 *
 * @see \Hypervel\Foundation\MaintenanceModeManager
 */
class MaintenanceMode extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return MaintenanceModeManager::class;
    }
}
