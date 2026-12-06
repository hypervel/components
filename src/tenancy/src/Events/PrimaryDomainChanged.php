<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class PrimaryDomainChanged
{
    /**
     * Create a primary-domain-changed event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
