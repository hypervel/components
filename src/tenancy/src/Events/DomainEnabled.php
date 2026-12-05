<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainEnabled
{
    /**
     * Create a domain-enabled event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
