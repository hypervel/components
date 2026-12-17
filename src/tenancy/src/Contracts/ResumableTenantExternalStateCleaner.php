<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

interface ResumableTenantExternalStateCleaner extends TenantExternalStateCleaner
{
    /**
     * Advance one bounded, idempotent external-state cleanup pass from a saved cursor.
     *
     * @param array<string, mixed> $cursor
     */
    public function clean(Model&Tenant $tenant, array $cursor = []): TenantExternalStateCleanupResult;
}
