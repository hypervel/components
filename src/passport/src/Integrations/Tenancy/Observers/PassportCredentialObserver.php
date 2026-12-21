<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Observers;

use Hypervel\Auth\AuthManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Passport\AuthCode;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\DeviceCode;
use Hypervel\Passport\Passport;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use League\OAuth2\Server\Exception\OAuthServerException;

use function is_string;

class PassportCredentialObserver
{
    /**
     * Create the credential issuance observer.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected ClientRepository $clients,
        protected AuthManager $auth,
    ) {
    }

    /**
     * Bind credentials and recheck access before issuance commits.
     */
    public function creating(Model $credential): void
    {
        $tenant = $this->tenancy->tenant();
        $owner = $credential->getAttribute('tenant_id') ?? $tenant?->getTenantKey();
        $client = $credential instanceof Token || $credential instanceof DeviceCode
            ? $this->clients->findActive($credential->client_id)
            : null;

        if ($owner === null && ($credential instanceof DeviceCode
            || ($credential instanceof Token && $credential->user_id === null))) {
            $owner = $client !== null && $client::hasGlobalScope(TenantCredentialScope::class)
                ? $client->getAttribute('tenant_id')
                : null;
        }

        if (! is_string($owner) || $owner === '') {
            if ($credential instanceof DeviceCode) {
                throw OAuthServerException::unauthorizedClient('Shared clients must request device codes through a tenant-resolved endpoint.');
            }

            throw OAuthServerException::invalidGrant();
        }

        if ($tenant !== null && $tenant->getTenantKey() !== $owner) {
            throw match (true) {
                $credential instanceof AuthCode => OAuthServerException::accessDenied(),
                $credential instanceof DeviceCode => OAuthServerException::unauthorizedClient(),
                default => OAuthServerException::invalidGrant(),
            };
        }

        $tenant ??= $this->tenants->findByKey($owner);

        if ($tenant === null || ! $tenant->isActive()) {
            throw $credential instanceof DeviceCode
                ? OAuthServerException::unauthorizedClient()
                : OAuthServerException::invalidGrant();
        }

        $this->tenancy->ensureTenantWriteAllowed($credential::class);
        $credential->setAttribute('tenant_id', $owner);

        if (! $credential instanceof Token && ! $credential instanceof DeviceCode) {
            return;
        }

        if (! $client instanceof HasTenantAccess || ! $client->belongsToTenant($tenant)) {
            throw $credential instanceof DeviceCode
                ? OAuthServerException::unauthorizedClient()
                : OAuthServerException::invalidGrant();
        }

        if (! $credential instanceof Token || $credential->user_id === null) {
            return;
        }

        // The shared token endpoint has no tenant until the stored grant is read.
        // Establish it only for the saved provider's tenant-owned user lookup.
        if ($this->tenancy->tenantKey() === null) {
            $this->tenancy->forTenant($tenant, fn () => $this->ensureUserAccess($credential, $tenant));
        } else {
            $this->ensureUserAccess($credential, $tenant);
        }
    }

    /**
     * Require the token's recorded user to retain access to its tenant.
     */
    protected function ensureUserAccess(Token $token, Tenant $tenant): void
    {
        $provider = $this->auth->createUserProvider($token->provider ?? Passport::defaultProvider());
        $user = $provider?->retrieveById($token->user_id);

        if (! $user instanceof HasTenantAccess || ! $user->belongsToTenant($tenant)) {
            throw OAuthServerException::invalidGrant();
        }
    }
}
