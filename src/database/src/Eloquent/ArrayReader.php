<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Iteration;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\LazyCollection;

use function is_array;

/**
 * Read a snapshot of an Eloquent query without exposing mutation methods.
 */
class ArrayReader
{
    /**
     * Create a reader for the given query snapshot.
     *
     * @param Builder<*>|Relation<*, *, *> $query
     */
    public function __construct(private readonly Builder|Relation $query)
    {
    }

    /**
     * Get the serialized records.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return BaseCollection<int, array<array-key, mixed>>
     */
    public function get(array|string $columns = ['*']): BaseCollection
    {
        $query = clone $this->query;

        return self::convert($query::class === Builder::class
            ? $query->getForArrayReader($columns)
            : $query->get((array) $columns));
    }

    /**
     * Get the first matching record.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return null|array<array-key, mixed>
     */
    public function first(array|string $columns = ['*']): ?array
    {
        return (clone $this->query)->first((array) $columns)?->toArray();
    }

    /**
     * Get the first matching record or throw an exception.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return array<array-key, mixed>
     */
    public function firstOrFail(array|string $columns = ['*']): array
    {
        return (clone $this->query)->firstOrFail((array) $columns)->toArray();
    }

    /**
     * Get the only matching record or throw an exception.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return array<array-key, mixed>
     */
    public function sole(array|string $columns = ['*']): array
    {
        return (clone $this->query)->sole($columns)->toArray();
    }

    /**
     * Find one or more records by primary key.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ($id is Model ? null|array<array-key, mixed> : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? BaseCollection<int, array<array-key, mixed>> : null|array<array-key, mixed>))
     */
    public function find(mixed $id, array|string $columns = ['*']): BaseCollection|array|null
    {
        if ($this->query::class === Builder::class && ! $id instanceof Model && (is_array($id) || $id instanceof Arrayable)) {
            return $this->findMany($id, $columns);
        }

        $result = (clone $this->query)->find($id, (array) $columns);

        return $result instanceof BaseCollection ? self::convert($result) : $result?->toArray();
    }

    /**
     * Find multiple records by primary key.
     *
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>> $ids
     * @param array<array-key, Expression|string>|string $columns
     * @return BaseCollection<int, array<array-key, mixed>>
     */
    public function findMany(Arrayable|array $ids, array|string $columns = ['*']): BaseCollection
    {
        $query = clone $this->query;

        if ($query::class !== Builder::class) {
            return self::convert($query->findMany($ids, (array) $columns));
        }

        $ids = $ids instanceof Model ? [$ids] : Arr::from($ids);

        return self::convert($ids === [] ? $query->getModel()->newCollection() : $query->whereKey($ids)->getForArrayReader($columns));
    }

    /**
     * Find the requested records or throw an exception.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return ($id is Model ? array<array-key, mixed> : ($id is (array<mixed>|Arrayable<array<array-key, mixed>>) ? BaseCollection<int, array<array-key, mixed>> : array<array-key, mixed>))
     */
    public function findOrFail(mixed $id, array|string $columns = ['*']): BaseCollection|array
    {
        $result = (clone $this->query)->findOrFail($id, (array) $columns);

        return $result instanceof BaseCollection ? self::convert($result) : $result->toArray();
    }

    /**
     * Paginate the matching records.
     *
     * @param null|(Closure(int): ?int)|int $perPage
     * @param array<array-key, Expression|string>|string $columns
     * @param null|(Closure(): ?int)|int $total
     * @return LengthAwarePaginator<int, array<array-key, mixed>, BaseCollection<int, array<array-key, mixed>>>
     */
    public function paginate(Closure|int|null $perPage = null, array|string $columns = ['*'], string $pageName = 'page', ?int $page = null, Closure|int|null $total = null): LengthAwarePaginator
    {
        $query = clone $this->query;

        if ($query::class !== Builder::class) {
            $paginator = $query->paginate($perPage, (array) $columns, $pageName, $page, $total);
            $paginator->setCollection(self::convert($paginator->getCollection()));

            return $paginator;
        }

        $page ??= Paginator::resolveCurrentPage($pageName);
        $total = value($total) ?? $query->toBase()->getCountForPagination();
        $perPage = value($perPage, $total) ?: $query->getModel()->getPerPage();
        $results = $total ? $query->forPage($page, $perPage)->getForArrayReader($columns) : $query->getModel()->newCollection();

        return Container::getInstance()->makeWith(LengthAwarePaginator::class, [
            'items' => self::convert($results), 'total' => $total, 'perPage' => $perPage, 'currentPage' => $page,
            'options' => ['path' => Paginator::resolveCurrentPath(), 'pageName' => $pageName],
        ]);
    }

    /**
     * Paginate without counting the records.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return Paginator<int, array<array-key, mixed>, BaseCollection<int, array<array-key, mixed>>>
     */
    public function simplePaginate(?int $perPage = null, array|string $columns = ['*'], string $pageName = 'page', ?int $page = null): Paginator
    {
        $query = clone $this->query;

        if ($query::class !== Builder::class) {
            $paginator = $query->simplePaginate($perPage, (array) $columns, $pageName, $page);
        } else {
            $page ??= Paginator::resolveCurrentPage($pageName);
            $perPage = $perPage ?: $query->getModel()->getPerPage();
            $results = $query->offset(($page - 1) * $perPage)->limit($perPage + 1)->getForArrayReader($columns);

            // The extra row decides whether another page exists. Never run its serializers.
            $paginator = Container::getInstance()->makeWith(Paginator::class, [
                'items' => $results instanceof ArrayBatch ? $results->rows : $results,
                'perPage' => $perPage, 'currentPage' => $page,
                'options' => ['path' => Paginator::resolveCurrentPath(), 'pageName' => $pageName],
            ]);

            if ($results instanceof ArrayBatch) {
                $paginator->setCollection($results->toCollection($paginator->items()));

                return $paginator;
            }
        }

        $paginator->setCollection(self::convert($paginator->getCollection()));

        return $paginator;
    }

    /**
     * Paginate using the original models' cursor keys.
     *
     * @param array<array-key, Expression|string>|string $columns
     * @return CursorPaginator<int, array<array-key, mixed>, BaseCollection<int, array<array-key, mixed>>>
     */
    public function cursorPaginate(?int $perPage = null, array|string $columns = ['*'], string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        $paginator = (clone $this->query)->cursorPaginate($perPage, (array) $columns, $cursorName, $cursor);
        $paginator->preserveCursors();
        $paginator->setCollection(self::convert($paginator->getCollection()));

        return $paginator;
    }

    /**
     * Read the records in chunks.
     *
     * @param callable(BaseCollection<int, array<array-key, mixed>>, int): (null|Iteration|void) $callback
     */
    public function chunk(int $count, callable $callback): bool
    {
        if ($this->query::class === Builder::class) {
            return $this->query->chunkForArrayReader($count, self::convertChunk($callback));
        }

        return (clone $this->query)->chunk($count, self::convertChunk($callback));
    }

    /**
     * Read chunks in ascending key order.
     *
     * @param callable(BaseCollection<int, array<array-key, mixed>>, int): (null|Iteration|void) $callback
     */
    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return (clone $this->query)->chunkById($count, self::convertChunk($callback), $column, $alias);
    }

    /**
     * Read chunks in descending key order.
     *
     * @param callable(BaseCollection<int, array<array-key, mixed>>, int): (null|Iteration|void) $callback
     */
    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return (clone $this->query)->chunkByIdDesc($count, self::convertChunk($callback), $column, $alias);
    }

    /**
     * Convert only the callback input, leaving the original records available for paging.
     *
     * @param callable(BaseCollection<int, array<array-key, mixed>>, int): (null|Iteration|void) $callback
     */
    private static function convertChunk(callable $callback): Closure
    {
        return static fn (ArrayBatch|BaseCollection $results, int $page) => $callback(self::convert($results), $page);
    }

    /**
     * Convert a complete result, honoring custom collection serialization.
     *
     * @param ArrayBatch|BaseCollection<int, mixed> $results
     * @return BaseCollection<int, array<array-key, mixed>>
     */
    private static function convert(ArrayBatch|BaseCollection $results): BaseCollection
    {
        return $results instanceof ArrayBatch ? $results->toCollection() : new BaseCollection($results->toArray());
    }

    /**
     * Stream records in query order.
     *
     * @return LazyCollection<int, array<array-key, mixed>>
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        return (clone $this->query)->lazy($chunkSize)->map(static fn (Model $model): array => $model->toArray());
    }

    /**
     * Stream records in ascending key order.
     *
     * @return LazyCollection<int, array<array-key, mixed>>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return (clone $this->query)->lazyById($chunkSize, $column, $alias)->map(static fn (Model $model): array => $model->toArray());
    }

    /**
     * Stream records in descending key order.
     *
     * @return LazyCollection<int, array<array-key, mixed>>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return (clone $this->query)->lazyByIdDesc($chunkSize, $column, $alias)->map(static fn (Model $model): array => $model->toArray());
    }
}
