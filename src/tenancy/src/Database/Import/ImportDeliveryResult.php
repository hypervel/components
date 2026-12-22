<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Import;

final readonly class ImportDeliveryResult
{
    /**
     * Create an import-delivery result.
     */
    public function __construct(
        public bool $completed,
        public TenantImportCursor $cursor,
        public ?string $blockedBy = null,
        public bool $waiting = false,
    ) {
    }
}
