<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Passport\Integrations\Tenancy\Observers\PassportCredentialObserver;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;

/**
 * @phpstan-require-extends Token
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundPassportToken
{
    use TenantBoundCredential;

    /**
     * Boot tenant binding for the token model.
     */
    public static function bootTenantBoundPassportToken(): void
    {
        static::whenBooted(
            fn () => static::observe(PassportCredentialObserver::class),
        );
    }

    /**
     * Find a credential before applying the request's tenant authentication policy.
     */
    public static function findToken(string $id): ?static
    {
        return Container::getInstance()->make(TenancyManager::class)
            ->withoutTenantScope(static fn (): ?static => parent::findToken($id));
    }
}
