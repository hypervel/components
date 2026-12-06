<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class RequireTenant
{
    /**
     * Create the tenant-requirement middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Require an established tenant.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->tenancy->hasTenant()) {
            $this->deny();
        }

        return $next($request);
    }

    /**
     * Throw the tenant-requirement denial.
     */
    protected function deny(): never
    {
        throw new NotFoundHttpException;
    }
}
