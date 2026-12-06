<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantRepository;

/**
 * @phpstan-require-extends Model
 * @phpstan-require-implements HasTenantAccess
 */
trait HasTenantAccessGrants
{
    /**
     * Return access grants for the current tenant.
     *
     * @return MorphMany<Model, $this>
     */
    public function tenantAccessGrants(): MorphMany
    {
        $class = Container::getInstance()
            ->make(Repository::class)
            ->string('tenancy.access_grants.model');

        return $this->morphMany($class, 'subject');
    }

    /**
     * Determine whether this subject may access a tenant.
     */
    public function belongsToTenant(Tenant|string $tenant): bool
    {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->find($this, $tenant) !== null;
    }

    /**
     * Return this subject's platform grant type for a tenant.
     */
    public function grantTypeFor(Tenant|string $tenant): ?string
    {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->find($this, $tenant)?->grantType;
    }

    /**
     * Determine whether this subject has a platform grant type.
     */
    public function hasGrantType(
        Tenant|string $tenant,
        string $type,
    ): bool {
        return $this->grantTypeFor($tenant) === $type;
    }

    /**
     * Scope subjects to those with an active current-tenant grant.
     *
     * @param Builder<Model> $builder
     * @return Builder<Model>
     */
    #[Scope]
    protected function whereHasGrantForCurrentTenant(
        Builder $builder,
    ): Builder {
        $tenantKey = Container::getInstance()
            ->make(TenancyManager::class)
            ->tenantKey()
            ?? throw TenantContextMissingException::forQuery(static::class);

        return $builder->whereHas(
            'tenantAccessGrants',
            fn (Builder $query): Builder => $query
                ->where('tenant_id', $tenantKey)
                ->where('is_active', true),
        );
    }

    /**
     * Scope subjects to one active platform grant type.
     *
     * @param Builder<Model> $builder
     * @return Builder<Model>
     */
    #[Scope]
    protected function ofGrantType(
        Builder $builder,
        string $type,
    ): Builder {
        $tenantKey = Container::getInstance()
            ->make(TenancyManager::class)
            ->tenantKey()
            ?? throw TenantContextMissingException::forQuery(static::class);

        return $builder->whereHas(
            'tenantAccessGrants',
            fn (Builder $query): Builder => $query
                ->where('tenant_id', $tenantKey)
                ->where('grant_type', $type)
                ->where('is_active', true),
        );
    }
}
