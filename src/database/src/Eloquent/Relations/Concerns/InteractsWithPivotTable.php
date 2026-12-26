<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations\Concerns;

use DateTimeInterface;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;

use function array_combine;
use function array_diff;
use function array_diff_key;
use function array_flip;
use function array_intersect;
use function array_keys;
use function array_merge;
use function array_replace;
use function array_values;
use function count;
use function func_get_args;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_string;
use function strtolower;

/**
 * @template TPivotModel of Pivot = Pivot
 */
trait InteractsWithPivotTable
{
    private const array BUILT_IN_PIVOT_RELATIONS = [BelongsToMany::class, MorphToMany::class];

    /**
     * Whether the related model inherits the default pivot factory.
     */
    private ?bool $defaultPivotFactory = null;

    /**
     * Toggles a model (or models) from the parent.
     *
     * Each existing model is detached, and non existing ones are attached.
     *
     * @return array{attached: list<int|string>, detached: list<mixed>}
     */
    public function toggle(mixed $ids, bool $touch = true): array
    {
        $changes = [
            'attached' => [], 'detached' => [],
        ];

        $records = $this->formatRecordsList($this->parseIds($ids));

        // Next, we will determine which IDs should get removed from the join table by
        // checking which of the given ID/records is in the list of current records
        // and removing all of those rows from this "intermediate" joining table.
        $current = $this->newPivotQuery()->pluck($this->relatedPivotKey)->all();
        $type = $this->getRelatedKeyType($current);
        $current = Model::normalizeKeyValues($current, $type);
        $records = $this->castRecordKeys($records, $type);
        $detach = array_values(array_intersect($current, array_keys($records)));

        if ($detach !== []) {
            $this->detach($detach, false);

            $changes['detached'] = $detach;
        }

        // Finally, for all of the records which were not "detached", we'll attach the
        // records into the intermediate table. Then, we will add those attaches to
        // this change list and get ready to return these results to the callers.
        $attach = array_diff_key($records, array_flip($detach));

        if ($attach !== []) {
            $this->attach($attach, [], false);

            $changes['attached'] = $this->castKeys(array_keys($attach));
        }

        // Once we have finished attaching or detaching the records, we will see if we
        // have done any attaching or detaching, and if we have we will touch these
        // relationships if they are configured to touch on any database updates.
        if ($touch && (count($changes['attached'])
                       || count($changes['detached']))) {
            $this->touchIfTouching();
        }

        return $changes;
    }

    /**
     * Toggle a model (or models) from the parent within a transaction.
     *
     * @return array{attached: list<int|string>, detached: list<mixed>}
     *
     * @throws Throwable
     */
    public function toggleOrFail(mixed $ids, bool $touch = true): array
    {
        return $this->getPivotConnection()->transaction(fn () => $this->toggle($ids, $touch));
    }

    /**
     * Sync the intermediate tables with a list of IDs without detaching.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function syncWithoutDetaching(BaseCollection|Model|array|int|string|null $ids): array
    {
        return $this->sync($ids, false);
    }

    /**
     * Sync the intermediate tables with a list of IDs or collection of models.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync(BaseCollection|Model|array|int|string|null $ids, bool $detaching = true): array
    {
        $changes = [
            'attached' => [], 'detached' => [], 'updated' => [],
        ];

        $records = $this->formatRecordsList($this->parseIds($ids));

        if (empty($records) && ! $detaching) {
            return $changes;
        }

        // First we need to attach any of the associated models that are not currently
        // in this joining table. We'll spin through the given IDs, checking to see
        // if they exist in the array of current ones, and if not we will insert.
        // Unlike Laravel, the keys of ordinary pivots are read without building pivot models.
        // A timestamp key and a custom pivot still go through the model's conversions.
        $current = $this->createsDefaultPivots()
            && ! in_array($this->relatedPivotKey, $this->pivotTimestamps ?? [
                $this->parent->getCreatedAtColumn(), $this->parent->getUpdatedAtColumn(),
            ], true)
            ? $this->newPivotQuery()->pluck($this->relatedPivotKey)->all()
            : $this->getCurrentlyAttachedPivots()
                ->pluck(function (Model $pivot) use ($records): mixed {
                    $value = $pivot->getAttribute($this->relatedPivotKey);
                    $key = $this->getDictionaryKey($value);

                    // The stored text of a date is its key, unless the given keys use the connection's format.
                    // @phpstan-ignore offsetAccess.invalidOffset (a pivot row always has a related key)
                    return $value instanceof DateTimeInterface && ! isset($records[$key])
                        ? $pivot->getAttributes()[$this->relatedPivotKey]
                        : $key;
                })
                ->all();

        $type = $this->getRelatedKeyType($current);
        $current = Model::normalizeKeyValues($current, $type);
        $records = $this->castRecordKeys($records, $type);

        // Next, we will take the differences of the currents and given IDs and detach
        // all of the entities that exist in the "current" array but are not in the
        // array of the new IDs given to the method which will complete the sync.
        if ($detaching) {
            $detach = array_diff($current, array_keys($records));

            if ($detach !== []) {
                $this->detach($detach, false);

                $changes['detached'] = $detach;
            }
        }

        // Now we are finally ready to attach the new records. Note that we'll disable
        // touching until after the entire operation is complete so we don't fire a
        // ton of touch operations until we are totally done syncing the records.
        $changes = array_merge(
            $changes,
            $this->attachNew($records, $current, false)
        );

        // Once we have finished attaching or detaching the records, we will see if we
        // have done any attaching or detaching, and if we have we will touch these
        // relationships if they are configured to touch on any database updates.
        if (count($changes['attached'])
            || count($changes['updated'])
            || count($changes['detached'])) {
            $this->touchIfTouching();
        }

        return $changes;
    }

    /**
     * Sync the intermediate tables with a list of IDs or collection of models within a transaction.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     *
     * @throws Throwable
     */
    public function syncOrFail(BaseCollection|Model|array|int|string|null $ids, bool $detaching = true): array
    {
        return $this->getPivotConnection()->transaction(fn () => $this->sync($ids, $detaching));
    }

    /**
     * Sync the intermediate tables with a list of IDs without detaching within a transaction.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     *
     * @throws Throwable
     */
    public function syncWithoutDetachingOrFail(BaseCollection|Model|array|int|string|null $ids): array
    {
        return $this->syncOrFail($ids, false);
    }

    /**
     * Sync the intermediate tables with a list of IDs or collection of models with the given pivot values.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @param array<array-key, mixed> $values
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function syncWithPivotValues(BaseCollection|Model|array|int|string|null $ids, array $values, bool $detaching = true): array
    {
        return $this->sync((new BaseCollection($this->parseIds($ids)))->mapWithKeys(function ($id) use ($values) {
            // @phpstan-ignore array.invalidKey (a record to sync always has an ID)
            return [$this->getRecordKey($id) => $values];
        }), $detaching);
    }

    /**
     * Sync the intermediate tables with a list of IDs or collection of models with the given pivot values within a transaction.
     *
     * @param null|array<array-key, mixed>|BaseCollection<array-key, mixed>|int|Model|string $ids
     * @param array<array-key, mixed> $values
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     *
     * @throws Throwable
     */
    public function syncWithPivotValuesOrFail(BaseCollection|Model|array|int|string|null $ids, array $values, bool $detaching = true): array
    {
        return $this->getPivotConnection()->transaction(fn () => $this->syncWithPivotValues($ids, $values, $detaching));
    }

    /**
     * Format the sync / toggle record list so that it is keyed by ID.
     *
     * @param array<array-key, mixed> $records
     * @return array<int|string, array<array-key, mixed>>
     */
    protected function formatRecordsList(array $records): array
    {
        $list = [];

        // Avoid a callback and a temporary array per ID.
        foreach ($records as $id => $attributes) {
            if (! is_array($attributes)) {
                [$id, $attributes] = [$attributes, []];
            }

            // @phpstan-ignore offsetAccess.invalidOffset (a record to sync always has an ID)
            $list[is_int($id) || is_string($id) ? $id : $this->getRecordKey($id)] = $attributes;
        }

        return $list;
    }

    /**
     * Get the key of a sync / toggle record for the given ID.
     *
     * @throws InvalidArgumentException
     */
    private function getRecordKey(mixed $id): int|string|null
    {
        // The attached keys can hold the same date as other text, so its link would be replaced.
        if ($id instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Dates cannot be synced or toggled. Pass the keys as DB::table() returns them instead.');
        }

        return $this->getDictionaryKey($id);
    }

    /**
     * Get the type of the related key, which the stored keys show when the related model doesn't settle it.
     *
     * @param array<int, mixed> $current
     */
    private function getRelatedKeyType(array $current): string
    {
        return $this->related->getColumnKeyType($this->relatedKey) ?? (is_int($current[0] ?? null) ? 'int' : 'string');
    }

    /**
     * Combine records whose IDs name the same integer key, such as 1 and "01".
     *
     * @param array<int|string, array<array-key, mixed>> $records
     * @return array<int|string, array<array-key, mixed>>
     */
    private function castRecordKeys(array $records, string $type): array
    {
        return $type === 'string'
            ? $records
            : array_combine(Model::normalizeKeyValues(array_keys($records), $type), $records);
    }

    /**
     * Attach all of the records that aren't in the given current records.
     *
     * @param array<int|string, array<array-key, mixed>> $records
     * @param array<int, mixed> $current
     * @return array{attached: list<mixed>, updated: list<mixed>}
     */
    protected function attachNew(array $records, array $current, bool $touch = true): array
    {
        $changes = ['attached' => [], 'updated' => []];

        $existing = [];

        foreach ($current as $key) {
            // PHP turns the array key "12" into an integer, so keep the attached value for updates.
            if ((is_int($key) || is_string($key)) && isset($records[$key])) {
                $existing[$key] = $key;
            }
        }

        foreach ($records as $id => $attributes) {
            // If the ID is not in the list of existing pivot IDs, we will insert a new pivot
            // record, otherwise, we will just update this existing record on this joining
            // table, so that the developers will easily update these records pain free.
            if (! isset($existing[$id])) {
                $this->attach($id, $attributes, $touch);

                $changes['attached'][] = $this->castKey($id);
            }

            // Now we'll try to update an existing pivot record with the attributes that were
            // given to the method. If the model is actually updated we will add it to the
            // list of updated pivot records so we return them back out to the consumer.
            elseif (count($attributes) > 0
                && $this->updateExistingPivot($existing[$id], $attributes, $touch)) {
                $changes['updated'][] = $this->castKey($id);
            }
        }

        return $changes;
    }

    /**
     * Update an existing pivot record on the table.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function updateExistingPivot(mixed $id, array $attributes, bool $touch = true): int
    {
        if ($this->using) {
            return $this->updateExistingPivotUsingCustomClass($id, $attributes, $touch);
        }

        if ($this->getPivotUpdatedAtColumn() !== null) {
            $attributes = $this->addTimestampsToAttachment($attributes, true);
        }

        $updated = $this->newPivotStatementForId($id)->update(
            $this->castAttributes($attributes)
        );

        if ($touch) {
            $this->touchIfTouching();
        }

        return $updated;
    }

    /**
     * Update an existing pivot record on the table within a transaction.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @throws Throwable
     */
    public function updateExistingPivotOrFail(mixed $id, array $attributes, bool $touch = true): int
    {
        return $this->getPivotConnection()->transaction(fn () => $this->updateExistingPivot($id, $attributes, $touch));
    }

    /**
     * Update an existing pivot record on the table via a custom class.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function updateExistingPivotUsingCustomClass(mixed $id, array $attributes, bool $touch): int
    {
        $pivot = $this->getCurrentlyAttachedPivotsForIds($id)->first();

        $updated = $pivot ? $pivot->forceFill($attributes)->isDirty() : false;

        if ($updated) {
            $pivot->save();
        }

        if ($touch) {
            $this->touchIfTouching();
        }

        return (int) $updated;
    }

    /**
     * Attach a model to the parent.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function attach(mixed $ids, array $attributes = [], bool $touch = true): void
    {
        if ($this->using) {
            $this->attachUsingCustomClass($ids, $attributes);
        } else {
            // Here we will insert the attachment records into the pivot table. Once we have
            // inserted the records, we will touch the relationships if necessary and the
            // function will return. We can parse the IDs before inserting the records.
            $this->newPivotStatement()->insert($this->formatAttachRecords(
                $this->parseIds($ids),
                $attributes
            ));
        }

        if ($touch) {
            $this->touchIfTouching();
        }
    }

    /**
     * Attach a model to the parent within a transaction.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @throws Throwable
     */
    public function attachOrFail(mixed $ids, array $attributes = [], bool $touch = true): void
    {
        $this->getPivotConnection()->transaction(fn () => $this->attach($ids, $attributes, $touch));
    }

    /**
     * Attach a model to the parent using a custom class.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function attachUsingCustomClass(mixed $ids, array $attributes): void
    {
        $records = $this->formatAttachRecords(
            $this->parseIds($ids),
            $attributes
        );

        foreach ($records as $record) {
            $this->newPivot($record, false)->save();
        }
    }

    /**
     * Create an array of records to insert into the pivot table.
     *
     * @param array<array-key, mixed> $ids
     * @param array<array-key, mixed> $attributes
     * @return list<array<array-key, mixed>>
     */
    protected function formatAttachRecords(array $ids, array $attributes): array
    {
        $records = [];

        $hasTimestamps = $this->getPivotCreatedAtColumn() !== null || $this->getPivotUpdatedAtColumn() !== null;

        // To create the attachment records, we will simply spin through the IDs given
        // and create a new record to insert for each ID. Each ID may actually be a
        // key in the array, with extra attributes to be placed in other columns.
        foreach ($ids as $key => $value) {
            $records[] = $this->formatAttachRecord(
                $key,
                $value,
                $attributes,
                $hasTimestamps
            );
        }

        return $records;
    }

    /**
     * Create a full attachment record payload.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function formatAttachRecord(int|string $key, mixed $value, array $attributes, bool $hasTimestamps): array
    {
        [$id, $attributes] = $this->extractAttachIdAndAttributes($key, $value, $attributes);

        return array_replace(
            $this->baseAttachRecord($id, $hasTimestamps),
            $this->castAttributes($attributes)
        );
    }

    /**
     * Get the attach record ID and extra attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @return array{mixed, array<array-key, mixed>}
     */
    protected function extractAttachIdAndAttributes(mixed $key, mixed $value, array $attributes): array
    {
        return is_array($value)
            ? [$key, array_replace($value, $attributes)]
            : [$value, $attributes];
    }

    /**
     * Create a new pivot attachment record.
     *
     * @return array<array-key, mixed>
     */
    protected function baseAttachRecord(mixed $id, bool $timed): array
    {
        $record[$this->relatedPivotKey] = $id instanceof DateTimeInterface ? $this->related->ensureDateKeyIsExact($id) : $id;

        $record[$this->foreignPivotKey] = $this->parent->{$this->parentKey};

        // If the record needs to have creation and update timestamps, we will make
        // them by calling the parent model's "freshTimestamp" method which will
        // provide us with a fresh timestamp in this model's preferred format.
        if ($timed) {
            $record = $this->addTimestampsToAttachment($record);
        }

        foreach ($this->pivotValues as $column => $value) {
            $record[$column] = $value;
        }

        return $record;
    }

    /**
     * Set the creation and update timestamps on an attach record.
     *
     * @param array<array-key, mixed> $record
     * @return array<array-key, mixed>
     */
    protected function addTimestampsToAttachment(array $record, bool $exists = false): array
    {
        $fresh = $this->parent->freshTimestamp();

        if ($this->using) {
            $pivotModel = new $this->using;

            $fresh = $pivotModel->fromDateTime($fresh);
        }

        if (! $exists && ($createdAt = $this->getPivotCreatedAtColumn()) !== null) {
            $record[$createdAt] = $fresh;
        }

        if (($updatedAt = $this->getPivotUpdatedAtColumn()) !== null) {
            $record[$updatedAt] = $fresh;
        }

        return $record;
    }

    /**
     * Determine whether the given column is defined as a pivot column.
     */
    public function hasPivotColumn(?string $column): bool
    {
        return in_array($column, $this->pivotColumns, true);
    }

    /**
     * Detach models from the relationship.
     */
    public function detach(mixed $ids = null, bool $touch = true): int
    {
        if ($this->using) {
            $results = $this->detachUsingCustomClass($ids);
        } else {
            $query = $this->newPivotQuery();

            // If associated IDs were passed to the method we will only delete those
            // associations, otherwise all of the association ties will be broken.
            // We'll return the numbers of affected rows when we do the deletes.
            if (! is_null($ids)) {
                $ids = $this->related->prepareKeysForQuery($this->relatedKey, $this->parseIds($ids));

                if (empty($ids)) {
                    return 0;
                }

                $query->whereIn($this->getQualifiedRelatedPivotKeyName(), $ids);
            }

            // Once we have all of the conditions set on the statement, we are ready
            // to run the delete on the pivot table. Then, if the touch parameter
            // is true, we will go ahead and touch all related models to sync.
            $results = $query->delete();
        }

        if ($touch) {
            $this->touchIfTouching();
        }

        return $results;
    }

    /**
     * Detach models from the relationship within a transaction.
     *
     * @throws Throwable
     */
    public function detachOrFail(mixed $ids = null, bool $touch = true): int
    {
        return $this->getPivotConnection()->transaction(fn () => $this->detach($ids, $touch));
    }

    /**
     * Detach models from the relationship using a custom class.
     */
    protected function detachUsingCustomClass(mixed $ids): int
    {
        return $this->getCurrentlyAttachedPivotsForIds($ids)
            ->reduce(fn (int $carry, Model $record): int => $carry + $record->delete(), 0);
    }

    /**
     * Determine whether the relation creates pivots of the framework's own class with the framework's own methods.
     */
    private function createsDefaultPivots(): bool
    {
        // Custom relations can override pivot queries or hydration. BelongsToMany also
        // lets the related model construct its own pivot without an explicit using().
        return $this->using === null
            && $this->canReadPivotKeysDirectly()
            && ($this instanceof MorphToMany || $this->relatedUsesDefaultPivotFactory());
    }

    /**
     * Determine whether the related model leaves pivot construction to the framework.
     */
    private function relatedUsesDefaultPivotFactory(): bool
    {
        return $this->defaultPivotFactory ??= (new ReflectionMethod($this->related, 'newPivot'))->class === Model::class;
    }

    /**
     * Determine whether the relation builds the pivot of a row with the framework's own factory methods.
     */
    private function buildsPivotsWithDefaultFactories(): bool
    {
        if (in_array(static::class, self::BUILT_IN_PIVOT_RELATIONS, true)) {
            return true;
        }

        // A custom relation that reads pivot keys directly can still build its own pivots.
        return (new ReflectionMethod($this, 'newExistingPivot'))->class === BelongsToMany::class
            && in_array((new ReflectionMethod($this, 'newPivot'))->class, self::BUILT_IN_PIVOT_RELATIONS, true);
    }

    /**
     * Determine whether the relation can read pivot keys without custom hydration.
     */
    protected function canReadPivotKeysDirectly(): bool
    {
        return in_array(static::class, self::BUILT_IN_PIVOT_RELATIONS, true);
    }

    /**
     * Get the pivot models that are currently attached.
     *
     * @return BaseCollection<int, TPivotModel>
     */
    protected function getCurrentlyAttachedPivots(): BaseCollection
    {
        return $this->getCurrentlyAttachedPivotsForIds();
    }

    /**
     * Get the pivot models that are currently attached, filtered by related model keys.
     *
     * @return BaseCollection<int, TPivotModel>
     */
    protected function getCurrentlyAttachedPivotsForIds(mixed $ids = null): BaseCollection
    {
        return $this->newPivotQuery()
            ->when(! is_null($ids), fn ($query) => $query->whereIn(
                $this->getQualifiedRelatedPivotKeyName(),
                $this->related->prepareKeysForQuery($this->relatedKey, $this->parseIds($ids))
            ))
            ->get()
            ->map(fn ($record) => $this->newExistingPivot((array) $record));
    }

    /**
     * Create a new pivot model instance.
     *
     * @param array<array-key, mixed> $attributes
     * @return TPivotModel
     */
    public function newPivot(array $attributes = [], bool $exists = false): Model
    {
        if ($this->pivotValues !== []) {
            $attributes = array_replace($this->pivotValues, $attributes);
        }

        // A custom factory owns the timestamp columns of the pivot it builds.
        /** @var TPivotModel $pivot */
        $pivot = $this->using === null && $this->pivotTimestamps !== null && $this->relatedUsesDefaultPivotFactory()
            ? Pivot::createPivot($this->parent, $attributes, $this->table, $exists, $this->pivotTimestamps, raw: $exists)
            : $this->related->newPivot($this->parent, $attributes, $this->table, $exists, $this->using);

        $pivot = $pivot
            ->setConnection($this->getPivotConnection()->getWritableName())
            ->setPivotKeys($this->foreignPivotKey, $this->relatedPivotKey)
            ->setRelatedModel($this->related);

        if (($groups = $this->pivotConstraintGroups()) !== []) {
            $pivot->setPivotConstraints($groups);
        }

        return $pivot;
    }

    /**
     * Create a new existing pivot model instance.
     *
     * @param array<array-key, mixed> $attributes
     * @return TPivotModel
     */
    public function newExistingPivot(array $attributes = []): Model
    {
        return $this->newPivot($attributes, true);
    }

    /**
     * Get a new plain query builder for the pivot table.
     */
    public function newPivotStatement(): QueryBuilder
    {
        return $this->getPivotConnection()->table($this->table);
    }

    /**
     * Get the connection that owns the pivot table.
     */
    protected function getPivotConnection(): ConnectionInterface
    {
        return $this->query->getQuery()->getConnection();
    }

    /**
     * Get a new pivot statement for a given "other" ID.
     */
    public function newPivotStatementForId(mixed $id): QueryBuilder
    {
        return $this->newPivotQuery()->whereIn(
            $this->getQualifiedRelatedPivotKeyName(),
            $this->related->prepareKeysForQuery($this->relatedKey, $this->parseIds($id))
        );
    }

    /**
     * Create a new query builder for the pivot table.
     */
    public function newPivotQuery(): QueryBuilder
    {
        $query = $this->newPivotStatement();

        foreach ($this->pivotConstraintGroups() as $group) {
            $query->where(static function (QueryBuilder $query) use ($group): void {
                foreach ($group as [$method, $arguments]) {
                    $query->{$method}(...$arguments);
                }
            });
        }

        $this->addKeyConstraint(
            $query,
            $this->getQualifiedForeignPivotKeyName(),
            $this->prepareOwnerKey($this->parent, $this->parentKey, $this->parent->{$this->parentKey})
        );

        return $query;
    }

    /**
     * Return the independent pivot predicate groups applied to pivot queries and hydrated pivots.
     *
     * @return list<list<array{string, array<int, mixed>}>>
     */
    protected function pivotConstraintGroups(): array
    {
        return $this->pivotConstraints === [] ? [] : [$this->pivotConstraints];
    }

    /**
     * Set the columns on the pivot table to retrieve.
     *
     * @return $this
     */
    public function withPivot(mixed $columns): static
    {
        $this->pivotColumns = array_merge(
            $this->pivotColumns,
            is_array($columns) ? $columns : func_get_args()
        );

        return $this;
    }

    /**
     * Get all of the IDs from the given mixed value.
     *
     * @return array<array-key, mixed>
     */
    protected function parseIds(mixed $value): array
    {
        if ($value instanceof Model) {
            return [$value->{$this->relatedKey}];
        }

        if ($value instanceof EloquentCollection) {
            return $value->pluck($this->relatedKey)->all();
        }

        if ($value instanceof BaseCollection || is_array($value)) {
            return (new BaseCollection($value))
                ->map(fn ($item) => $item instanceof Model ? $item->{$this->relatedKey} : $item)
                ->all();
        }

        // Unlike Laravel, a single enum or date stays one ID instead of becoming an array of its properties.
        return Arr::wrap($value);
    }

    /**
     * Get the ID from the given mixed value.
     */
    protected function parseId(mixed $value): mixed
    {
        return $value instanceof Model ? $value->{$this->relatedKey} : $value;
    }

    /**
     * Cast the given keys to the type of the related key, when it's known.
     *
     * @param array<int, mixed> $keys
     * @return ($keys is list ? list<mixed> : array<int, mixed>)
     */
    protected function castKeys(array $keys): array
    {
        return Model::normalizeKeyValues($keys, $this->related->getColumnKeyType($this->relatedKey));
    }

    /**
     * Cast the given key to convert to primary key type.
     */
    protected function castKey(mixed $key): mixed
    {
        // Unlike Laravel, the primary key's type isn't assumed for another related column.
        return Model::normalizeKeyValue($key, $this->related->getColumnKeyType($this->relatedKey));
    }

    /**
     * Cast the given pivot attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function castAttributes(array $attributes): array
    {
        return $this->using
            ? $this->newPivot()->forceFill($attributes)->getAttributes()
            : $attributes;
    }

    /**
     * Converts a given value to a given type value.
     */
    protected function getTypeSwapValue(string $type, mixed $value): mixed
    {
        return match (strtolower($type)) {
            'int', 'integer' => (int) $value,
            'real', 'float', 'double' => (float) $value,
            'string' => (string) $value,
            default => $value,
        };
    }
}
