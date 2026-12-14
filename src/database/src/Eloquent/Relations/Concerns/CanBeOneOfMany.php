<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use Closure;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use InvalidArgumentException;

use function array_key_exists;
use function array_key_last;
use function array_merge;
use function debug_backtrace;
use function explode;
use function in_array;
use function is_null;
use function is_string;
use function str_contains;
use function strtolower;

trait CanBeOneOfMany
{
    /**
     * Determines whether the relationship is one-of-many.
     */
    protected bool $isOneOfMany = false;

    /**
     * The name of the relationship.
     */
    protected string $relationName;

    /**
     * The one of many inner join subselect query builder instance.
     *
     * @var Builder<*>|null
     */
    protected ?Builder $oneOfManySubQuery = null;

    /**
     * The model of the query the one of many subselect is currently being joined to.
     */
    protected ?Model $oneOfManyJoinModel = null;

    /**
     * Add constraints for inner join subselect for one of many relationships.
     *
     * @param  Builder<*>  $query
     */
    abstract public function addOneOfManySubQueryConstraints(Builder $query, ?string $column = null, ?string $aggregate = null): void;

    /**
     * Get the columns that determine the relationship groups.
     *
     * @return array<int, string>|string
     */
    abstract public function getOneOfManySubQuerySelectColumns(): array|string;

    /**
     * Add join query constraints for one of many relationships.
     */
    abstract public function addOneOfManyJoinSubQueryConstraints(JoinClause $join): void;

    /**
     * Indicate that the relation is a single result of a larger one-to-many relationship.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function ofMany(string|array|null $column = 'id', string|Closure|null $aggregate = 'MAX', ?string $relation = null): static
    {
        $this->isOneOfMany = true;

        $this->relationName = $relation ?: $this->getDefaultOneOfManyJoinAlias(
            $this->guessRelationship()
        );

        $keyName = $this->query->getModel()->getKeyName();

        $function = is_string($aggregate) ? $aggregate : 'MAX';

        $columns = is_string($column) ? [
            $column => $function,
            $keyName => $function,
        ] : ($column ?? []);

        if (! array_key_exists($keyName, $columns)) {
            $columns[$keyName] = $columns === [] ? $function : 'MAX';
        }

        if ($aggregate instanceof Closure) {
            $closure = $aggregate;
        }

        foreach ($columns as $column => $aggregate) {
            if (! in_array(strtolower($aggregate), ['min', 'max'])) {
                throw new InvalidArgumentException("Invalid aggregate [{$aggregate}] used within ofMany relation. Available aggregates: MIN, MAX");
            }

            $subQuery = $this->newOneOfManySubQuery(
                $this->getOneOfManySubQuerySelectColumns(),
                array_merge([$column], $previous['columns'] ?? []),
                $aggregate,
            );

            if (isset($previous)) {
                $this->addOneOfManyJoinSubQuery(
                    $subQuery,
                    $previous['subQuery'],
                    $previous['columns'],
                );
            }

            if (isset($closure)) {
                $closure($subQuery);
            }

            if (! isset($previous)) {
                $this->oneOfManySubQuery = $subQuery;
            }

            if (array_key_last($columns) == $column) {
                $this->addOneOfManyJoinSubQuery(
                    $this->query,
                    $subQuery,
                    array_merge([$column], $previous['columns'] ?? []),
                );
            }

            $previous = [
                'subQuery' => $subQuery,
                'columns' => array_merge([$column], $previous['columns'] ?? []),
            ];
        }

        $this->addConstraints();

        $columns = $this->query->getQuery()->columns;

        if (is_null($columns) || $columns === ['*']) {
            $this->select([$this->qualifyColumn('*')]);
        }

        return $this;
    }

    /**
     * Indicate that the relation is the latest single result of a larger one-to-many relationship.
     *
     * @param null|array<int, string>|string $column
     * @return $this
     */
    public function latestOfMany(string|array|null $column = 'id', ?string $relation = null): static
    {
        return $this->ofMany(Collection::wrap($column)->mapWithKeys(function ($column) {
            return [$column => 'MAX'];
        })->all(), 'MAX', $relation);
    }

    /**
     * Indicate that the relation is the oldest single result of a larger one-to-many relationship.
     *
     * @param null|array<int, string>|string $column
     * @return $this
     */
    public function oldestOfMany(string|array|null $column = 'id', ?string $relation = null): static
    {
        return $this->ofMany(Collection::wrap($column)->mapWithKeys(function ($column) {
            return [$column => 'MIN'];
        })->all(), 'MIN', $relation);
    }

    /**
     * Get the default alias for the one of many inner join clause.
     */
    protected function getDefaultOneOfManyJoinAlias(string $relation): string
    {
        // Schema qualification is not part of an alias, but the table name still
        // needs a distinct join alias when the relation is named after that table.
        $table = last(explode('.', $this->query->getModel()->getTable()));

        return last(explode('.', $relation)) === $table
            ? $table . '_of_many'
            : $relation;
    }

    /**
     * Get a new query for the related model, grouping the query by the given column, often the foreign key of the relationship.
     *
     * @param array<int, string>|string $groupBy
     * @param null|array<string> $columns
     * @return Builder<*>
     */
    protected function newOneOfManySubQuery(string|array $groupBy, ?array $columns = null, ?string $aggregate = null): Builder
    {
        $subQuery = (clone $this->query->getModel())
            ->newQuery()
            ->withoutGlobalScopes($this->removedScopes());

        foreach (Arr::wrap($groupBy) as $group) {
            $subQuery->groupBy($this->qualifyRelatedColumn($group));
        }

        if (! is_null($columns)) {
            foreach ($columns as $key => $column) {
                $aggregatedColumn = $subQuery->getQuery()->grammar->wrap($subQuery->qualifyColumn($column));

                if ($key === 0) {
                    $aggregatedColumn = "{$aggregate}({$aggregatedColumn})";
                } else {
                    $aggregatedColumn = "min({$aggregatedColumn})";
                }

                $subQuery->selectRaw($aggregatedColumn . ' as ' . $subQuery->getQuery()->grammar->wrap($column . '_aggregate'));
            }
        }

        $this->addOneOfManySubQueryConstraints($subQuery, column: null, aggregate: $aggregate);

        return $subQuery;
    }

    /**
     * Add the join subquery to the given query on the given column and the relationship's foreign key.
     *
     * @param  Builder<*>  $parent
     * @param  Builder<*>  $subQuery
     * @param array<string> $on
     */
    protected function addOneOfManyJoinSubQuery(Builder $parent, Builder $subQuery, array $on): void
    {
        $parent->beforeQuery(function ($query) use ($parent, $subQuery, $on) {
            $subQuery->applyBeforeQueryCallbacks();

            $query->joinSub($subQuery, $this->relationName, function ($join) use ($parent, $on) {
                $this->oneOfManyJoinModel = $parent->getModel();

                foreach ($on as $onColumn) {
                    $join->on($this->qualifySubSelectColumn($onColumn . '_aggregate'), '=', $this->qualifyRelatedColumn($onColumn));
                }

                $this->addOneOfManyJoinSubQueryConstraints($join);

                $this->oneOfManyJoinModel = null;
            });
        });
    }

    /**
     * Merge the relationship query joins to the given query builder.
     *
     * @param  Builder<*>  $query
     */
    protected function mergeOneOfManyJoinsTo(Builder $query): void
    {
        $query->getQuery()->beforeQueryCallbacks = $this->query->getQuery()->beforeQueryCallbacks;

        $query->applyBeforeQueryCallbacks();
    }

    /**
     * Get the query builder that will contain the relationship constraints.
     *
     * @return Builder<*>
     */
    protected function getRelationQuery(): Builder
    {
        return $this->isOneOfMany()
            ? $this->oneOfManySubQuery
            : $this->query;
    }

    /**
     * Get the one of many inner join subselect builder instance.
     */
    public function getOneOfManySubQuery(): ?Builder
    {
        return $this->oneOfManySubQuery;
    }

    /**
     * Get the qualified column name for the one-of-many relationship using the subselect join query's alias.
     */
    public function qualifySubSelectColumn(string $column): string
    {
        return $this->getRelationName() . '.' . last(explode('.', $column));
    }

    /**
     * Qualify related column using the related table name if it is not already qualified.
     */
    protected function qualifyRelatedColumn(string $column): string
    {
        return ($this->oneOfManyJoinModel ?? $this->query->getModel())->qualifyColumn($column);
    }

    /**
     * Guess the "hasOne" relationship's name via backtrace.
     */
    protected function guessRelationship(): string
    {
        $relation = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['function'];

        return str_contains($relation, '{closure') ? $this->query->getModel()->getTable() : $relation;
    }

    /**
     * Determine whether the relationship is a one-of-many relationship.
     */
    public function isOneOfMany(): bool
    {
        return $this->isOneOfMany;
    }

    /**
     * Get the name of the relationship.
     */
    public function getRelationName(): string
    {
        return $this->relationName;
    }
}
