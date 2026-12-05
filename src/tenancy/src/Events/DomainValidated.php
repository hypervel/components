<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainValidated
{
    /**
     * Create a domain-validated event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
