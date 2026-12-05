<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Http\Request;

interface TenantHeaderTrust
{
    /**
     * Determine whether the request may select a tenant by header.
     */
    public function trusts(Request $request, string $tenantKey): bool;
}
