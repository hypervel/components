<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\ClassMorphViolationException;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\RelationNotFoundException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasOneOrManyThrough;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\JoinClause;
use Hypervel\Database\Query\SubqueryExpression;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use InvalidArgumentException;
use RuntimeException;

use function array_any;
use function array_key_exists;
use function array_map;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_a;
use function is_array;
use function is_null;
use function is_numeric;
use function is_string;
use function preg_last_error_msg;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * Unlike Laravel, this declares no `@mixin Builder`: Builder is its only user, and the bare mixin made
 * PHPStan accept on every builder whatever the builder of an unknown model accepts.
 *
 * @template TModel of Model
 */
trait QueriesRelationships
{
    /**
     * Add a relationship count / exists condition to the query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     *
     * @throws RuntimeException
     */
    public function has(Relation|string $relation, string $operator = '>=', ExpressionContract|int $count = 1, string $boolean = 'and', ?Closure $callback = null): static
    {
        if (is_string($relation)) {
            if (str_contains($relation, '.')) {
                // @phpstan-ignore argument.type (callback template types don't narrow through forwarding)
                return $this->hasNested($relation, $operator, $count, $boolean, $callback);
            }

            $relation = $this->getRelationWithoutConstraints($relation);
        }

        if ($relation instanceof MorphTo) {
            /** @var MorphTo<TRelatedModel, *> $relation */
            return $this->hasMorph($relation, ['*'], $operator, $count, $boolean, $callback);
        }

        // If we only need to check for the existence of the relation, then we can optimize
        // the subquery to only run a "where exists" clause instead of this full "count"
        // clause. This will make these queries run much faster compared with a count.
        $method = $this->canUseExistsForExistenceCheck($operator, $count)
            ? 'getRelationExistenceQuery'
            : 'getRelationExistenceCountQuery';

        $hasQuery = $relation->{$method}(
            $relation->getRelated()->newQueryWithoutRelationships(),
            $this
        );

        // Next we will call any given callback as an "anonymous" scope so they can get the
        // proper logical grouping of the where clauses if needed by this Eloquent query
        // builder. Then, we will be ready to finalize and return this query instance.
        if ($callback) {
            $hasQuery->callScope($callback);
        }

        return $this->addHasWhere(
            $hasQuery,
            $relation,
            $operator,
            $count,
            $boolean
        );
    }

    /**
     * Add nested relationship count / exists conditions to the query.
     *
     * Set up recursive calls to has until we finish the nested relation.
     *
     * @param  (Closure(Builder<*>): mixed)|null  $callback
     * @return $this
     */
    protected function hasNested(string $relations, string $operator = '>=', ExpressionContract|int $count = 1, string $boolean = 'and', ?Closure $callback = null): static
    {
        [$relation, $remaining] = explode('.', $relations, 2);

        $doesntHave = $operator === '<' && $count === 1;

        if ($doesntHave) {
            $operator = '>=';
            $count = 1;
        }

        // Each morph type must traverse the same remaining path independently.
        $closure = static fn (Builder $query): Builder => $query->has($remaining, $operator, $count, 'and', $callback);

        return $this->has($relation, $doesntHave ? '<' : '>=', 1, $boolean, $closure);
    }

    /**
     * Add a relationship count / exists condition to the query with an "or".
     *
     * @param  Relation<*, *, *>|string  $relation
     * @return $this
     */
    public function orHas(Relation|string $relation, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->has($relation, $operator, $count, 'or');
    }

    /**
     * Add a relationship count / exists condition to the query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     */
    public function doesntHave(Relation|string $relation, string $boolean = 'and', ?Closure $callback = null): static
    {
        return $this->has($relation, '<', 1, $boolean, $callback);
    }

    /**
     * Add a relationship count / exists condition to the query with an "or".
     *
     * @param  Relation<*, *, *>|string  $relation
     * @return $this
     */
    public function orDoesntHave(Relation|string $relation): static
    {
        return $this->doesntHave($relation, 'or');
    }

    /**
     * Add a relationship count / exists condition to the query with where clauses.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     */
    public function whereHas(Relation|string $relation, ?Closure $callback = null, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->has($relation, $operator, $count, 'and', $callback);
    }

    /**
     * Add a relationship count / exists condition to the query with where clauses.
     *
     * Also load the relationship with the same condition.
     *
     * @param  (Closure(Builder<*>|Relation<*, *, *>): mixed)|null  $callback
     * @return $this
     */
    public function withWhereHas(string $relation, ?Closure $callback = null, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        if ($callback === null) {
            return $this->whereHas(Str::before($relation, ':'), null, $operator, $count)->with($relation);
        }

        [$name, $select] = $this->parseNameAndAttributeSelectionConstraint($relation);

        return $this->whereHas($name, $callback, $operator, $count)
            ->with([$name => $this->combineConstraints([$select, static fn ($query) => $callback($query)])]);
    }

    /**
     * Add a relationship count / exists condition to the query with where clauses and an "or".
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     */
    public function orWhereHas(Relation|string $relation, ?Closure $callback = null, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->has($relation, $operator, $count, 'or', $callback);
    }

    /**
     * Add a relationship count / exists condition to the query with where clauses.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     */
    public function whereDoesntHave(Relation|string $relation, ?Closure $callback = null): static
    {
        return $this->doesntHave($relation, 'and', $callback);
    }

    /**
     * Add a relationship count / exists condition to the query with where clauses and an "or".
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed) $callback
     * @return $this
     */
    public function orWhereDoesntHave(Relation|string $relation, ?Closure $callback = null): static
    {
        return $this->doesntHave($relation, 'or', $callback);
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function hasMorph(MorphTo|string $relation, string|array $types, string $operator = '>=', ExpressionContract|int $count = 1, string $boolean = 'and', ?Closure $callback = null): static
    {
        if (is_string($relation)) {
            /** @var MorphTo<TRelatedModel, *> $relation */
            $relation = $this->getRelationWithoutConstraints($relation);
        }

        $types = (array) $types;

        $checkMorphNull = $types === ['*']
            && ($count instanceof ExpressionContract || match ($operator) {
                '=', '<=>' => $count === 0,
                '!=', '<>' => $count !== 0,
                '<' => 0 < $count,
                '<=' => 0 <= $count,
                '>' => 0 > $count,
                '>=' => 0 >= $count,
                default => false,
            });

        if ($types === ['*']) {
            $query = $this->model->newModelQuery();
            $query->getQuery()->copyFromClause($this->query);

            $types = $query->distinct()
                ->pluck($relation->getMorphType())
                ->filter(static fn (mixed $type): bool => $type !== null && $type !== '')
                ->map(fn ($item) => enum_value($item))
                ->all();
        }

        if (empty($types)) {
            return $this->where(new Expression('0'), $operator, $count, $boolean);
        }

        foreach ($types as &$type) {
            $type = Relation::getMorphedModel($type) ?? $type;
        }

        return $this->where(function ($query) use ($relation, $callback, $operator, $count, $types, $checkMorphNull) {
            /** @var array<int, class-string<Model>> $types */
            foreach ($types as $type) {
                $query->orWhere(function ($query) use ($relation, $callback, $operator, $count, $type) {
                    $belongsTo = $this->getBelongsToRelation($relation, $type);

                    if ($callback) {
                        $callback = function ($query) use ($callback, $type) {
                            return $callback($query, $type);
                        };
                    }

                    $query->where($this->qualifyColumn($relation->getMorphType()), '=', (new $type)->getMorphClass())
                        ->whereHas($belongsTo, $callback, $operator, $count);
                });
            }

            $query->when($checkMorphNull, static function (self $query) use ($relation, $operator, $count): void {
                if ($count instanceof ExpressionContract) {
                    // SQL must compare a null morph's zero count with the expression for each row.
                    $query->orWhere(static fn (self $query): self => $query
                        ->whereMorphedTo($relation, null)
                        ->where(new Expression('0'), $operator, $count));
                } else {
                    $query->orWhereMorphedTo($relation, null);
                }
            });
        }, null, null, $boolean);
    }

    /**
     * Get the BelongsTo relationship for a single polymorphic type.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<*, *> $relation
     * @param class-string<TRelatedModel> $type
     * @return BelongsTo<TRelatedModel, TModel>
     */
    protected function getBelongsToRelation(MorphTo $relation, string $type): BelongsTo
    {
        $belongsTo = Relation::noConstraints(function () use ($relation, $type) {
            return $this->model->belongsTo(
                $type,
                $relation->getForeignKeyName(),
                $relation->getDeclaredOwnerKeyName()
            );
        });

        $relation->replayMacros($belongsTo->getQuery());

        $belongsTo->getQuery()->mergeConstraintsFrom($relation->getQuery());

        return $belongsTo;
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with an "or".
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param array<int, string>|string $types
     * @return $this
     */
    public function orHasMorph(MorphTo|string $relation, string|array $types, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->hasMorph($relation, $types, $operator, $count, 'or');
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function doesntHaveMorph(MorphTo|string $relation, string|array $types, string $boolean = 'and', ?Closure $callback = null): static
    {
        return $this->hasMorph($relation, $types, '<', 1, $boolean, $callback);
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with an "or".
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param array<int, string>|string $types
     * @return $this
     */
    public function orDoesntHaveMorph(MorphTo|string $relation, string|array $types): static
    {
        return $this->doesntHaveMorph($relation, $types, 'or');
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with where clauses.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function whereHasMorph(MorphTo|string $relation, string|array $types, ?Closure $callback = null, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->hasMorph($relation, $types, $operator, $count, 'and', $callback);
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with where clauses and an "or".
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function orWhereHasMorph(MorphTo|string $relation, string|array $types, ?Closure $callback = null, string $operator = '>=', ExpressionContract|int $count = 1): static
    {
        return $this->hasMorph($relation, $types, $operator, $count, 'or', $callback);
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with where clauses.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function whereDoesntHaveMorph(MorphTo|string $relation, string|array $types, ?Closure $callback = null): static
    {
        return $this->doesntHaveMorph($relation, $types, 'and', $callback);
    }

    /**
     * Add a polymorphic relationship count / exists condition to the query with where clauses and an "or".
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param null|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>), string): mixed) $callback
     * @return $this
     */
    public function orWhereDoesntHaveMorph(MorphTo|string $relation, string|array $types, ?Closure $callback = null): static
    {
        return $this->doesntHaveMorph($relation, $types, 'or', $callback);
    }

    /**
     * Add a basic where clause to a relationship query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param array<array-key, mixed>|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function whereRelation(Relation|string $relation, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->whereHas($relation, function ($query) use ($column, $operator, $value) {
            if ($column instanceof Closure) {
                $column($query);
            } else {
                $query->where($column, $operator, $value);
            }
        });
    }

    /**
     * Add a basic where clause to a relationship query and eager-load the relationship with the same conditions.
     *
     * @param array<array-key, mixed>|(Closure(Builder<*>|Relation<*, *, *>): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function withWhereRelation(string $relation, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->whereRelation($relation, $column, $operator, $value)
            ->with([
                $relation => static fn ($query) => $column instanceof Closure
                    ? $column($query)
                    : $query->where($column, $operator, $value),
            ]);
    }

    /**
     * Add an "or where" clause to a relationship query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param array<array-key, mixed>|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereRelation(Relation|string $relation, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->orWhereHas($relation, function ($query) use ($column, $operator, $value) {
            if ($column instanceof Closure) {
                $column($query);
            } else {
                $query->where($column, $operator, $value);
            }
        });
    }

    /**
     * Add a basic count / exists condition to a relationship query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param array<array-key, mixed>|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function whereDoesntHaveRelation(Relation|string $relation, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->whereDoesntHave($relation, function ($query) use ($column, $operator, $value) {
            if ($column instanceof Closure) {
                $column($query);
            } else {
                $query->where($column, $operator, $value);
            }
        });
    }

    /**
     * Add an "or where" clause to a relationship query.
     *
     * @template TRelatedModel of Model
     *
     * @param  Relation<TRelatedModel, *, *>|string  $relation
     * @param array<array-key, mixed>|(Closure(($relation is string ? Builder<*> : Builder<TRelatedModel>)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereDoesntHaveRelation(Relation|string $relation, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 3) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->orWhereDoesntHave($relation, function ($query) use ($column, $operator, $value) {
            if ($column instanceof Closure) {
                $column($query);
            } else {
                $query->where($column, $operator, $value);
            }
        });
    }

    /**
     * Add a polymorphic relationship condition to the query with a where clause.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<($relation is string ? Builder<*> : Builder<TRelatedModel>)|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function whereMorphRelation(MorphTo|string $relation, string|array $types, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 4) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->whereHasMorph($relation, $types, function ($query) use ($column, $operator, $value) {
            $query->where($column, $operator, $value);
        });
    }

    /**
     * Add a polymorphic relationship condition to the query with an "or where" clause.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<($relation is string ? Builder<*> : Builder<TRelatedModel>)|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereMorphRelation(MorphTo|string $relation, string|array $types, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 4) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->orWhereHasMorph($relation, $types, function ($query) use ($column, $operator, $value) {
            $query->where($column, $operator, $value);
        });
    }

    /**
     * Add a polymorphic relationship condition to the query with a doesn't have clause.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<($relation is string ? Builder<*> : Builder<TRelatedModel>)|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function whereMorphDoesntHaveRelation(MorphTo|string $relation, string|array $types, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 4) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->whereDoesntHaveMorph($relation, $types, function ($query) use ($column, $operator, $value) {
            $query->where($column, $operator, $value);
        });
    }

    /**
     * Add a polymorphic relationship condition to the query with an "or doesn't have" clause.
     *
     * @template TRelatedModel of Model
     *
     * @param MorphTo<TRelatedModel, *>|string $relation
     * @param array<int, string>|string $types
     * @param array<array-key, mixed>|(Closure(($operator is null ? ($value is null ? __benevolent<($relation is string ? Builder<*> : Builder<TRelatedModel>)|QueryBuilder> : QueryBuilder) : QueryBuilder)): mixed)|ExpressionContract|string $column
     * @return $this
     */
    public function orWhereMorphDoesntHaveRelation(MorphTo|string $relation, string|array $types, Closure|string|array|ExpressionContract $column, mixed $operator = null, mixed $value = null): static
    {
        if (func_num_args() === 4) {
            [$value, $operator] = [$operator, '='];
        }

        return $this->orWhereDoesntHaveMorph($relation, $types, function ($query) use ($column, $operator, $value) {
            $query->where($column, $operator, $value);
        });
    }

    /**
     * Add a morph-to relationship condition to the query.
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param null|iterable<int, Model>|Model|string $model
     * @return $this
     *
     * @throws ClassMorphViolationException
     * @throws InvalidArgumentException
     */
    public function whereMorphedTo(MorphTo|string $relation, mixed $model, string $boolean = 'and'): static
    {
        if (is_string($relation)) {
            /** @var MorphTo<*, *> $relation */
            $relation = $this->getRelationWithoutConstraints($relation);
        }

        // The morph columns belong to the declaring model. A relation built for a loaded morph type queries
        // the target's table instead, so qualifying through the relation would name the wrong table.
        $morphType = $this->qualifyColumn($relation->getParent()->qualifyColumn($relation->getMorphType()));
        $foreignKey = $this->qualifyColumn($relation->getQualifiedForeignKeyName());

        if (is_null($model)) {
            return $this->whereNull($morphType, $boolean);
        }

        if (is_string($model)) {
            $model = $this->getMorphTypeForQuery($model);

            return $this->where($morphType, $model, null, $boolean);
        }

        $models = BaseCollection::wrap($model);

        if ($models->isEmpty()) {
            throw new InvalidArgumentException('Collection given to whereMorphedTo method may not be empty.');
        }

        return $this->where(function ($query) use ($relation, $models, $morphType, $foreignKey) {
            // A numeric morph alias becomes an integer as a group key.
            $models->groupBy(fn ($model) => $model->getMorphClass())->each(function ($models, $morphClass) use ($query, $relation, $morphType, $foreignKey) {
                $query->orWhere(function ($query) use ($relation, $models, $morphClass, $morphType, $foreignKey) {
                    $query->where($morphType, (string) $morphClass)
                        ->whereIn($foreignKey, $this->getOwnerKeys($models, $relation->getDeclaredOwnerKeyName()));
                });
            });
        }, null, null, $boolean);
    }

    /**
     * Add a not morph-to relationship condition to the query.
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param null|iterable<int, Model>|Model|string $model
     * @return $this
     *
     * @throws ClassMorphViolationException
     * @throws InvalidArgumentException
     */
    public function whereNotMorphedTo(MorphTo|string $relation, mixed $model, string $boolean = 'and'): static
    {
        if (is_string($relation)) {
            /** @var MorphTo<*, *> $relation */
            $relation = $this->getRelationWithoutConstraints($relation);
        }

        // Qualify through the declaring model, as whereMorphedTo() does.
        $morphType = $this->qualifyColumn($relation->getParent()->qualifyColumn($relation->getMorphType()));
        $foreignKey = $this->qualifyColumn($relation->getQualifiedForeignKeyName());

        if (is_null($model)) {
            return $this->whereNotNull($morphType, $boolean);
        }

        if (is_string($model)) {
            $model = $this->getMorphTypeForQuery($model);

            return $this->whereNot(fn ($query) => $query->whereNullSafeEquals(
                $morphType,
                $model
            ), null, null, $boolean);
        }

        $models = BaseCollection::wrap($model);

        if ($models->isEmpty()) {
            throw new InvalidArgumentException('Collection given to whereNotMorphedTo method may not be empty.');
        }

        return $this->whereNot(function ($query) use ($relation, $models, $morphType, $foreignKey) {
            // A numeric morph alias becomes an integer as a group key.
            $models->groupBy(fn ($model) => $model->getMorphClass())->each(function ($models, $morphClass) use ($query, $relation, $morphType, $foreignKey) {
                $query->orWhere(function ($query) use ($relation, $models, $morphClass, $morphType, $foreignKey) {
                    $query->whereNullSafeEquals($morphType, (string) $morphClass)
                        ->whereIn($foreignKey, $this->getOwnerKeys($models, $relation->getDeclaredOwnerKeyName()));
                });
            });
        }, null, null, $boolean);
    }

    /**
     * Add a morph-to relationship condition to the query with an "or where" clause.
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param null|iterable<int, Model>|Model|string $model
     * @return $this
     */
    public function orWhereMorphedTo(MorphTo|string $relation, mixed $model): static
    {
        return $this->whereMorphedTo($relation, $model, 'or');
    }

    /**
     * Add a not morph-to relationship condition to the query with an "or where" clause.
     *
     * @param  MorphTo<*, *>|string  $relation
     * @param null|iterable<int, Model>|Model|string $model
     * @return $this
     */
    public function orWhereNotMorphedTo(MorphTo|string $relation, mixed $model): static
    {
        return $this->whereNotMorphedTo($relation, $model, 'or');
    }

    /**
     * Resolve the morph type for a relationship query.
     *
     * @throws ClassMorphViolationException
     */
    protected function getMorphTypeForQuery(string $model): string
    {
        if (Relation::requiresMorphMap()) {
            $morphMap = Relation::morphMap();

            if (
                ! in_array($model, $morphMap, true)
                && ! array_key_exists($model, $morphMap)
                && is_a($model, Model::class, true)
            ) {
                throw new ClassMorphViolationException($model);
            }
        }

        return (string) Relation::getMorphAlias($model);
    }

    /**
     * Get the keys that a relationship stores for the given models.
     *
     * @param BaseCollection<array-key, *> $models
     * @return array<array-key, mixed>
     */
    private function getOwnerKeys(BaseCollection $models, ?string $name): array
    {
        $owner = $models->first();
        $name ??= $owner->getKeyName();

        return $owner->prepareKeysForQuery($name, array_map(static fn (Model $model): mixed => $model->getAttribute($name), $models->all()));
    }

    /**
     * Add a "belongs to" relationship where clause to the query.
     *
     * @param EloquentCollection<array-key, *>|Model $related
     * @return $this
     *
     * @throws InvalidArgumentException
     * @throws RelationNotFoundException
     */
    public function whereBelongsTo(mixed $related, ?string $relationshipName = null, string $boolean = 'and'): static
    {
        if (! $related instanceof EloquentCollection) {
            $relatedCollection = $related->newCollection([$related]);
        } else {
            $relatedCollection = $related;

            $related = $relatedCollection->first();
        }

        if ($related === null) {
            throw new InvalidArgumentException('Collection given to whereBelongsTo method may not be empty.');
        }

        $relationshipName ??= StrCache::camel(class_basename($related));

        try {
            $relationship = $this->model->{$relationshipName}();
        } catch (BadMethodCallException) {
            throw RelationNotFoundException::make($this->model, $relationshipName);
        }

        if (! $relationship instanceof BelongsTo) {
            throw RelationNotFoundException::make($this->model, $relationshipName, BelongsTo::class);
        }

        $this->whereIn(
            $this->qualifyColumn($relationship->getQualifiedForeignKeyName()),
            $this->getOwnerKeys($relatedCollection, $relationship->getOwnerKeyName()),
            $boolean,
        );

        return $this;
    }

    /**
     * Add a "BelongsTo" relationship with an "or where" clause to the query.
     *
     * @param EloquentCollection<array-key, *>|Model $related
     * @return $this
     */
    public function orWhereBelongsTo(mixed $related, ?string $relationshipName = null): static
    {
        return $this->whereBelongsTo($related, $relationshipName, 'or');
    }

    /**
     * Add a "belongs to many" relationship where clause to the query.
     *
     * @param EloquentCollection<array-key, *>|Model $related
     * @return $this
     *
     * @throws InvalidArgumentException
     * @throws RelationNotFoundException
     */
    public function whereAttachedTo(mixed $related, ?string $relationshipName = null, string $boolean = 'and'): static
    {
        $relatedCollection = $related instanceof EloquentCollection ? $related : $related->newCollection([$related]);

        $related = $relatedCollection->first();

        if ($related === null) {
            throw new InvalidArgumentException('Collection given to whereAttachedTo method may not be empty.');
        }

        $relationshipName ??= StrCache::plural(StrCache::camel(class_basename($related)));

        try {
            $relationship = $this->model->{$relationshipName}();
        } catch (BadMethodCallException) {
            throw RelationNotFoundException::make($this->model, $relationshipName);
        }

        if (! $relationship instanceof BelongsToMany) {
            throw RelationNotFoundException::make($this->model, $relationshipName, BelongsToMany::class);
        }

        $this->has(
            $relationshipName,
            boolean: $boolean,
            callback: fn (Builder $query) => $query->whereKey($relatedCollection->pluck($related->getKeyName())),
        );

        return $this;
    }

    /**
     * Add a "belongs to many" relationship with an "or where" clause to the query.
     *
     * @param EloquentCollection<array-key, *>|Model $related
     * @return $this
     *
     * @throws RuntimeException
     */
    public function orWhereAttachedTo(mixed $related, ?string $relationshipName = null): static
    {
        return $this->whereAttachedTo($related, $relationshipName, 'or');
    }

    /**
     * Add subselect queries to include an aggregate value for a relationship.
     *
     * @return $this
     */
    public function withAggregate(mixed $relations, ExpressionContract|string $column, ?string $function = null): static
    {
        if (is_string($relations) ? $relations === '' : empty($relations)) {
            return $this;
        }

        $relations = is_array($relations) ? $relations : [$relations];

        // Aggregate aliases are not relationship paths and need no eager-load parent expansion.
        foreach ($this->prepareNestedWithRelationships($relations) as $name => $constraints) {
            $name = (string) $name;

            // First we will determine if the name has been aliased using an "as" clause on the name
            // and if it has we will extract the actual relationship name and the desired name of
            // the resulting column. This allows multiple aggregates on the same relationships.
            $segments = explode(' ', $name);

            unset($alias);

            if (count($segments) === 3 && Str::lower($segments[1]) === 'as') {
                [$name, $alias] = [$segments[0], $segments[2]];
            }

            $relation = $this->getRelationWithoutConstraints($name);

            if ($function) {
                if ($this->getQuery()->getGrammar()->isExpression($column)) {
                    $aggregateColumn = $this->getQuery()->getGrammar()->getValue($column);
                } else {
                    $aggregateColumn = $this->getQuery()->getGrammar()->wrap(
                        $column === '*'
                            ? $column
                            : $relation->getRelated()->qualifyColumn($this->getRelationHashedColumn($column, $relation))
                    );
                }

                $expression = $function === 'exists' ? $aggregateColumn : sprintf('%s(%s)', $function, $aggregateColumn);
            } else {
                $expression = $this->getQuery()->getGrammar()->getValue($column);
            }

            // Here, we will grab the relationship sub-query and prepare to add it to the main query
            // as a sub-select. First, we'll get the "has" query and use that to get the relation
            // sub-query. We'll format this relationship name and append this column if needed.
            /** @var Builder<*> $query */
            $query = $relation->getRelationExistenceQuery(
                $relation->getRelated()->newQuery(),
                $this,
                new Expression($expression)
            )->setBindings([], 'select');

            $query->callScope($constraints);

            $query = $this->mergeRelationConstraints($query, $relation)->toBase();

            // If the query contains certain elements like orderings / more than one column selected
            // then we will remove those elements from the query so that it will execute properly
            // when given to the database. Otherwise, we may receive SQL errors or poor syntax.
            $query->orders = null;
            $query->setBindings([], 'order');

            // @phpstan-ignore argument.type (the existence query always selects a column)
            if (count($query->columns) > 1) {
                $query->columns = [$query->columns[0]];
                $query->bindings['select'] = [];
            }

            // Finally, we will make the proper column alias to the query and run this sub-select on
            // the query builder. Then, we will return the builder instance back to the developer
            // for further constraint chaining that needs to take place on the query as needed.
            $alias ??= StrCache::snake(
                preg_replace(
                    '/[^[:alnum:][:space:]_]/u',
                    '',
                    sprintf('%s %s %s', $name, $function, strtolower($this->getQuery()->getGrammar()->getValue($column)))
                ) ?? throw new RuntimeException(preg_last_error_msg())
            );

            $this->ensureNoTimeoutOnRelationshipConstraint($query);

            if ($function === 'exists') {
                $query = $this->query->prepareRelationshipSubquery($query);
            }

            if (is_null($this->query->columns)) {
                $this->query->select([$this->query->getDefaultSelectColumn()]);
            }

            if ($function === 'exists') {
                $this->selectRaw(
                    sprintf('%s as %s', $this->getQuery()->grammar->compileExistsColumn($query->toSql()), $this->getQuery()->grammar->wrapIdentifier($alias)),
                    $query->getBindings()
                )->withCasts([$alias => 'bool']);
            } else {
                $this->selectSub(
                    $function ? $query : $query->limit(1),
                    $alias
                );
            }
        }

        return $this;
    }

    /**
     * Get the relation hashed column name for the given column and relation.
     *
     * @param  Relation<*, *, *>  $relation
     */
    protected function getRelationHashedColumn(string $column, Relation $relation): string
    {
        if (str_contains($column, '.')) {
            return $column;
        }

        return $this->getSourceName() === $relation->getQuery()->getSourceName()
            ? "{$relation->getRelationCountHash(false)}.{$column}"
            : $column;
    }

    /**
     * Add subselect queries to count the relations.
     *
     * @return $this
     */
    public function withCount(mixed $relations): static
    {
        return $this->withAggregate(Builder::eagerLoadArguments(func_get_args()), '*', 'count');
    }

    /**
     * Add subselect queries to include the max of the relation's column.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relation
     * @return $this
     */
    public function withMax(string|array $relation, ExpressionContract|string $column): static
    {
        return $this->withAggregate($relation, $column, 'max');
    }

    /**
     * Add subselect queries to include the min of the relation's column.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relation
     * @return $this
     */
    public function withMin(string|array $relation, ExpressionContract|string $column): static
    {
        return $this->withAggregate($relation, $column, 'min');
    }

    /**
     * Add subselect queries to include the sum of the relation's column.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relation
     * @return $this
     */
    public function withSum(string|array $relation, ExpressionContract|string $column): static
    {
        return $this->withAggregate($relation, $column, 'sum');
    }

    /**
     * Add subselect queries to include the average of the relation's column.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relation
     * @return $this
     */
    public function withAvg(string|array $relation, ExpressionContract|string $column): static
    {
        return $this->withAggregate($relation, $column, 'avg');
    }

    /**
     * Add subselect queries to include the existence of related models.
     *
     * @param array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string $relation
     * @return $this
     */
    public function withExists(string|array $relation): static
    {
        return $this->withAggregate($relation, '*', 'exists');
    }

    /**
     * Add the "has" condition where clause to the query.
     *
     * @param  Builder<*>  $hasQuery
     * @param  Relation<*, *, *>  $relation
     * @return $this
     */
    protected function addHasWhere(Builder $hasQuery, Relation $relation, string $operator, ExpressionContract|int $count, string $boolean): static
    {
        $this->mergeRelationConstraints($hasQuery, $relation);
        $query = $hasQuery->toBase();

        $this->ensureNoTimeoutOnRelationshipConstraint($query);

        return $this->canUseExistsForExistenceCheck($operator, $count)
            ? $this->addWhereExistsQuery($query, $boolean, $operator === '<' && $count === 1)
            : $this->addWhereCountQuery($query, $operator, $count, $boolean);
    }

    /**
     * Merge the relation's constraints without changing the original relation's table names.
     *
     * @template TQuery of Builder<*>
     *
     * @param TQuery $query
     * @param Relation<*, *, *> $relation
     * @return TQuery
     */
    private function mergeRelationConstraints(Builder $query, Relation $relation): Builder
    {
        $from = $relation->getQuery();

        if ($relation instanceof HasOneOrManyThrough) {
            $source = $this->getSourceName();

            if ($source === $relation->getParent()->getTable() && $source !== $from->getSourceName()) {
                return $query->withoutGlobalScopes($from->removedScopes())->mergeWheres(
                    $this->requalifyWhereTables($from->getQuery()->wheres, $source, HasOneOrManyThrough::THROUGH_ALIAS),
                    $from->getQuery()->getRawBindings()['where']
                );
            }
        }

        return $query->mergeConstraintsFrom($from);
    }

    /**
     * Merge the where constraints from another query to the current query.
     *
     * @param  Builder<*>  $from
     * @return $this
     */
    public function mergeConstraintsFrom(Builder $from): static
    {
        $whereBindings = $from->getQuery()->getRawBindings()['where'] ?? [];

        $wheres = $from->getQuery()->wheres;

        if ($wheres && ($source = $from->getSourceName()) !== ($target = $this->getSourceName())) {
            $wheres = $this->requalifyWhereTables($wheres, $source, $target);
        }

        // Here we have some other query that we want to merge the where constraints from. We will
        // copy over any where constraints on the query as well as remove any global scopes the
        // query might have removed. Then we will return ourselves with the finished merging.
        return $this->withoutGlobalScopes(
            $from->removedScopes()
        )->mergeWheres(
            $wheres,
            $whereBindings
        );
    }

    /**
     * Updates the table name for any columns with a new qualified name.
     *
     * @param array<int, array<string, mixed>> $wheres
     * @return ($wheres is list ? list<array<string, mixed>> : array<int, array<string, mixed>>)
     */
    protected function requalifyWhereTables(array $wheres, string $from, string $to): array
    {
        return array_map(fn (array $where) => $this->requalifyColumns($where, $from, $to), $wheres);
    }

    /**
     * Update references to an outer table without walking lists of bound values.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, mixed> $clause
     * @return array<TKey, mixed>
     */
    private function requalifyColumns(array $clause, string $from, string $to): array
    {
        foreach ($clause as $key => $value) {
            if ($key === 'value' || ($key === 'values' && ($clause['type'] ?? null) !== 'betweenColumns'
                && ! (($value[0] ?? null) instanceof SubqueryExpression))) {
                continue;
            }

            if (is_string($value)) {
                // Raw SQL already includes the physical prefix. Only replace the leading qualifier.
                $prefix = $key === 'sql' ? $this->query->getConnection()->getTablePrefix() : '';

                if (str_starts_with($value, $prefix . $from . '.')) {
                    $clause[$key] = $prefix . $to . substr($value, strlen($prefix . $from));
                }
            } elseif (is_array($value)) {
                $clause[$key] = $this->requalifyColumns($value, $from, $to);
            } elseif ($value instanceof SubqueryExpression) {
                $clause[$key] = $value->mapQuery(fn (QueryBuilder $query) => $this->requalifySubquery($query, $from, $to));
            } elseif ($value instanceof QueryBuilder) {
                $clause[$key] = $this->requalifySubquery($value, $from, $to, ($clause['type'] ?? null) === 'Nested');
            }
        }

        return $clause;
    }

    /**
     * Requalify correlated columns unless the subquery defines the name itself.
     *
     * @template TQuery of QueryBuilder
     *
     * @param TQuery $query
     * @return TQuery
     */
    private function requalifySubquery(QueryBuilder $query, string $from, string $to, bool $nested = false): QueryBuilder
    {
        $shadowed = ! $nested && ($query->getFromAlias() === $from
            || array_any($query->joins ?? [], static fn (JoinClause $join) => $join->introducesTable($from)));

        // Union members each have their own sources.
        if ($shadowed && ! $query->unions) {
            return $query;
        }

        $query = clone $query;

        if (! $shadowed) {
            foreach (['columns', 'groups'] as $part) {
                if ($query->{$part}) {
                    $query->{$part} = $this->requalifyColumns($query->{$part}, $from, $to);
                }
            }

            foreach (['wheres', 'havings', 'orders'] as $part) {
                if ($query->{$part}) {
                    $query->{$part} = $this->requalifyWhereTables($query->{$part}, $from, $to);
                }
            }

            if ($query->joins) {
                $query->joins = array_map(fn (JoinClause $join) => $this->requalifySubquery($join, $from, $to), $query->joins);
            }
        }

        if ($query->unions) {
            $query->unions = array_map(function (array $union) use ($from, $to) {
                $union['query'] = $this->requalifySubquery($union['query'], $from, $to);

                return $union;
            }, $query->unions);
        }

        return $query;
    }

    /**
     * Add a sub-query count clause to this query.
     *
     * @return $this
     */
    protected function addWhereCountQuery(QueryBuilder $query, string $operator = '>=', ExpressionContract|int $count = 1, string $boolean = 'and'): static
    {
        $query = $this->query->prepareRelationshipSubquery($query);
        $expression = new SubqueryExpression($query, '(', ')');
        $this->query->addBinding($query->getBindings(), 'where');

        return $this->where(
            $expression,
            $operator,
            is_numeric($count) ? new Expression($count) : $count,
            $boolean
        );
    }

    /**
     * Ensure a relationship constraint does not carry a statement-level timeout.
     *
     * @throws InvalidArgumentException
     */
    protected function ensureNoTimeoutOnRelationshipConstraint(QueryBuilder $query): void
    {
        if ($query->timeout !== null) {
            throw new InvalidArgumentException(
                'A relationship constraint cannot define its own query timeout. Apply the timeout to the outer query instead.'
            );
        }
    }

    /**
     * Get the "has relation" base query instance.
     *
     * @return Relation<*, *, *>
     */
    protected function getRelationWithoutConstraints(string $relation): Relation
    {
        return Relation::noConstraintsForRelation(function () use ($relation): Relation {
            return $this->getModel()->{$relation}();
        });
    }

    /**
     * Check if we can run an "exists" query to optimize performance.
     */
    protected function canUseExistsForExistenceCheck(string $operator, ExpressionContract|int $count): bool
    {
        return ($operator === '>=' || $operator === '<') && $count === 1;
    }
}
