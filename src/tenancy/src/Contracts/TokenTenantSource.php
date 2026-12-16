<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Http\Request;

interface TokenTenantSource
{
    public const string TAG = 'tenancy.token-tenant-sources';

    /**
     * Return the tenant key carried by the authenticated credential.
     */
    public function tenantKeyFromRequest(Request $request): ?string;
}
