<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\AsPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Support\Collection as SupportCollection;
use LogicException;

use function count;
use function get_class;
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
                ($collectionClass = get_class($value)) !== EloquentCollection::class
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
                    get_class($value)
                ));
            }

            return new ModelIdentifier(
                get_class($value),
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
     * @return EloquentCollection<array-key, Model>
     */
    protected function restoreCollection(ModelIdentifier $value): EloquentCollection
    {
        $class = $value->getClass();

        if (! $class || count($value->id) === 0) {
            return ! is_null($value->collectionClass ?? null)
                ? new $value->collectionClass
                : new EloquentCollection;
        }

        /** @var Model $model */
        $model = (new $class)->setConnection($value->connection);

        $collection = $this->getQueryForModelRestoration($model, $value->id)
            ->useWritePdo()
            ->get();

        if (is_a($class, Pivot::class, true)
            || isset(class_uses_recursive($class)[AsPivot::class])
        ) {
            return $collection->loadMissing($value->relations ?? []);
        }

        $collection = $collection->keyBy->getQueueableId();

        /** @var class-string<EloquentCollection<int, Model>> $collectionClass */
        $collectionClass = get_class($collection);

        /** @var EloquentCollection<int, Model> $restoredCollection */
        $restoredCollection = new $collectionClass(
            (new SupportCollection($value->id))
                ->map(fn (mixed $id): ?Model => $collection[$id] ?? null)
                ->filter()
        );

        return $restoredCollection->loadMissing($value->relations ?? []);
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
     * @param array<int, mixed>|int|string $ids
     * @return Builder<TModel>
     */
    protected function getQueryForModelRestoration(Model $model, array|int|string $ids): Builder
    {
        return $model->newQueryForRestoration($ids);
    }
}
