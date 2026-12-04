<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

final readonly class TenantPurgePlan
{
    /**
     * Create a reviewed tenant purge plan.
     *
     * @param list<TenantPurgePlanTable> $tables
     */
    public function __construct(
        public array $tables,
    ) {
    }
}
