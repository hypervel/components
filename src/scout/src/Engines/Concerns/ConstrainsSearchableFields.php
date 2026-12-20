<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines\Concerns;

use Closure;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Support\Str;

use function in_array;
use function method_exists;

trait ConstrainsSearchableFields
{
    /**
     * Apply the "where" constraints of the search to the query, translating any aliased searchable fields.
     *
     * @template TModel of Model
     * @param EloquentBuilder<TModel> $query
     * @param Builder<TModel> $builder
     */
    protected function applySearchableFieldConstraints(EloquentBuilder $query, Builder $builder): void
    {
        foreach ($builder->wheres as $where) {
            if ($where['field'] === '__soft_deleted') {
                continue;
            }

            $this->constrainSearchableField(
                $query,
                $builder,
                $where['field'],
                fn (EloquentBuilder $query, string $column) => $query->where($column, $where['operator'], $where['value']),
                negated: in_array($where['operator'], ['!=', '<>'], true),
                positive: fn (EloquentBuilder $query, string $column) => $query->where($column, '=', $where['value']),
            );
        }

        foreach ($builder->whereIns as $field => $values) {
            $this->constrainSearchableField(
                $query,
                $builder,
                $field,
                fn (EloquentBuilder $query, string $column) => $query->whereIn($column, $values),
            );
        }

        foreach ($builder->whereNotIns as $field => $values) {
            $this->constrainSearchableField(
                $query,
                $builder,
                $field,
                fn (EloquentBuilder $query, string $column) => $query->whereNotIn($column, $values),
                negated: true,
                positive: fn (EloquentBuilder $query, string $column) => $query->whereIn($column, $values),
            );
        }
    }

    /**
     * Constrain the query by a field, which may be an alias for a related model's column or a JSON path.
     *
     * A negated constraint on a related column excludes the models with any related row that matches, as engines do for arrays.
     *
     * @template TModel of Model
     * @param EloquentBuilder<TModel> $query
     * @param Builder<TModel> $builder
     * @param Closure(EloquentBuilder<*>, string): mixed $constraint
     * @param null|Closure(EloquentBuilder<*>, string): mixed $positive
     */
    protected function constrainSearchableField(
        EloquentBuilder $query,
        Builder $builder,
        string $field,
        Closure $constraint,
        bool $negated = false,
        ?Closure $positive = null,
    ): void {
        $path = method_exists($builder->model, 'searchableFieldAliases')
            ? ($builder->model->searchableFieldAliases()[$field] ?? null)
            : null;

        if ($path === null) {
            $constraint($query, $field);

            return;
        }

        $relation = Str::beforeLast(Str::before($path, '->'), '.');

        if ($relation === Str::before($path, '->') || ! $builder->model->isRelation(Str::before($relation, '.'))) {
            $constraint($query, $path);

            return;
        }

        $column = Str::after($path, $relation . '.');

        if ($negated && $positive !== null) {
            $query->whereDoesntHave($relation, fn (EloquentBuilder $query) => $positive($query, $query->qualifyColumn($column)));

            return;
        }

        $query->whereHas($relation, fn (EloquentBuilder $query) => $constraint($query, $query->qualifyColumn($column)));
    }
}
