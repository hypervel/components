<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Import;

use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;

final readonly class ImportDeliveryResult
{
    /**
     * Create an import-delivery result.
     *
     * @param null|class-string<TenantExternalStateCleaner> $blockedBy
     */
    public function __construct(
        public bool $completed,
        public TenantImportCursor $cursor,
        public ?string $blockedBy = null,
    ) {
    }
}
