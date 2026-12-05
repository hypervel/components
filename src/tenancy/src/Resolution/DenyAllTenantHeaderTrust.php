<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;

class DenyAllTenantHeaderTrust implements TenantHeaderTrust
{
    /**
     * Deny tenant selection by header.
     */
    public function trusts(Request $request, string $tenantKey): bool
    {
        return false;
    }
}
