<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Telescope;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Tenancy\TenancyManager;

class TelescopeIntegration
{
    /**
     * Create the Telescope integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Register tenant attribution for Telescope entries.
     *
     * The runtime initializer invokes this once per worker; tests that call
     * it directly reset Telescope callbacks through flushState().
     */
    #[BootOnly]
    public function initialize(): void
    {
        if (
            ! $this->app->providerIsLoaded(TelescopeServiceProvider::class)
            || ! $this->config->boolean(
                'tenancy.integrations.telescope',
            )
        ) {
            return;
        }

        Telescope::tag(function (IncomingEntry $entry): array {
            $tenantKey = $this->tenancy->tenantKey();

            return $tenantKey === null ? [] : ['tenant:' . $tenantKey];
        });
    }
}
