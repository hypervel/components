<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use function array_map;
use function hash;
use function serialize;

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

    /**
     * Identify the ordered deletion instructions approved for this purge.
     */
    public function fingerprint(): string
    {
        return hash('xxh128', serialize(array_map(static fn (TenantPurgePlanTable $table): array => $table->definition(), $this->tables)));
    }
}
