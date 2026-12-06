<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Fruitcake\Cors\CorsService;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Http\TenantCorsPolicy;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\HttpFoundation\Response;

class HandleTenantCors
{
    /**
     * Create the tenant CORS middleware.
     */
    public function __construct(
        protected TenantCorsPolicy $policy,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Handle CORS after route tenant resolution.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $outcome = $this->tenancy->resolution()
            ?? throw MisconfigurationException::because(
                'tenant CORS middleware requires a resolved tenant. Place [tenancy.resolve] before [tenancy.cors] on the route group.',
            );

        $cors = new CorsService(
            $this->policy->forResolvedRequest($request, $outcome),
        );

        $response = $cors->isPreflightRequest($request)
            ? $cors->handlePreflightRequest($request)
            : $cors->addActualRequestHeaders($next($request), $request);

        if ($request->getMethod() === 'OPTIONS') {
            $cors->varyHeader($response, 'Access-Control-Request-Method');
        }

        $cors->varyHeader($response, 'Origin');

        return $response;
    }
}
