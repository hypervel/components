<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function is_int;

class CheckTenantMaintenance
{
    /**
     * Create the tenant-maintenance middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Reject requests while the current tenant is in maintenance.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $tenant = $this->tenancy->tenant();

        if (
            $tenant === null
            || $tenant->getTenantStatus() !== TenantStatus::Maintenance
        ) {
            return $next($request);
        }

        $configured = data_get(
            $tenant->getAttribute('settings'),
            'maintenance.retry_after',
        );
        $retryAfter = is_int($configured) && $configured >= 0
            ? $configured
            : null;

        $this->deny($retryAfter);
    }

    /**
     * Throw the tenant-maintenance denial.
     */
    protected function deny(?int $retryAfter): never
    {
        $headers = $retryAfter !== null
            ? ['Retry-After' => $retryAfter]
            : [];

        throw new HttpException(
            503,
            'Service Unavailable',
            null,
            $headers,
        );
    }
}
