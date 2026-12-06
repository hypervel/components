<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;

class TenantCreated
{
    /**
     * Create a tenant-created event.
     */
    public function __construct(
        public readonly Tenant $tenant,
    ) {
    }
}
