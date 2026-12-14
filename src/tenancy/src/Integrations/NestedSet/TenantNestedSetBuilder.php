<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\NestedSet;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Builders\Concerns\GuardsTenantWrites;
use Hypervel\Tenancy\TenancyManager;

use function array_key_exists;

/**
 * Enforce tenant ownership and frozen-state rules on nested set writes.
 *
 * Structural updates write through the base query, below the guarded Eloquent
 * write methods, so each structural entry point checks the tree before any SQL.
 *
 * @template TModel of Model
 *
 * @extends QueryBuilder<TModel>
 */
class TenantNestedSetBuilder extends QueryBuilder
{
    use GuardsTenantWrites;

    /**
     * Create a tenant-aware nested set query builder.
     */
    public function __construct(
        BaseQueryBuilder $query,
        protected TenancyManager $tenancy,
    ) {
        parent::__construct($query);
    }

    /**
     * Move a node within the current tenant's tree.
     */
    public function moveNode(
        int|string $key,
        int $position,
        ?int $targetDepth = null,
        array $nodeData = [],
    ): int {
        $this->guardTreeWrite();

        return parent::moveNode($key, $position, $targetDepth, $nodeData);
    }

    /**
     * Make or remove a gap in the current tenant's tree.
     */
    public function makeGap(int $cut, int $height): int
    {
        $this->guardTreeWrite();

        return parent::makeGap($cut, $height);
    }

    /**
     * Fix the current tenant's tree based on parentage information.
     */
    public function fixTree(?Model $root = null, array $extraColumns = []): int
    {
        $this->guardTreeWrite($root);

        return parent::fixTree($root, $extraColumns);
    }

    /**
     * Rebuild the current tenant's tree based on raw data.
     */
    public function rebuildTree(array $data, bool $delete = false, ?Model $root = null): int
    {
        $this->guardTreeWrite($root);

        return parent::rebuildTree($data, $delete, $root);
    }

    /**
     * Guard a structural write, even one that would change no rows.
     */
    protected function guardTreeWrite(?Model $root = null): void
    {
        $tenantKey = $this->tenantKeyForBulkWrite();

        if ($tenantKey === null) {
            return;
        }

        $tenantColumn = $this->tenantColumn();

        foreach ([$this->model, $root] as $model) {
            if ($model === null || ! array_key_exists($tenantColumn, $model->getAttributes())) {
                continue;
            }

            $given = $model->getAttribute($tenantColumn);

            if ($given !== $tenantKey) {
                throw TenantMismatchException::onTreeWrite(
                    $model::class,
                    $given,
                    $tenantKey,
                );
            }
        }
    }
}
