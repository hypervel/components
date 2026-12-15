<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Integrations\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Mcp\Client\ResponseCache;
use Hypervel\Mcp\Server\Middleware\ValidateOrigin;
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
     * Wire tenant origin validation and private response-cache scoping.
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

                if ($resolution->domain !== null) {
                    return $origins->generate($resolution->domain->hostname, $resolution->role);
                }

                if ($resolution->role->isLandlord()) {
                    $hostname = $surfaces->landlordHostname();

                    return $hostname !== null
                        ? $origins->generate($hostname, $resolution->role)
                        : null;
                }

                return null;
            },
        );

        ResponseCache::resolvePrivateScopeUsing(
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
