<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

class TenantPurged
{
    /**
     * Create a tenant-purged event.
     *
     * @param array<string, int> $tableStats
     */
    public function __construct(
        public readonly string $tenantKey,
        public readonly string $operationUuid,
        public readonly array $tableStats,
    ) {
    }
}
