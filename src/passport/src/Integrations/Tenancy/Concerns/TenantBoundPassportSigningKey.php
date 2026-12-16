<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Concerns;

use Hypervel\Passport\Integrations\Tenancy\Observers\PassportSigningKeyObserver;
use Hypervel\Passport\SigningKey;
use Hypervel\Tenancy\Concerns\TenantScoped;

/**
 * @phpstan-require-extends SigningKey
 */
trait TenantBoundPassportSigningKey
{
    use TenantScoped;

    /**
     * Publish key-set revisions with eventful key changes.
     */
    public static function bootTenantBoundPassportSigningKey(): void
    {
        static::whenBooted(fn () => static::observe(PassportSigningKeyObserver::class));
    }
}
