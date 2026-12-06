<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Resolution\ResolverResult;

interface TenantResolver
{
    /**
     * Resolve a tenant from the request.
     */
    public function resolve(Request $request): ResolverResult;
}
