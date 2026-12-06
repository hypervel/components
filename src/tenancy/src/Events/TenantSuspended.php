<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantSuspended
{
    /**
     * Create a tenant-suspended event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
