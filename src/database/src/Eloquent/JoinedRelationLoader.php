<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;

use function array_values;
use function in_array;
use function is_int;

/**
 * Collect one relationship's rows for a single eager load.
 *
 * @internal
 *
 * @template TModel of Model
 */
class JoinedRelationLoader
{
    /** @var BelongsTo<Model, TModel> */
    private readonly BelongsTo $relation;

    /** @var null|Builder<Model> */
    private ?Builder $builder = null;

    /** @var array<string, string> */
    private array $aliases = [];

    private string $ownerAlias;

    /** @var array<array-key, array<array-key, mixed>> */
    private array $rows = [];

    private bool $hasKeys = false;

    /**
     * Require a unique owner so the join cannot multiply parent rows.
     *
     * @param Relation<Model, TModel, *> $relation
     * @param list<string> $columns
     */
    public function __construct(Relation $relation, private readonly string $name, private readonly array $columns)
    {
        if ($relation::class !== BelongsTo::class
            || ! $relation->getRelated()->hasPrimaryKey()
            || $relation->getOwnerKeyName() !== $relation->getRelated()->getKeyName()
            || ! in_array($relation->getOwnerKeyName(), $columns, true)
        ) {
            throw new InvalidArgumentException("Joined relationship [{$name}] must belong to a model by its primary key and select that key.");
        }

        $this->relation = $relation;
    }

    /**
     * Determine whether the query selects individual rows from the model's table.
     *
     * @param Builder<*> $builder
     */
    public static function supportsQuery(Builder $builder): bool
    {
        $query = $builder->getQuery();

        return $query->from === $builder->getModel()->getTable()
            && $query->joins === null && $query->groups === null && $query->havings === null
            && $query->unions === null && $query->groupLimit === null && $query->aggregate === null
            && $query->distinct === false && $query->lock === null;
    }

    /**
     * Alias columns inside the subquery so unqualified parent columns stay unambiguous.
     */
    public function join(QueryBuilder $query, int $index): void
    {
        $this->builder = $this->relation->getQuery()->applyScopes();
        $source = clone $this->builder->getQuery();

        // Even without a limit, ordering can make PostgreSQL sort the entire related table.
        if ($source->getConnection() !== $query->getConnection() || $source->useWritePdo !== $query->useWritePdo
            || $source->columns !== $this->columns || $source->orders !== null
            || $source->limit !== null || $source->offset !== null
            || ! $source->supportsAttributeRows() || ! self::supportsQuery($this->builder)
        ) {
            throw new InvalidArgumentException("Joined relationship [{$this->name}] must use the same connection and may only filter the selected rows.");
        }

        $table = '__hypervel_join_' . $index;
        $projection = [];

        foreach ($this->columns as $position => $column) {
            $alias = $this->aliases[$column] = $table . '_' . $position;
            $projection[] = $column . ' as ' . $alias;
        }

        $this->ownerAlias = $this->aliases[$this->relation->getRelated()->getKeyName()];
        $query->leftJoinSub(
            $source->select($projection),
            $table,
            $table . '.' . $this->ownerAlias,
            '=',
            $this->relation->getQualifiedForeignKeyName()
        );

        // @phpstan-ignore argument.type (the builder sets the columns before joining)
        if (! in_array('*', $query->columns, true)) {
            $query->addSelect($table . '.*');
        }
    }

    /**
     * Strip the joined columns before parent hydration and keep one row per owner.
     *
     * @param array<int, array<array-key, mixed>> $rows
     */
    public function extract(array &$rows): void
    {
        if ($this->builder === null) {
            return;
        }

        $foreign = $this->relation->getForeignKeyName();

        foreach ($rows as &$row) {
            $hasForeignKey = isset($row[$foreign]);
            $this->hasKeys = $this->hasKeys || $hasForeignKey;
            $id = $row[$this->ownerAlias];

            if ($hasForeignKey && $id !== null) {
                $key = is_int($id) ? $id : (string) $id;

                if (! isset($this->rows[$key])) {
                    $attributes = [];

                    foreach ($this->aliases as $column => $alias) {
                        $attributes[$column] = $row[$alias];
                    }

                    $this->rows[$key] = $attributes;
                }
            }

            foreach ($this->aliases as $alias) {
                unset($row[$alias]);
            }
        }
    }

    /**
     * Match the joined results or run the original eager load for custom hydration.
     *
     * @param array<int, TModel> $models
     * @return array<int, TModel>
     */
    public function match(array $models, Closure $constraints): array
    {
        if ($this->builder === null) {
            $this->relation->addEagerConstraints($models);
            $constraints($this->relation);
        }

        $models = $this->relation->initRelation($models, $this->name);

        $results = $this->builder === null ? $this->relation->getEager() : $this->hydrate($this->builder);

        return $this->relation->match($models, $results, $this->name);
    }

    /**
     * Finish the related query from the distinct rows in the parent result.
     *
     * @param Builder<Model> $builder
     * @return Collection<int, Model>
     */
    private function hydrate(Builder $builder): Collection
    {
        if (! $this->hasKeys) {
            return $this->relation->getRelated()->newCollection();
        }

        $models = $builder->hydrate(array_values($this->rows))->all();

        if ($models !== []) {
            $models = $builder->eagerLoadRelations($models);
        }

        return $this->relation->getQuery()->applyAfterQueryCallbacks($builder->getModel()->newCollection($models));
    }
}
