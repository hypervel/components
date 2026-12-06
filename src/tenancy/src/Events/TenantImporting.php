<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

class TenantImporting
{
    /**
     * Create a tenant-importing event.
     */
    public function __construct(
        public readonly TenantArchiveManifest $manifest,
    ) {
    }
}
