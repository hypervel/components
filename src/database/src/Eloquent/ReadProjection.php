<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Read raw columns into explicit output fields without constructing a model per row.
 *
 * @template TModel of Model
 */
final class ReadProjection
{
    private ProjectionMapper $mapper;

    /**
     * Define the output fields and the keys needed to match related rows.
     *
     * @param Builder<TModel> $builder
     * @param array<array-key, array|Closure|MorphProjection|string> $fields
     * @param array<string, array|MorphProjection> $relations
     */
    public function __construct(private Builder $builder, array $fields, array $relations = [])
    {
        if ($fields === [] && $relations === []) {
            throw new InvalidArgumentException('A read projection requires at least one field or relationship.');
        }

        $this->mapper = new ProjectionMapper($fields, $relations);
    }

    /**
     * Get the projected rows.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function get(): Collection
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);

        return $this->mapper->mapRows($query->get($columns), $relations);
    }

    /**
     * Get the first projected row.
     *
     * @return null|array<string, mixed>
     */
    public function first(): ?array
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);

        return $this->mapper->mapRows($query->limit(1)->get($columns), $relations)->first();
    }

    /**
     * Get the first projected row or throw the model's not-found exception.
     *
     * @return array<string, mixed>
     */
    public function firstOrFail(): array
    {
        return $this->first() ?? throw (new ModelNotFoundException)->setModel($this->builder->getModel()::class);
    }

    /**
     * Get the only matching row or throw when the query does not match exactly one row.
     *
     * @return array<string, mixed>
     */
    public function sole(): array
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);

        try {
            $row = $query->sole($columns);
        } catch (RecordsNotFoundException) {
            throw (new ModelNotFoundException)->setModel($this->builder->getModel()::class);
        }

        return $this->mapper->mapRows(new Collection([$row]), $relations)->sole();
    }

    /**
     * Paginate the projected rows.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>, Collection<int, array<string, mixed>>>
     */
    public function paginate(Closure|int|null $perPage = null, string $pageName = 'page', ?int $page = null, Closure|int|null $total = null): LengthAwarePaginator
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);
        $default = $this->builder->getModel()->getPerPage();
        $size = $perPage instanceof Closure ? static fn (int $count) => $perPage($count) ?: $default : ($perPage ?: $default);
        $paginator = $query->paginate($size, $columns, $pageName, $page, $total);

        return $paginator->setCollection($this->mapper->mapRows($paginator->getCollection(), $relations));
    }

    /**
     * Paginate without issuing a total count query.
     *
     * @return Paginator<int, array<string, mixed>, Collection<int, array<string, mixed>>>
     */
    public function simplePaginate(?int $perPage = null, string $pageName = 'page', ?int $page = null): Paginator
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);
        $paginator = $query->simplePaginate($perPage ?? $this->builder->getModel()->getPerPage(), $columns, $pageName, $page);
        if (! $paginator instanceof Paginator) {
            throw new LogicException('Read projections require a paginator with a replaceable collection.');
        }

        return $paginator->setCollection($this->mapper->mapRows($paginator->getCollection(), $relations));
    }

    /**
     * Paginate using the raw ordered values even when the output omits or formats them.
     *
     * @return CursorPaginator<int, array<string, mixed>, Collection<int, array<string, mixed>>>
     */
    public function cursorPaginate(?int $perPage = null, string $cursorName = 'cursor', Cursor|string|null $cursor = null): CursorPaginator
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder, ordered: true);
        $orders = $query->unions ? $query->unionOrders : $query->orders;
        foreach ($orders ?? [] as $order) {
            if (! isset($order['direction']) || ! is_string($order['column'])) {
                throw new InvalidArgumentException('Cursor projections require named order columns. Select ordered expressions under an alias.');
            }
            if ($query->columns === null) {
                self::addPagingColumn($columns, $order['column']);
            }
        }
        $paginator = $query->cursorPaginate($perPage ?? $this->builder->getModel()->getPerPage(), $columns, $cursorName, $cursor);
        if (! $paginator instanceof CursorPaginator) {
            throw new LogicException('Read projections require a cursor paginator with a replaceable collection.');
        }

        return $paginator->preserveCursors()->setCollection($this->mapper->mapRows($paginator->getCollection(), $relations));
    }

    /**
     * Pass a batch of projected rows and its page number to the callback.
     *
     * @param callable(Collection<int, array<string, mixed>>, int): mixed $callback
     */
    public function chunk(int $count, callable $callback): bool
    {
        [$query, $project] = $this->batchQuery();

        return $query->chunk($count, fn (Collection $rows, int $page) => $callback($project($rows), $page));
    }

    /**
     * Pass projected rows to the callback in ascending key order.
     *
     * @param callable(Collection<int, array<string, mixed>>, int): mixed $callback
     */
    public function chunkById(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias, false);
    }

    /**
     * Pass projected rows to the callback in descending key order.
     *
     * @param callable(Collection<int, array<string, mixed>>, int): mixed $callback
     */
    public function chunkByIdDesc(int $count, callable $callback, ?string $column = null, ?string $alias = null): bool
    {
        return $this->orderedChunkById($count, $callback, $column, $alias, true);
    }

    /**
     * Traverse using the raw key so a projection formatter cannot change the next batch.
     */
    private function orderedChunkById(int $count, callable $callback, ?string $column, ?string $alias, bool $descending): bool
    {
        $column ??= $this->builder->getModel()->getQualifiedKeyName();
        [$query, $project] = $this->batchQuery($column);

        return $query->orderedChunkById(
            $count,
            fn (Collection $rows, int $page) => $callback($project($rows), $page),
            $column,
            $alias ?? Str::afterLast($column, '.'),
            $descending,
        );
    }

    /**
     * Iterate the projected rows in bounded eager-loaded batches.
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        return $this->lazyRows($chunkSize);
    }

    /**
     * Iterate in ascending order using the raw key to advance between batches.
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return $this->lazyRows($chunkSize, $column ?? $this->builder->getModel()->getQualifiedKeyName(), $alias);
    }

    /**
     * Iterate in descending order using the raw key to advance between batches.
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function lazyByIdDesc(int $chunkSize = 1000, ?string $column = null, ?string $alias = null): LazyCollection
    {
        return $this->lazyRows($chunkSize, $column ?? $this->builder->getModel()->getQualifiedKeyName(), $alias, true);
    }

    /**
     * Defer scoped queries and relation loading until iteration.
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    private function lazyRows(int $chunkSize, ?string $column = null, ?string $alias = null, bool $descending = false): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('The chunk size should be at least 1');
        }

        return new LazyCollection(function () use ($chunkSize, $column, $alias, $descending) {
            [$query, $project] = $this->batchQuery($column);
            $alias ??= $column === null ? null : Str::afterLast($column, '.');
            $rows = match (true) {
                $column === null => $query->lazy($chunkSize),
                $descending => $query->lazyByIdDesc($chunkSize, $column, $alias),
                default => $query->lazyById($chunkSize, $column, $alias),
            };

            foreach ($rows->chunk($chunkSize) as $batch) {
                foreach ($project($batch->collect()) as $row) {
                    yield $row;
                }
            }
        });
    }

    /**
     * Select the raw rows for traversal and resolve fresh eager-load queries for each batch.
     *
     * @return array{QueryBuilder, Closure}
     */
    private function batchQuery(?string $column = null): array
    {
        [$query, $columns, $relations, $scoped] = $this->mapper->prepare(clone $this->builder, ordered: $column === null);
        if ($query->columns === null) {
            if ($column !== null) {
                self::addPagingColumn($columns, $column);
            }
            $query->select($columns);
        }

        return [$query, function (Collection $rows) use (&$relations, $scoped): Collection {
            $batchRelations = $relations ?? $this->mapper->relationsFor($scoped);
            $relations = null;

            return $this->mapper->mapRows($rows, $batchRelations);
        }];
    }

    /**
     * Include a hidden traversal column without duplicating its selected value.
     */
    private static function addPagingColumn(array &$columns, string $column): void
    {
        $name = Str::afterLast($column, '.');
        foreach ($columns as $selected) {
            if (Str::afterLast($selected, '.') === $name) {
                if ($column !== $name && $selected !== $column) {
                    throw new InvalidArgumentException("Alias the paging column [{$column}] to distinguish it from [{$selected}].");
                }

                return;
            }
        }

        $columns[] = $column;
    }
}
