<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Relations;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Tenancy\Models\Relations\Concerns\GuardsTenantPivotWrites;
use Hypervel\Tenancy\TenancyManager;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TPivotModel of Pivot = Pivot
 * @template TAccessor of string = 'pivot'
 *
 * @extends BelongsToMany<TRelatedModel, TDeclaringModel, TPivotModel, TAccessor>
 */
class TenantBelongsToMany extends BelongsToMany
{
    use GuardsTenantPivotWrites;

    /**
     * Create a pivot relation scoped to the tenant that opened it.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     */
    public function __construct(
        Builder $query,
        Model $parent,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName,
        TenancyManager $tenancy,
        string $tenantKey,
    ) {
        $this->tenancy = $tenancy;
        $this->tenantKey = $tenantKey;

        parent::__construct($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);

        // Avoid withPivotValue(): it appends a where beside caller pivot filters where orWherePivot() can bypass it.
        $this->pivotValues['tenant_id'] = $tenantKey;
    }
}
