<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainVerificationExpired
{
    /**
     * Create a domain-verification-expired event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
    ) {
    }
}
