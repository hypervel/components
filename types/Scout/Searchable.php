<?php

declare(strict_types=1);

namespace Hypervel\Types\Scout;

use Hypervel\Contracts\Pagination\LengthAwarePaginator;
use Hypervel\Contracts\Pagination\Paginator;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\PaginatesEloquentModels;
use Hypervel\Scout\Contracts\PaginatesEloquentModelsUsingDatabase;
use Hypervel\Scout\Searchable;

use function PHPStan\Testing\assertType;

function test(User $user): void
{
    /* @phpstan-ignore method.void (asserts the void result) */
    assertType('null', Order::query()->where('price', '>', 100)->searchable());
    /* @phpstan-ignore method.void (asserts the void result) */
    assertType('null', Order::query()->unsearchable(500));
    /* @phpstan-ignore method.void (asserts the void result) */
    assertType('null', $user->orders()->searchable());
    /* @phpstan-ignore method.void (asserts the void result) */
    assertType('null', $user->storeOrders()->unsearchable());
}

/**
 * @param Builder<Order> $builder
 */
function assertScoutContractTypes(
    Builder $builder,
    DeletesByFilter $deletesByFilter,
    PaginatesEloquentModels $paginator,
    PaginatesEloquentModelsUsingDatabase $databasePaginator,
): void {
    $deletesByFilter->deleteByFilter($builder);

    assertType(LengthAwarePaginator::class . '<int, ' . Order::class . '>', $paginator->paginate($builder, 15, 1));
    assertType(Paginator::class . '<int, ' . Order::class . '>', $paginator->simplePaginate($builder, 15, 1));
    assertType(LengthAwarePaginator::class . '<int, ' . Order::class . '>', $databasePaginator->paginateUsingDatabase($builder, 15, 'page', 1));
    assertType(Paginator::class . '<int, ' . Order::class . '>', $databasePaginator->simplePaginateUsingDatabase($builder, 15, 'page', 1));
}

class Order extends Model
{
    use Searchable;
}

class Store extends Model
{
}

class User extends Model
{
    /**
     * Get the user's orders.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the orders placed through the user's stores.
     *
     * @return HasManyThrough<Order, Store, $this>
     */
    public function storeOrders(): HasManyThrough
    {
        return $this->hasManyThrough(Order::class, Store::class);
    }
}
