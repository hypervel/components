<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantExitedMaintenance
{
    /**
     * Create a tenant-exited-maintenance event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
