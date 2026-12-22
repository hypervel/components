<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

final readonly class PurgeDeliveryResult
{
    /**
     * Create a purge-delivery result.
     */
    public function __construct(
        public bool $completed,
        public bool $initialStageCompleted,
        public ?string $blockedBy = null,
    ) {
    }
}
