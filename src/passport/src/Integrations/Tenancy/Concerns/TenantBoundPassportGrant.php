<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Concerns;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Passport\Integrations\Tenancy\Observers\PassportCredentialObserver;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

/**
 * @phpstan-require-extends Model
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundPassportGrant
{
    use TenantBoundCredential;

    /**
     * Boot inherited tenant ownership for OAuth grants.
     */
    public static function bootTenantBoundPassportGrant(): void
    {
        static::whenBooted(
            fn () => static::observe(PassportCredentialObserver::class),
        );
    }
}
