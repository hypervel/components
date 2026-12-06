<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Container\Container;
use Hypervel\Passport\Consent;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * @phpstan-require-extends Consent
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundPassportConsent
{
    use TenantBoundCredential;

    /**
     * Bind new approvals to the tenant granting consent.
     */
    public static function bootTenantBoundPassportConsent(): void
    {
        static::creating(static function (Consent $consent): void {
            static::bindCredentialToCurrentTenant($consent);

            if (! Container::getInstance()->make(TenancyManager::class)->tenantOrFail()->isActive()) {
                throw OAuthServerException::accessDenied();
            }
        });
    }
}
