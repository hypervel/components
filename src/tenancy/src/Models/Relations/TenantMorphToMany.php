<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Relations;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Tenancy\Models\Relations\Concerns\GuardsTenantPivotWrites;
use Hypervel\Tenancy\TenancyManager;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TPivotModel of Pivot = MorphPivot
 * @template TAccessor of string = 'pivot'
 *
 * @extends MorphToMany<TRelatedModel, TDeclaringModel, TPivotModel, TAccessor>
 */
class TenantMorphToMany extends MorphToMany
{
    use GuardsTenantPivotWrites;

    /**
     * Create a polymorphic pivot relation scoped to the tenant that opened it.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     */
    public function __construct(
        Builder $query,
        Model $parent,
        string $name,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName,
        bool $inverse,
        TenancyManager $tenancy,
        string $tenantKey,
    ) {
        $this->tenancy = $tenancy;
        $this->tenantKey = $tenantKey;

        parent::__construct(
            $query,
            $parent,
            $name,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $relationName,
            $inverse,
        );

        // Avoid withPivotValue(): it appends a where beside caller pivot filters where orWherePivot() can bypass it.
        $this->pivotValues['tenant_id'] = $tenantKey;
    }
}
