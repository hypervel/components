<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Grpc\Fixtures\Tenancy;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;

class TenancyGrpcTenantHeaderTrust implements TenantHeaderTrust
{
    /**
     * Trust only calls carrying the integration fixture credential.
     */
    public function trusts(Request $request, string $tenantKey): bool
    {
        return $request->headers->all('x-tenancy-trusted') === ['yes'];
    }
}
