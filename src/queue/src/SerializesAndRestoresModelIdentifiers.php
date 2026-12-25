<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\AsPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use LogicException;

use function count;
use function is_a;
use function is_array;
use function is_null;
use function sprintf;

trait SerializesAndRestoresModelIdentifiers
{
    /**
     * Get the property value prepared for serialization.
     */
    protected function getSerializedPropertyValue(mixed $value, bool $withRelations = true): mixed
    {
        // Laravel checks the generic queue contract here, but this trait's
        // restoration path can only reconstruct Eloquent collections.
        if ($value instanceof EloquentCollection) {
            return (new ModelIdentifier(
                $value->getQueueableClass(),
                $value->getQueueableIds(),
                $withRelations ? $value->getQueueableRelations() : [],
                $value->getQueueableConnection()
            ))->useCollectionClass(
                ($collectionClass = $value::class) !== EloquentCollection::class
                    ? $collectionClass
                    : null
            );
        }

        // Laravel checks the generic queue contract here, but ModelIdentifier
        // restoration requires the Eloquent Model API.
        if ($value instanceof Model) {
            $queueableId = $value->getQueueableId();

            if ($queueableId === null) {
                throw new LogicException(sprintf(
                    'Model [%s] has no queueable ID.',
                    $value::class
                ));
            }

            return new ModelIdentifier(
                $value::class,
                $queueableId,
                $withRelations ? $value->getQueueableRelations() : [],
                $value->getQueueableConnection()
            );
        }

        return $value;
    }

    /**
     * Get the restored property value after deserialization.
     */
    protected function getRestoredPropertyValue(mixed $value): mixed
    {
        if (! $value instanceof ModelIdentifier) {
            return $value;
        }

        return is_array($value->id)
            ? $this->restoreCollection($value)
            : $this->restoreModel($value);
    }

    /**
     * Restore a queueable collection instance.
     *
     * @return EloquentCollection<*, *>
     */
    protected function restoreCollection(ModelIdentifier $value): EloquentCollection
    {
        /** @var null|class-string<Model> $class */
        $class = $value->getClass();

        if (! $class || count($value->id) === 0) {
            return ! is_null($value->collectionClass ?? null)
                ? new $value->collectionClass([])
                : new EloquentCollection;
        }

        $model = (new $class)->setConnection($value->connection);

        $collection = $this->getQueryForModelRestoration($model, $value->id)
            ->useWritePdo()
            ->get();

        // The queued collection can differ from the model's default, and its constructor may require an array.
        $collectionClass = $value->collectionClass ?? $collection::class;

        if (is_a($class, Pivot::class, true)
            || isset(class_uses_recursive($class)[AsPivot::class])
        ) {
            if ($collectionClass !== $collection::class) {
                $collection = new $collectionClass($collection->all());
            }

            return $collection->loadMissing($value->relations ?? []);
        }

        $collection = $collection->keyBy->getQueueableId();
        $models = [];

        foreach ($value->id as $key => $id) {
            if (($restored = $collection[$id] ?? null) !== null) {
                $models[$key] = $restored;
            }
        }

        return (new $collectionClass($models))->loadMissing($value->relations ?? []);
    }

    /**
     * Restore the model from the model identifier instance.
     */
    public function restoreModel(ModelIdentifier $value): Model
    {
        /** @var Model $model */
        $model = (new ($value->getClass()))->setConnection($value->connection);

        return $this->getQueryForModelRestoration($model, $value->id)
            ->useWritePdo()
            ->firstOrFail()
            ->loadMissing($value->relations ?? []);
    }

    /**
     * Get the query for model restoration.
     *
     * @template TModel of Model
     *
     * @param TModel $model
     * @param array<array-key, mixed>|int|string $ids
     * @return Builder<TModel>
     */
    protected function getQueryForModelRestoration(Model $model, array|int|string $ids): Builder
    {
        return $model->newQueryForRestoration($ids);
    }
}
