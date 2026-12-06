<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

class TenantExported
{
    /**
     * Create a tenant-exported event.
     */
    public function __construct(
        public readonly TenantArchiveManifest $manifest,
    ) {
    }
}
