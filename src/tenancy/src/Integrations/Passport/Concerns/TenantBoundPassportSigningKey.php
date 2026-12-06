<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Concerns;

use Hypervel\Passport\SigningKey;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Observers\PassportSigningKeyObserver;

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
