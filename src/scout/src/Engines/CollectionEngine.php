<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\Concerns\ConstrainsSearchableFields;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;

use function array_flip;
use function array_values;
use function call_user_func;
use function count;
use function get_class;
use function in_array;
use function is_array;
use function is_scalar;
use function json_encode;

/**
 * In-memory search engine using database queries and Collection filtering.
 *
 * Useful for testing without requiring an external search service.
 */
class CollectionEngine extends Engine
{
    use ConstrainsSearchableFields;

    /**
     * Update the given models in the search index.
     */
    public function update(EloquentCollection $models): void
    {
        // No-op - data lives in the database
    }

    /**
     * Update the given models without observing an external index operation.
     */
    public function runUpdate(EloquentCollection $models): void
    {
        $this->update($models);
    }

    /**
     * Remove the given models from the search index.
     */
    public function delete(EloquentCollection $models): void
    {
        // No-op - data lives in the database
    }

    /**
     * Delete the given models without observing an external index operation.
     */
    public function runDelete(EloquentCollection $models): void
    {
        $this->delete($models);
    }

    /**
     * Perform a search against the engine.
     *
     * @return array{results: array<Model>, total: int}
     */
    public function search(Builder $builder): mixed
    {
        $models = $this->searchModels($builder);

        if ($builder->limit !== null) {
            $models = $models->take($builder->limit);
        }

        /** @var array<Model> $results */
        $results = $models->all();

        return [
            'results' => $results,
            'total' => count($models),
        ];
    }

    /**
     * Perform a paginated search against the engine.
     *
     * @return array{results: array<Model>, total: int}
     */
    public function paginate(Builder $builder, int $perPage, int $page): mixed
    {
        $models = $this->searchModels($builder);

        /** @var array<Model> $results */
        $results = $models->forPage($page, $perPage)->all();

        return [
            'results' => $results,
            'total' => count($models),
        ];
    }

    /**
     * Get the Eloquent models for the given builder.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @return EloquentCollection<int, Model>
     */
    protected function searchModels(Builder $builder): EloquentCollection
    {
        $query = $builder->model->query()
            ->when($builder->callback !== null, function ($query) use ($builder) {
                call_user_func($builder->callback, $query, $builder, $builder->query);
            })
            ->when($builder->callback === null, function (EloquentBuilder $query) use ($builder): void {
                $this->applySearchableFieldConstraints($query, $builder);
            })
            ->when(count($builder->orders) > 0, function ($query) use ($builder) {
                foreach ($builder->orders as $order) {
                    $query->orderBy($order['column'], $order['direction']);
                }
            }, function (EloquentBuilder $query) use ($builder) {
                $query->orderBy(
                    $query->qualifyColumn($builder->model->getScoutKeyName()),
                    'desc'
                );
            });

        /** @var EloquentCollection<int, Model> $models */
        $models = $this->ensureSoftDeletesAreHandled($builder, $query)
            ->get()
            ->values();

        if ($models->isEmpty()) {
            return $models;
        }

        /** @var Model&SearchableInterface $firstModel */
        $firstModel = $models->first();

        $searchableModels = $firstModel->makeSearchableUsing($models);

        $needle = $builder->query === '' ? '' : Str::lower($builder->query);

        return $searchableModels
            ->filter(function ($model) use ($builder, $needle) {
                /** @var Model&SearchableInterface $model */
                if (! $model->shouldBeSearchable()) {
                    return false;
                }

                if ($builder->query === '') {
                    return true;
                }

                foreach ($model->toSearchableArray() as $value) {
                    if ($this->searchableValueContains($value, $needle)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    /**
     * Determine if a searchable value or any of its nested leaves contains the search query.
     */
    protected function searchableValueContains(mixed $value, string $needle): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->searchableValueContains($item, $needle)) {
                    return true;
                }
            }

            return false;
        }

        if ($value === null) {
            return false;
        }

        if (! is_scalar($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return Str::contains(Str::lower((string) $value), $needle);
    }

    /**
     * Ensure that soft delete handling is properly applied to the query.
     *
     * The withTrashed/onlyTrashed/withoutTrashed methods are added dynamically
     * by SoftDeletingScope. We guard these calls with runtime checks for SoftDeletes
     * usage, making them safe but not statically analyzable.
     *
     * @template TModel of Model
     *
     * @param Builder<*> $builder
     * @param EloquentBuilder<TModel> $query
     * @return EloquentBuilder<TModel>
     */
    protected function ensureSoftDeletesAreHandled(Builder $builder, EloquentBuilder $query): EloquentBuilder
    {
        $softDeleteWhere = collect($builder->wheres)->firstWhere('field', '__soft_deleted');

        if ($softDeleteWhere !== null && $softDeleteWhere['value'] === 0) {
            /* @phpstan-ignore method.notFound (SoftDeletingScope adds this method) */
            return $query->withoutTrashed();
        }

        if ($softDeleteWhere !== null && $softDeleteWhere['value'] === 1) {
            /* @phpstan-ignore method.notFound (SoftDeletingScope adds this method) */
            return $query->onlyTrashed();
        }

        if (in_array(SoftDeletes::class, class_uses_recursive(get_class($builder->model)), true)
            && config()->boolean('scout.soft_delete')
        ) {
            /* @phpstan-ignore method.notFound (SoftDeletingScope adds this method) */
            return $query->withTrashed();
        }

        return $query;
    }

    /**
     * Pluck and return the primary keys of the given results.
     */
    public function mapIds(mixed $results): Collection
    {
        /** @var array<int, Model&SearchableInterface> $resultModels */
        $resultModels = array_values($results['results']);

        if (count($resultModels) === 0) {
            return collect();
        }

        return collect($resultModels)->pluck($resultModels[0]->getScoutKeyName());
    }

    /**
     * Map the given results to instances of the given model.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param TModel $model
     * @return EloquentCollection<int, TModel>
     */
    public function map(Builder $builder, mixed $results, Model $model): EloquentCollection
    {
        $results = $results['results'];

        if (count($results) === 0) {
            return $model->newCollection();
        }

        /** @var Model&SearchableInterface $model */
        $objectIds = collect($results)
            ->pluck($model->getScoutKeyName())
            ->values()
            ->all();

        /** @var array<int|string> $objectIds */
        $objectIdPositions = array_flip($objectIds);

        $scoutModels = $model->getScoutModelsByIds($builder, $objectIds);

        // Scout keys may be cast differently between results and hydrated models.
        /** @var EloquentCollection<int, TModel> */
        return $scoutModels
            ->filter(fn ($m) => isset($objectIdPositions[$m->getScoutKey()]))
            ->sortBy(fn ($m) => $objectIdPositions[$m->getScoutKey()])
            ->values();
    }

    /**
     * Map the given results to instances of the given model via a lazy collection.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param TModel $model
     * @return LazyCollection<int, TModel>
     */
    public function lazyMap(Builder $builder, mixed $results, Model $model): LazyCollection
    {
        /** @var SearchableInterface&TModel $model */
        $results = $results['results'];

        if (count($results) === 0) {
            return LazyCollection::empty();
        }

        $objectIds = collect($results)
            ->pluck($model->getScoutKeyName())
            ->values()
            ->all();

        /** @var array<int|string> $objectIds */
        $objectIdPositions = array_flip($objectIds);

        $cursor = $model->queryScoutModelsByIds($builder, $objectIds)->cursor();

        return $cursor
            ->filter(fn ($m) => isset($objectIdPositions[$m->getScoutKey()]))
            ->sortBy(fn ($m) => $objectIdPositions[$m->getScoutKey()])
            ->values();
    }

    /**
     * Get the total count from a raw result returned by the engine.
     */
    public function getTotalCount(mixed $results): int
    {
        return $results['total'];
    }

    /**
     * Flush all of the model's records from the engine.
     */
    public function flush(Model $model): void
    {
        // No-op - data lives in the database
    }

    /**
     * Flush the given model without observing an external index operation.
     */
    public function runFlush(Model $model): void
    {
        $this->flush($model);
    }

    /**
     * Create a search index.
     */
    public function createIndex(string $name, array $options = []): mixed
    {
        return null;
    }

    /**
     * Delete a search index.
     */
    public function deleteIndex(string $name): mixed
    {
        return null;
    }
}
