<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\HttpKernel\Exception\HttpException;

class VerifyTenantAccess
{
    /**
     * Create the tenant-access middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected Repository $config,
    ) {
    }

    /**
     * Verify the authenticated subject may enter the current tenant.
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $mode = null,
    ): mixed {
        $tenant = $this->tenancy->tenant();

        if ($tenant === null) {
            if ($mode === 'optional') {
                return $next($request);
            }

            $this->deny();
        }

        $subject = $request->user();

        if ($subject === null) {
            return $next($request);
        }

        if (
            ! $subject instanceof HasTenantAccess
            || ! $subject->belongsToTenant($tenant)
        ) {
            $this->deny();
        }

        return $next($request);
    }

    /**
     * Throw the configured tenant-access denial.
     */
    protected function deny(): never
    {
        throw new HttpException(
            $this->config->integer('tenancy.access_denial_status'),
        );
    }
}
