<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy;

use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

class FinalizePassportKeys implements TenantImportFinalizer
{
    /**
     * Create the Passport import finalizer.
     */
    public function __construct(protected SigningKeyRepository $keys)
    {
    }

    /**
     * Ensure the destination can sign tokens before the tenant becomes active.
     */
    public function finalize(TenantArchiveManifest $manifest, array $skippedRows): void
    {
        $this->keys->create();
    }
}
