<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models\Relations\Concerns;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Support\TenantColumn;
use Hypervel\Tenancy\TenancyManager;

use function is_string;
use function str_contains;

/**
 * @phpstan-require-extends BelongsToMany
 */
trait GuardsTenantPivotWrites
{
    /**
     * The tenancy manager active when the relation was opened.
     */
    protected TenancyManager $tenancy;

    /**
     * The tenant key captured when the relation was opened.
     */
    protected string $tenantKey;

    /**
     * Attach records within the captured tenant.
     */
    public function attach(mixed $ids, array $attributes = [], bool $touch = true): void
    {
        $this->ensureWritable();
        parent::attach($ids, $attributes, $touch);
    }

    /**
     * Validate ownership after native and custom pivot attributes are merged.
     */
    protected function formatAttachRecord(int|string $key, mixed $value, array $attributes, bool $hasTimestamps): array
    {
        $record = parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps);
        $this->ensureOwnership($record);

        return $record;
    }

    /**
     * Update a pivot without changing its owner.
     */
    public function updateExistingPivot(mixed $id, array $attributes, bool $touch = true): int
    {
        $this->ensureWritable();
        $this->ensureOwnership($attributes);

        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * Detach records within the captured tenant.
     */
    public function detach(mixed $ids = null, bool $touch = true): int
    {
        $this->ensureWritable();

        return parent::detach($ids, $touch);
    }

    /**
     * Set the join clause for the relation query with the captured tenant scope.
     *
     * Placing the tenant predicate in the join ON keeps caller top-level orWhere clauses from bypassing it.
     *
     * @param null|Builder<Model> $query
     * @return $this
     */
    protected function performJoin(?Builder $query = null): static
    {
        $query = $query ?: $this->query;

        $query->join($this->table, function (JoinClause $join): void {
            $join->on(
                $this->getQualifiedRelatedKeyName(),
                '=',
                $this->getQualifiedRelatedPivotKeyName(),
            )->where($this->qualifyPivotColumn('tenant_id'), '=', $this->tenantKey);
        });

        return $this;
    }

    /**
     * Prepend the captured tenant ownership group outside caller pivot filters.
     *
     * @return list<list<array{string, array<int, mixed>}>>
     */
    protected function pivotConstraintGroups(): array
    {
        return [
            [['where', ['tenant_id', '=', $this->tenantKey]]],
            ...parent::pivotConstraintGroups(),
        ];
    }

    /**
     * Determine whether this relation uses the native pivot query and hydration.
     */
    protected function canReadPivotKeysDirectly(): bool
    {
        return static::class === self::class;
    }

    /**
     * Check the ambient tenant and lifecycle at the time of the write.
     */
    protected function ensureWritable(): void
    {
        if ($this->tenancy->isBypassed()) {
            return;
        }

        $current = $this->tenancy->tenantKey() ?? throw TenantContextMissingException::forWrite($this->parent::class);

        if ($current !== $this->tenantKey) {
            throw TenantMismatchException::forPivotRelation($this->parent::class, $this->tenantKey, $current);
        }

        $this->tenancy->ensureTenantWriteAllowed($this->parent::class);
    }

    /**
     * Prevent pivot attributes from overriding the relation's owner.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function ensureOwnership(array $attributes): void
    {
        foreach ($attributes as $column => $value) {
            if (is_string($column)
                && ($value !== $this->tenantKey || str_contains($column, '->'))
                && TenantColumn::isOwnershipColumn($column)) {
                throw TenantMismatchException::onOwnershipColumnWrite($this->table, 'tenant_id', $this->tenantKey);
            }
        }
    }
}
