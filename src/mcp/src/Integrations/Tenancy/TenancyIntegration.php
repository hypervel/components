<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Integrations\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Mcp\Client\ResponseCache;
use Hypervel\Mcp\Server\Middleware\ValidateOrigin;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Tenancy\Http\Middleware\HandleTenantCors;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;

class TenancyIntegration
{
    /**
     * Create the MCP tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected TenancyManager $tenancy,
        protected TenantOriginGenerator $origins,
        protected SurfaceMatcher $surfaces,
    ) {
    }

    /**
     * Wire tenant origin validation, private response-cache scoping and request-state scoping.
     */
    public function boot(): void
    {
        $tenancy = $this->tenancy;
        $origins = $this->origins;
        $surfaces = $this->surfaces;

        ValidateOrigin::resolveServingOriginUsing(
            static function () use ($tenancy, $origins, $surfaces): ?string {
                $resolution = $tenancy->resolution();

                if ($resolution === null) {
                    return null;
                }

                $hostname = $surfaces->servingHostname($resolution);

                return $hostname !== null
                    ? $origins->generate($hostname, $resolution->role)
                    : null;
            },
        );

        ResponseCache::resolvePrivateScopeUsing(
            static fn (): ?string => $tenancy->tenantKey(),
        );

        JsonRpcRequest::resolveStateScopeUsing(
            static fn (): ?string => $tenancy->tenantKey(),
        );

        $this->app->booted(function (): void {
            $this->app->make(HttpKernelContract::class)
                ->addToMiddlewarePriorityAfter(
                    HandleTenantCors::class,
                    ValidateOrigin::class,
                );
        });
    }
}
