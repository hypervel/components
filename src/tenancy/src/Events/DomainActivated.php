<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainActivated
{
    /**
     * Create a domain-activated event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
