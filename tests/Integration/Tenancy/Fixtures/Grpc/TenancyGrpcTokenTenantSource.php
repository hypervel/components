<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TokenTenantSource;

class TenancyGrpcTokenTenantSource implements TokenTenantSource
{
    /**
     * Return the fixture credential's tenant key.
     */
    public function tenantKeyFromRequest(Request $request): ?string
    {
        $subject = $request->user();

        return $subject instanceof TenancyGrpcSubject
            ? $subject->tenantKey
            : null;
    }
}
