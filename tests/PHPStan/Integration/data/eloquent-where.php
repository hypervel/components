<?php

declare(strict_types=1);

namespace EloquentWhereCompatibility;

use App\Post;
use App\PostBuilder;
use App\User;
use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;

use function func_num_args;

function callbacks(User $user, ?string $maybeOperator, CustomWhereNotBuilder $customBuilder): void
{
    User::query()->where(static function (QueryBuilder $query): void {
        $query->selectRaw('COUNT(*)')->from('posts');
    }, '=', 2);

    $subquery = fn (QueryBuilder $query) => $query->selectRaw('COUNT(*)')->from('posts');
    $nested = static fn (EloquentBuilder $query) => $query->whereKey(1);

    User::where($subquery, 2);
    $user->firstWhere($subquery, '=', 2);
    User::query()->whereNot($subquery, '=', 2);
    User::query()->orWhereNot($subquery, '=', 2);
    $user->posts()->where($subquery, '=', 2);
    $user->posts()->firstWhere($subquery, null);
    $user->posts()->firstWhere($subquery, null, 2);
    $user->transactions()->firstWhere($subquery, null);
    $user->transactions()->firstWhere($subquery, null, 2);
    Post::where($subquery, '=', 2);

    User::query()->where($nested);
    User::firstWhere($nested);
    User::query()->whereNot($nested);
    User::query()->orWhereNot($nested);
    User::query()->orWhereNot($nested, null, null);
    User::query()->whereNot($subquery, null, 2);
    User::query()->whereNot($subquery, null);
    User::query()->whereNot(column: $subquery, operator: null);
    User::query()->whereNot(column: $nested, value: null);
    User::query()->whereNot(column: $nested, boolean: 'or');
    User::query()->whereNot(static fn (EloquentBuilder|QueryBuilder $query) => $query, $maybeOperator, null);
    User::query()->orWhereNot($subquery, null);
    $user->posts()->firstWhere(static fn (PostBuilder $query) => $query->whereKey(1));
    $user->transactions()->firstWhere(static fn (EloquentBuilder $query) => $query->whereKey(1));
    Post::where(static fn (PostBuilder $query) => $query->whereKey(1));
    $customBuilder->whereNot($subquery);

    User::query()->where(column: $subquery, operator: '=', value: 2);
    User::query()->where(column: $subquery, value: 2);

    User::orWhere($nested);
    User::query()->orWhere($subquery, null);
    User::query()->orWhere($nested, null, null);
    User::query()->orWhere($subquery, '=', 2);
    Post::orWhere(static fn (PostBuilder $query) => $query->whereKey(1));

    User::query()->where($subquery);
    User::query()->firstWhere($subquery);
    User::query()->where(column: $nested, value: 2);
    User::query()->whereNot($nested, null, 2);
    $user->posts()->firstWhere(static fn (PostBuilder $query) => $query->whereKey(1), '=', 2);
    $user->transactions()->firstWhere(static fn (EloquentBuilder $query) => $query->whereKey(1), null, 2);

    User::query()->whereNot($subquery);
    User::query()->whereNot(static function (QueryBuilder $query): void {});
    User::query()->whereNot($nested, null);
    User::query()->whereNot(column: $nested, operator: null);
    User::query()->whereNot(column: $subquery, value: null);
    User::query()->whereNot($subquery, $maybeOperator, null);
    User::query()->orWhereNot($subquery, null, null);
    User::orWhere($subquery);
    $user->posts()->whereNot($subquery);
    $user->posts()->firstWhere($nested, null);
    $user->transactions()->firstWhere($subquery);

    User::query()->where($nested, '=', 2);
    User::query()->firstWhere($nested, '=', 2);
    User::query()->whereNot($nested, '=', 2);
    User::query()->orWhereNot($nested, '=', 2);
    User::query()->orWhere($nested, '=', 2);
    User::query()->orWhere(function (int $query): void {});
    User::query()->whereNot(function (int $query): void {});
}

/** @extends EloquentBuilder<User> */
class CustomWhereNotBuilder extends EloquentBuilder
{
    /**
     * Add a basic "where not" clause, treating a single closure argument as a null-compared subquery.
     */
    public function whereNot(array|Closure|EloquentBuilder|QueryBuilder|Relation|Expression|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and'): static
    {
        if (func_num_args() === 1 && $column instanceof Closure) {
            return parent::whereNot($column, null);
        }

        return parent::whereNot($column, $operator, $value, $boolean);
    }
}
