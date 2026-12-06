<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Models\TenantDomain;

class DomainRenamed
{
    /**
     * Create a domain-renamed event.
     */
    public function __construct(
        public readonly TenantDomain $domain,
        public readonly string $oldHostname,
        public readonly string $newHostname,
    ) {
    }
}
