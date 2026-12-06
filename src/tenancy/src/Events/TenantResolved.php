<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;

class TenantResolved
{
    /**
     * Create a tenant-resolved event.
     */
    public function __construct(
        public readonly Tenant $tenant,
        public readonly ResolutionOutcome $resolution,
    ) {
    }
}
