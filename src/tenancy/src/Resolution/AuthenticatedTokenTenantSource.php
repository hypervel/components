<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Sanctum\Contracts\HasApiTokens as HasApiTokensContract;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Tenancy\Contracts\TokenTenantSource;

use function class_exists;
use function is_string;

class AuthenticatedTokenTenantSource implements TokenTenantSource
{
    /**
     * Create the authenticated credential source.
     */
    public function __construct(protected AuthFactory $auth)
    {
    }

    /**
     * Return the tenant key carried by the selected guard's credential.
     */
    public function tenantKeyFromRequest(Request $request): ?string
    {
        $guard = $this->auth->guard();

        if ($guard instanceof TokenGuard) {
            $tenantKey = $guard->token()?->getAttribute('tenant_id');

            return is_string($tenantKey) && $tenantKey !== '' ? $tenantKey : null;
        }

        $user = $guard->user();

        if (
            ! $user instanceof Authenticatable
            || ! class_exists(Sanctum::class)
            || ! Sanctum::supportsTokens($user)
        ) {
            return null;
        }

        /** @var Authenticatable&HasApiTokensContract $user */
        $token = $user->currentAccessToken();

        if (! $token instanceof Model) {
            return null;
        }

        $tenantKey = $token->getAttribute('tenant_id');

        return is_string($tenantKey) && $tenantKey !== ''
            ? $tenantKey
            : null;
    }
}
