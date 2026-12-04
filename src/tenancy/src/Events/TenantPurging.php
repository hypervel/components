<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class TenantPurging
{
    /**
     * Create a tenant-purging event.
     *
     * @param array<string, int> $tableStats
     */
    public function __construct(
        public readonly string $tenantKey,
        public readonly string $operationUuid,
        public readonly array $tableStats = [],
    ) {
    }
}
