<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Events;

use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

class TenantImported
{
    /**
     * Create a tenant-imported event.
     *
     * @param array<string, int> $skippedRows the archive rows the destination did not keep, by table
     */
    public function __construct(
        public readonly TenantArchiveManifest $manifest,
        public readonly array $skippedRows,
    ) {
    }
}
