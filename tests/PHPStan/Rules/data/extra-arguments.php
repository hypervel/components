<?php

declare(strict_types=1);

namespace ExtraArguments;

use App\Post;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Support\Facades\Config;

use function func_get_arg;
use function func_num_args;

/** @param Builder<Post> $posts */
function calls(?QueryBuilder $query, Builder $posts, array $arguments): void
{
    new WithoutOverlapping('orders', 10, 180);
    new class('orders', 10, 180) extends WithoutOverlapping {};
    $query?->orWhere('title', '=', 'First', 'extra');
    $posts->whereDate('created_at', '=', '2026-01-01', 'and', 'extra');
    CountsArguments::given('first', 'second');
    Config::nullableString('app.name', null, 'extra');

    new WithoutOverlapping('orders', lockSeconds: 180);
    new WithoutOverlapping(...$arguments);
    $query?->select('title', 'body');
    $posts->select('title', 'body');
    CountsArguments::second(1, 2);
    CountsArguments::many(1, 2);
    CountsArguments::one(1, 2);
    CountsArguments::given(...);
    $query?->latest()->orWhere('title', '=', 'First', 'extra');
}

class CountsArguments
{
    public static function given(?string $first = null): bool
    {
        // Mentioning func_get_args() here does not mean we read the extras.
        return func_num_args() > 0;
    }

    public static function second(int $first): int
    {
        return func_get_arg(1);
    }

    public static function many(int ...$arguments): void
    {
    }

    public static function one(int $first): void
    {
    }
}

class JobLock extends WithoutOverlapping
{
    /** @param class-string<WithoutOverlapping> $middleware */
    public static function create(string $middleware): void
    {
        new $middleware('orders', 10, 180);
        new static('orders', 10, 180);
    }
}

function input(\Hypervel\Http\Request $request, \Hypervel\Http\RedirectResponse $response): void
{
    $response->withInput(['name' => 'wrong']);
    $response->onlyInput('name', 'email');
    $response->exceptInput('name', 'email');
    $request->flashOnly('name', 'email');
    $request->flashExcept('name', 'email');
    \Hypervel\Support\Facades\Request::flashOnly('name', 'email');
}
