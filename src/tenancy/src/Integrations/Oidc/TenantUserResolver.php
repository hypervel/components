<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc;

use Closure;
use Hypervel\Auth\AuthManager;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\UserResolver;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

use function is_string;

class TenantUserResolver extends UserResolver
{
    /**
     * Create the tenant identity user resolver.
     */
    public function __construct(
        AuthManager $auth,
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
    ) {
        parent::__construct($auth);
    }

    /**
     * Keep user lookup, claims and issuance inside the same trusted tenant context.
     *
     * @template TResult
     * @param Closure(OidcAuthenticatable): TResult $callback
     * @return TResult
     */
    public function withUser(Token $token, Closure $callback): mixed
    {
        $owner = $token->getAttribute('tenant_id');
        $current = $this->tenancy->tenant();

        if (! is_string($owner) || $owner === '' || ($current !== null && $current->getTenantKey() !== $owner)) {
            throw new IdentityUnavailableException('The identity credential does not belong to the current tenant.');
        }

        $tenant = $current ?? $this->tenants->findByKey($owner);

        if ($tenant === null || ! $tenant->isActive()) {
            throw new IdentityUnavailableException('The identity credential tenant is no longer available.');
        }

        $resolve = fn (): mixed => parent::withUser($token, static function (OidcAuthenticatable $user) use ($tenant, $callback): mixed {
            if (! $user instanceof HasTenantAccess || ! $user->belongsToTenant($tenant)) {
                throw new IdentityUnavailableException('The identity credential user no longer has access to its tenant.');
            }

            return $callback($user);
        });

        return $current === null ? $this->tenancy->forTenant($tenant, $resolve) : $resolve();
    }
}
