<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Http\Request;
use Hypervel\Tenancy\Resolution\DomainRole;

interface UnresolvedTenantHandler
{
    /**
     * Handle an unresolved tenant request.
     */
    public function handle(Request $request, ?DomainRole $role): mixed;
}
