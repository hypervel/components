<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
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
     * @return MorphMany<TenantAccessGrant, $this>
     */
    public function tenantAccessGrants(): MorphMany
    {
        /** @var class-string<TenantAccessGrant> $class */
        $class = Container::getInstance()
            ->make(Repository::class)
            ->string('tenancy.access_grants.model');

        return $this->morphMany($class, 'subject');
    }

    /**
     * Grant this subject access to a tenant.
     */
    public function grantTenantAccess(
        TenantContract $tenant,
        ?string $grantType = null,
    ): TenantAccessGrant {
        return Container::getInstance()
            ->make(TenantAccessGrantManager::class)
            ->grant($this, $tenant, $grantType);
    }

    /**
     * Revoke this subject's access to a tenant.
     */
    public function revokeTenantAccess(TenantContract $tenant): void
    {
        Container::getInstance()
            ->make(TenantAccessGrantManager::class)
            ->revoke($this, $tenant);
    }

    /**
     * Return a page of active customer tenants this subject may access.
     *
     * @return CursorPaginator<int, Tenant, Collection<int, Tenant>>
     */
    public function accessibleTenants(
        int $perPage = 20,
        string $cursorName = 'cursor',
        Cursor|string|null $cursor = null,
    ): CursorPaginator {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->accessibleTenants($this, $perPage, $cursorName, $cursor);
    }

    /**
     * Determine whether this subject may access a tenant.
     */
    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->find($this, $tenant) !== null;
    }

    /**
     * Return this subject's platform grant type for a tenant.
     */
    public function grantTypeFor(TenantContract|string $tenant): ?string
    {
        return Container::getInstance()
            ->make(TenantAccessGrantRepository::class)
            ->find($this, $tenant)?->grantType;
    }

    /**
     * Determine whether this subject has a platform grant type.
     */
    public function hasGrantType(
        TenantContract|string $tenant,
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
