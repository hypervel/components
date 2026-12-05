<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantArchived
{
    /**
     * Create a tenant-archived event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
