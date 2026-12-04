<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;

final readonly class PurgeDeliveryResult
{
    /**
     * Create a purge-delivery result.
     *
     * @param array<string, int> $tableStats
     * @param null|class-string<TenantExternalStateCleaner> $blockedBy
     */
    public function __construct(
        public bool $completed,
        public array $tableStats,
        public bool $initialStageCompleted,
        public ?string $blockedBy = null,
    ) {
    }
}
