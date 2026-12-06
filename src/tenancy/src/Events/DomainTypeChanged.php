<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainTypeChanged
{
    /**
     * Create a domain-type-changed event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
