<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc;

use Closure;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Http\Request;

class TenancyGrpcAuthenticationMiddleware implements AuthenticatesRequests
{
    /**
     * Authenticate the integration fixture's bearer credential.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $subject = match (
            $request->headers->all('authorization')
        ) {
            ['Bearer tenant'] => new TenancyGrpcSubject(
                TenancyGrpcTenantRepository::TENANT_KEY,
                true,
            ),
            ['Bearer denied'] => new TenancyGrpcSubject(
                TenancyGrpcTenantRepository::TENANT_KEY,
                false,
            ),
            default => null,
        };

        $request->setUserResolver(
            static fn (): ?TenancyGrpcSubject => $subject,
        );

        return $next($request);
    }
}
