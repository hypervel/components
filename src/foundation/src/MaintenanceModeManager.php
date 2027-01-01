<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Foundation\MaintenanceMode;
use Hypervel\Support\Manager;

/**
 * @mixin MaintenanceMode
 */
class MaintenanceModeManager extends Manager
{
    /**
     * Create an instance of the file based maintenance driver.
     */
    protected function createFileDriver(): FileBasedMaintenanceMode
    {
        return new FileBasedMaintenanceMode;
    }

    /**
     * Create an instance of the array based maintenance driver.
     */
    protected function createArrayDriver(): ArrayMaintenanceMode
    {
        return new ArrayMaintenanceMode;
    }

    /**
     * Create an instance of the cache based maintenance driver.
     *
     * @throws BindingResolutionException
     */
    protected function createCacheDriver(): CacheBasedMaintenanceMode
    {
        return new CacheBasedMaintenanceMode(
            $this->container->make(CacheManager::class)->coordinationStore(),
            'hypervel:foundation:down'
        );
    }

    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('app.maintenance.driver');
    }
}
