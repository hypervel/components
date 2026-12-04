<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Tenancy\Enums\PurgeStrategy;

final readonly class TenantPurgePlanTable
{
    /**
     * Create a reviewed tenant-table purge fact.
     *
     * @param list<string> $deferredColumns
     */
    public function __construct(
        public string $table,
        public PurgeStrategy $strategy,
        public array $deferredColumns,
        public int $estimatedRows,
    ) {
    }
}
