<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

interface TenantImportFinalizer
{
    public const string TAG = 'tenancy.import_finalizers';

    /**
     * Finish destination setup before activation. A retry may repeat this step.
     *
     * @param array<string, int> $skippedRows
     */
    public function finalize(TenantArchiveManifest $manifest, array $skippedRows): void;
}
