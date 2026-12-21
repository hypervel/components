<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Support\Modules\ModuleRegistry;

/**
 * @method static array<string, \Hypervel\Support\Modules\Module> all()
 * @method static null|string classFromFile(string $path)
 * @method static array<int, string> dependenciesOf(string $name)
 * @method static array<string, \Hypervel\Support\Modules\Module> enabled()
 * @method static \Hypervel\Support\Modules\Module|null find(string $name)
 * @method static \Hypervel\Support\Modules\Module findOrFail(string $name)
 * @method static \Hypervel\Support\Modules\Module|null forClass(string $class)
 * @method static \Hypervel\Support\Modules\Module|null forPath(string $path)
 * @method static bool has(string $name)
 * @method static bool isEnabled(string $name)
 * @method static array<int, string> unknownDisabled()
 *
 * @see \Hypervel\Support\Modules\ModuleRegistry
 */
class Modules extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ModuleRegistry::class;
    }
}
