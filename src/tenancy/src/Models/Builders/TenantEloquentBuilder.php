<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Builders;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Tenancy\Models\Builders\Concerns\GuardsTenantWrites;
use Hypervel\Tenancy\TenancyManager;

/**
 * Enforce tenant ownership and frozen-state rules on bulk Eloquent writes.
 *
 * @template TModel of Model
 * @extends Builder<TModel>
 */
class TenantEloquentBuilder extends Builder
{
    use GuardsTenantWrites;

    /**
     * Create a tenant-aware Eloquent query builder.
     */
    public function __construct(
        QueryBuilder $query,
        protected TenancyManager $tenancy,
    ) {
        parent::__construct($query);
    }
}
