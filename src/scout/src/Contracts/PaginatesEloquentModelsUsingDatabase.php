<?php

declare(strict_types=1);

namespace Hypervel\Scout\Contracts;

use Hypervel\Contracts\Pagination\LengthAwarePaginator;
use Hypervel\Contracts\Pagination\Paginator;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;

/**
 * Contract for engines that paginate directly from the database.
 *
 * This interface is implemented by the DatabaseEngine to provide native
 * database pagination, which is more efficient than the default Scout
 * pagination that fetches IDs first and then hydrates models.
 */
interface PaginatesEloquentModelsUsingDatabase
{
    /**
     * Paginate the given search on the engine using database pagination.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginateUsingDatabase(
        Builder $builder,
        int $perPage,
        string $pageName,
        int $page
    ): LengthAwarePaginator;

    /**
     * Paginate the given search on the engine using simple database pagination.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return Paginator<int, TModel>
     */
    public function simplePaginateUsingDatabase(
        Builder $builder,
        int $perPage,
        string $pageName,
        int $page
    ): Paginator;
}
