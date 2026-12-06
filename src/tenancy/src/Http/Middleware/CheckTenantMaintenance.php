<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Database\Eloquent\Model;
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

        $headers = [];

        if ($tenant instanceof Model) {
            $retryAfter = data_get(
                $tenant->getAttribute('settings'),
                'maintenance.retry_after',
            );

            if (is_int($retryAfter) && $retryAfter >= 0) {
                $headers['Retry-After'] = $retryAfter;
            }
        }

        throw new HttpException(
            503,
            'Service Unavailable',
            null,
            $headers,
        );
    }
}
