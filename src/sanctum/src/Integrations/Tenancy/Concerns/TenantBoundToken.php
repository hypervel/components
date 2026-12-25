<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Integrations\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;
use SensitiveParameter;

/**
 * @phpstan-require-extends Model
 * @phpstan-require-implements HasTenantAccess
 */
trait TenantBoundToken
{
    use TenantBoundCredential;

    /**
     * Boot tenant binding for the token model.
     */
    public static function bootTenantBoundToken(): void
    {
        static::creating(static::bindCredentialToCurrentTenant(...));
    }

    /**
     * Find a credential before applying the request's tenant authentication policy.
     */
    public static function findToken(#[SensitiveParameter] string $token): ?static
    {
        return Container::getInstance()->make(TenancyManager::class)
            ->withoutTenantScope(static fn (): ?static => parent::findToken($token));
    }
}
