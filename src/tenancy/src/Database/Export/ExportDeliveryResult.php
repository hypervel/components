<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use LogicException;

final readonly class ExportDeliveryResult
{
    /**
     * Create an export-delivery result.
     */
    public function __construct(
        public bool $completed,
        public ?TenantArchiveManifest $manifest = null,
        public ?string $blockedBy = null,
    ) {
        if ($completed && $manifest === null) {
            throw new LogicException(
                'A completed export delivery must carry its published manifest.',
            );
        }
    }
}
