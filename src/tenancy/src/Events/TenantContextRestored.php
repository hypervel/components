<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class TenantContextRestored
{
    /**
     * Create a tenant-context-restored event.
     */
    public function __construct(
        public readonly string $tenantKey,
    ) {
    }
}
