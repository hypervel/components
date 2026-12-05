<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainAdded
{
    /**
     * Create a domain-added event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
