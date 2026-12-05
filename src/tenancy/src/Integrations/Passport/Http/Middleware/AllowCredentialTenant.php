<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Http\Middleware;

use Closure;
use Hypervel\Http\Request;

class AllowCredentialTenant
{
    public const string ATTRIBUTE = '_tenancy.passport.credential_tenant';

    /**
     * Permit a shared protocol endpoint to validate a credential before resolving its owner.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        return $next($request);
    }
}
