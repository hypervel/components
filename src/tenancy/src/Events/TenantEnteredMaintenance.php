<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantEnteredMaintenance
{
    /**
     * Create a tenant-entered-maintenance event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
