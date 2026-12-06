<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Scopes;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Scope;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\TenancyManager;

class TenantScope implements Scope
{
    /**
     * Create the tenant scope.
     */
    public function __construct(protected TenancyManager $tenancy)
    {
    }

    /**
     * Apply the current tenant to an Eloquent query.
     */
    public function apply(Builder $builder, Model $model): void
    {
        if ($this->tenancy->isBypassed()) {
            return;
        }

        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forQuery($model::class);

        $builder->where(
            $builder->qualifyColumn('tenant_id'),
            $tenantKey,
        );
    }
}
