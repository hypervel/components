<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Integrations\Tenancy;

use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Http\Request;
use Hypervel\Jwt\JwtGuard;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Models\Tenant;

use function is_string;

class JwtTokenTenantSource implements TokenTenantSource
{
    /**
     * Create the JWT token tenant source.
     */
    public function __construct(protected AuthFactory $auth)
    {
    }

    /**
     * Return the tenant key carried by the active JWT guard credential.
     */
    public function tenantKeyFromRequest(Request $request): ?string
    {
        $guard = $this->auth->guard();

        if (! $guard instanceof JwtGuard) {
            return null;
        }

        if ($guard->user() === null) {
            return null;
        }

        $tenantKey = $guard->getPayload()[TenancyIntegration::TENANT_CLAIM] ?? null;

        return is_string($tenantKey) && Tenant::isCanonicalKey($tenantKey)
            ? $tenantKey
            : null;
    }
}
