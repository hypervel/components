<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy;

use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Http\Request;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Tenancy\Contracts\TokenTenantSource;

use function is_string;

class PassportTokenTenantSource implements TokenTenantSource
{
    /**
     * Create the Passport token tenant source.
     */
    public function __construct(protected AuthFactory $auth)
    {
    }

    /**
     * Return the tenant key carried by the active Passport guard credential.
     */
    public function tenantKeyFromRequest(Request $request): ?string
    {
        $guard = $this->auth->guard();

        if (! $guard instanceof TokenGuard) {
            return null;
        }

        $tenantKey = $guard->token()?->getAttribute('tenant_id');

        return is_string($tenantKey) && $tenantKey !== ''
            ? $tenantKey
            : null;
    }
}
