<?php

declare(strict_types=1);

namespace Hypervel\Console\Concerns;

use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use InvalidArgumentException;

trait InteractsWithModules
{
    /**
     * Get the module selected with the command's "module" option.
     *
     * @throws InvalidArgumentException
     */
    protected function module(): ?Module
    {
        $name = $this->option('module');

        return $name === null
            ? null
            : $this->hypervel->make(ModuleRegistry::class)->findOrFail($name);
    }

    /**
     * Get the selected module, which must be one of the application's own modules.
     *
     * Commands that write files use this. A module installed in the vendor
     * directory belongs to its package.
     *
     * @throws InvalidArgumentException
     */
    protected function localModule(): ?Module
    {
        $module = $this->module();

        if ($module !== null && ! $module->local) {
            throw new InvalidArgumentException(
                "Module [{$module->name}] is installed as a vendor package and cannot be modified."
            );
        }

        return $module;
    }
}
