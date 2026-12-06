<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenancyManager;

class BypassTenancy
{
    /**
     * Create the tenancy-bypass middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Run the downstream request without tenant query scoping.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        return $this->tenancy->withoutTenantScope(
            fn (): mixed => $next($request),
        );
    }
}
