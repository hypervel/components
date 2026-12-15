<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;

use function array_replace;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TPivotModel of Pivot = MorphPivot
 * @template TAccessor of string = 'pivot'
 *
 * @extends BelongsToMany<TRelatedModel, TDeclaringModel, TPivotModel, TAccessor>
 */
class MorphToMany extends BelongsToMany
{
    /**
     * The type of the polymorphic relation.
     */
    protected string $morphType;

    /**
     * The morph class of the morph type constraint.
     *
     * @var class-string|string
     */
    protected string $morphClass;

    /**
     * Indicates if we are connecting the inverse of the relation.
     *
     * This primarily affects the morphClass constraint.
     */
    protected bool $inverse;

    /**
     * Create a new morph to many relationship instance.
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
        ?string $relationName = null,
        bool $inverse = false,
    ) {
        $this->inverse = $inverse;
        $this->morphType = $name . '_type';
        $this->morphClass = $inverse ? $query->getModel()->getMorphClass() : $parent->getMorphClass();

        parent::__construct(
            $query,
            $parent,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $relationName
        );
    }

    /**
     * Set the where clause for the relation query.
     *
     * @return $this
     */
    protected function addWhereConstraints(): static
    {
        parent::addWhereConstraints();

        $this->query->where($this->qualifyPivotColumn($this->morphType), $this->morphClass);

        return $this;
    }

    public function addEagerConstraints(array $models): void
    {
        parent::addEagerConstraints($models);

        $this->query->where($this->qualifyPivotColumn($this->morphType), $this->morphClass);
    }

    /**
     * Create a new pivot attachment record.
     *
     * @return array<string, mixed>
     */
    protected function baseAttachRecord(mixed $id, bool $timed): array
    {
        return Arr::add(
            parent::baseAttachRecord($id, $timed),
            $this->morphType,
            $this->morphClass
        );
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, mixed $columns = ['*']): Builder
    {
        return parent::getRelationExistenceQuery($query, $parentQuery, $columns)->where(
            $this->qualifyPivotColumn($this->morphType),
            $this->morphClass
        );
    }

    /**
     * Create a new query builder for the pivot table.
     */
    public function newPivotQuery(): QueryBuilder
    {
        return parent::newPivotQuery()->where($this->morphType, $this->morphClass);
    }

    /**
     * Create a new pivot model instance.
     *
     * @param array<string, mixed> $attributes
     * @return TPivotModel
     */
    public function newPivot(array $attributes = [], bool $exists = false): Model
    {
        $using = $this->using;

        $attributes = array_replace([$this->morphType => $this->morphClass] + $this->pivotValues, $attributes);

        $pivot = $using
            ? $using::fromRawAttributes($this->parent, $attributes, $this->table, $exists)
            : MorphPivot::createPivot($this->parent, $attributes, $this->table, $exists, $this->pivotTimestamps, raw: $exists);

        $pivot->setConnection($this->getPivotConnection()->getWritableName())
            ->setPivotKeys($this->foreignPivotKey, $this->relatedPivotKey)
            ->setRelatedModel($this->related)
            ->setMorphType($this->morphType)
            ->setMorphClass($this->morphClass);

        if (($groups = $this->pivotConstraintGroups()) !== []) {
            $pivot->setPivotConstraints($groups);
        }

        return $pivot;
    }

    /**
     * Get the pivot columns for the relation.
     *
     * "pivot_" is prefixed at each column for easy removal later.
     *
     * @return array<int, string>
     */
    protected function aliasedPivotColumns(): array
    {
        return (new Collection([
            $this->foreignPivotKey,
            $this->relatedPivotKey,
            $this->morphType,
            ...$this->pivotColumns,
        ]))
            ->map(fn ($column) => $this->qualifyPivotColumn($column) . ' as pivot_' . $column)
            ->unique()
            ->all();
    }

    /**
     * Get the foreign key "type" name.
     */
    public function getMorphType(): string
    {
        return $this->morphType;
    }

    /**
     * Get the fully-qualified morph type for the relation.
     */
    public function getQualifiedMorphTypeName(): string
    {
        return $this->qualifyPivotColumn($this->morphType);
    }

    /**
     * Get the class name of the parent model.
     *
     * @return class-string|string
     */
    public function getMorphClass(): string
    {
        return $this->morphClass;
    }

    /**
     * Get the indicator for a reverse relationship.
     */
    public function getInverse(): bool
    {
        return $this->inverse;
    }
}
