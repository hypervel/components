<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantRestored
{
    /**
     * Create a tenant-restored event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
