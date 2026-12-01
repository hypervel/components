<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\Collection;
use InvalidArgumentException;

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
     * @param array<array-key, Closure|string> $fields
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
     * Paginate the projected rows.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>, Collection<int, array<string, mixed>>>
     */
    public function paginate(?int $perPage = null, string $pageName = 'page', ?int $page = null): LengthAwarePaginator
    {
        [$query, $columns, $relations] = $this->mapper->prepare(clone $this->builder);
        $paginator = $query->paginate($perPage ?? $this->builder->getModel()->getPerPage(), $columns, $pageName, $page);

        return $paginator->setCollection($this->mapper->mapRows($paginator->getCollection(), $relations));
    }
}
