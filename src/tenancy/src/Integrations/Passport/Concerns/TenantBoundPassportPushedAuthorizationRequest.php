<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Passport\PushedAuthorizationRequest;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

/**
 * @phpstan-require-extends PushedAuthorizationRequest
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundPassportPushedAuthorizationRequest
{
    use TenantBoundCredential;

    /**
     * Bind pushed requests to the resolved authorization server's tenant.
     */
    public static function bootTenantBoundPassportPushedAuthorizationRequest(): void
    {
        static::creating(static::bindCredentialToCurrentTenant(...));
    }
}
