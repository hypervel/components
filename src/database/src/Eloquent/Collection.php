<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Contracts\Queue\QueueableCollection;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Enumerable;
use LogicException;
use Override;
use ReflectionMethod;
use Stringable;
use UnitEnum;

use function array_diff_key;
use function array_flip;
use function array_intersect;
use function array_keys;
use function array_last;
use function array_map;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function in_array;
use function is_array;
use function is_callable;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function is_subclass_of;
use function key;
use function method_exists;
use function reset;
use function sprintf;
use function str_contains;

/**
 * @template TKey of array-key
 * @template TModel of Model
 *
 * @extends BaseCollection<TKey, TModel>
 */
class Collection extends BaseCollection implements QueueableCollection
{
    use InteractsWithDictionary;

    /**
     * Whether each collection class inherits the methods its conversions do without when they convert the models together.
     *
     * @var array<class-string<self<*, *>>, bool>
     */
    protected static array $defaultSerialization = [];

    /**
     * Find a model in the collection by key.
     *
     * @template TFindDefault
     *
     * @param TFindDefault $default
     * @return ($key is Model ? TFindDefault|TModel : ($key is (array<mixed>|Arrayable<array<array-key, mixed>>) ? static : TFindDefault|TModel))
     */
    public function find(mixed $key, mixed $default = null): mixed
    {
        $key = $this->normalizeFindKeys($key);

        if (is_array($key)) {
            $indexes = [];

            return $this->filter(function ($model) use ($key, &$indexes) {
                $type = $model->getKeyType();
                $modelKey = $this->identifyKey($model->getKey(), $type);

                // Models of different classes, such as polymorphic targets, can read the same key differently.
                $indexes[$type] ??= $this->indexKeys($key, $type);

                return $modelKey !== null && isset($indexes[$type][$modelKey]);
            });
        }

        if ($key === null) {
            return value($default);
        }

        return $this->findByKey($key) ?? value($default);
    }

    /**
     * Find the first model matching a single key.
     *
     * @return null|TModel
     */
    private function findByKey(mixed $key): ?Model
    {
        $type = $requested = null;

        foreach ($this->items as $model) {
            if ($type !== $model->getKeyType()) {
                $type = $model->getKeyType();
                $requested = $this->identifyKey($key, $type);
            }

            if ($requested !== null && $this->identifyKey($model->getKey(), $type) === $requested) {
                return $model;
            }
        }

        return null;
    }

    /**
     * Index the given keys the way models with the given key type identify themselves.
     *
     * @param array<array-key, mixed> $keys
     * @return array<array-key, true>
     */
    private function indexKeys(array $keys, string $type): array
    {
        $index = [];

        foreach ($keys as $key) {
            if (($key = $this->identifyKey($key, $type)) !== null) {
                $index[$key] = true;
            }
        }

        return $index;
    }

    /**
     * Get the value that identifies a model with the given key type.
     */
    private function identifyKey(mixed $key, string $type): int|string|null
    {
        return ($type === 'string' ? is_string($key) : is_int($key))
            ? $key
            : Model::normalizeKeyValue($this->getDictionaryKey($key), $type);
    }

    /**
     * Find a model in the collection by key or throw an exception.
     *
     * @return ($key is Model ? TModel : ($key is (array<mixed>|Arrayable<array<array-key, mixed>>) ? static : TModel))
     *
     * @throws ModelNotFoundException
     */
    public function findOrFail(mixed $key): Model|static
    {
        $key = $this->normalizeFindKeys($key);
        $result = $this->find($key);

        if ($result instanceof self) {
            if (($missing = $result->missingKeys($key)) === []) {
                return $result;
            }
        } elseif ($result !== null) {
            return $result;
        }

        $exception = new ModelNotFoundException;

        if (! $model = head($this->items)) {
            throw $exception;
        }

        $exception->setModel($model::class, $missing ?? $key);

        throw $exception;
    }

    /**
     * Get the requested keys that a lookup returning these models didn't find.
     *
     * @internal
     *
     * @param array<array-key, mixed> $requested
     * @return array<array-key, mixed>
     */
    public function missingKeys(array $requested, bool $forDatabase = false): array
    {
        if (($model = $this->first()) === null) {
            return $requested;
        }

        $found = $missing = [];

        // Rows selected without their key can only be counted.
        if (isset($model[$model->getKeyName()])) {
            foreach ($this->items as $item) {
                $type = $item->getKeyType();
                $identifier = $this->identifyKey($forDatabase ? $item->getKeyForDatabase() : $item->getKey(), $type);

                if ($identifier !== null) {
                    $found[$type][$identifier] = true;
                }
            }
        }

        foreach ($requested as $index => $key) {
            foreach ($found as $type => $identifiers) {
                $identifier = $this->identifyKey($key, $type);

                if ($identifier !== null && isset($identifiers[$identifier])) {
                    continue 2;
                }
            }

            $missing[$index] = $key;
        }

        // A database can match text regardless of case, so there it is enough to find as many distinct keys.
        if ($forDatabase && $missing !== [] && ! in_array(null, $requested, true)) {
            $type = $model->getKeyType();
            $distinct = array_unique(array_map(fn (mixed $key): int|string|null => $this->identifyKey($key, $type), $requested));

            if (count($distinct) === count($found[$type] ?? $this->items)) {
                return [];
            }
        }

        return $missing;
    }

    /**
     * Compare identifiers without serializing model collections to attribute arrays.
     */
    private function normalizeFindKeys(mixed $key): mixed
    {
        if (! is_object($key) && ! is_array($key)) {
            return $key;
        }

        $key = match (true) {
            $key instanceof Model => $key->getKey(),
            $key instanceof Enumerable => $key->all(),
            $key instanceof Arrayable => $key->toArray(),
            default => $key,
        };

        return is_array($key)
            ? array_map(static fn ($id) => Model::normalizeKeyValue($id instanceof Model ? $id->getKey() : $id), $key)
            : Model::normalizeKeyValue($key);
    }

    /**
     * Load a set of relationships onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array|(callable(Relation<*, *, *>): mixed)|string>|string  $relations
     * @phpstan-param  eager-loads<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function load(array|string $relations): static
    {
        if ($this->isNotEmpty()) {
            $query = $this->first()->newQueryWithoutRelationships()->with(Builder::eagerLoadArguments(func_get_args()));

            $this->items = $query->eagerLoadRelations($this->items);
        }

        return $this;
    }

    /**
     * Load a set of aggregations over relationship's column onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     *
     * @throws MissingAttributeException
     */
    public function loadAggregate(array|string $relations, Expression|string $column, ?string $function = null): static
    {
        if ($this->isEmpty()) {
            return $this;
        }

        $modelKeys = [];

        foreach ($this->items as $collectionKey => $item) {
            $key = $item->getKeyForDatabase();

            if ($key === null) {
                throw new MissingAttributeException($item, $item->getKeyName());
            }

            $modelKeys[$collectionKey] = $key;
        }

        $model = $this->first();
        $keyName = $model->getKeyName();

        $models = $model->newModelQuery()
            ->whereKey(array_values($modelKeys))
            ->select($keyName)
            ->withAggregate($relations, $column, $function)
            ->get();

        if ($models->isEmpty()) {
            return $this;
        }

        $attributes = array_keys(Arr::except(
            $models->first()->getAttributes(),
            $keyName
        ));

        $modelsByKey = $this->getDictionary($models);

        $this->each(function ($item, $collectionKey) use ($modelsByKey, $attributes, $modelKeys) {
            $key = $modelKeys[$collectionKey];
            // @phpstan-ignore offsetAccess.invalidOffset (the model keys were checked above)
            $aggregateModel = $modelsByKey[$this->getDictionaryKey($key instanceof BinaryParameter ? $item->getKey() : $key)] ?? null;

            if ($aggregateModel === null) {
                return;
            }

            $extraAttributes = Arr::only($aggregateModel->getAttributes(), $attributes);

            $item->forceFill($extraAttributes)
                ->syncOriginalAttributes($attributes)
                ->mergeCasts($aggregateModel->getCasts());
        });

        return $this;
    }

    /**
     * Load a set of relationship counts onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadCount(array|string $relations): static
    {
        return $this->loadAggregate(Builder::eagerLoadArguments(func_get_args()), '*', 'count');
    }

    /**
     * Load a set of relationship's max column values onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadMax(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'max');
    }

    /**
     * Load a set of relationship's min column values onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadMin(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'min');
    }

    /**
     * Load a set of relationship's column summations onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadSum(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'sum');
    }

    /**
     * Load a set of relationship's average column values onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadAvg(array|string $relations, Expression|string $column): static
    {
        return $this->loadAggregate($relations, $column, 'avg');
    }

    /**
     * Load a set of related existences onto the collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string  $relations
     * @phpstan-param  relation-aggregates<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadExists(array|string $relations): static
    {
        return $this->loadAggregate($relations, '*', 'exists');
    }

    /**
     * Load a set of relationships onto the collection if they are not already eager loaded.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array|(callable(Relation<*, *, *>): mixed)|string>|string  $relations
     * @phpstan-param  eager-loads<TModel, TRelations>|string  $relations
     * @return $this
     */
    public function loadMissing(array|string $relations): static
    {
        if (is_string($relations)) {
            $relations = Builder::eagerLoadArguments(func_get_args());
        }

        if ($this->isNotEmpty() && $relations !== []) {
            $query = $this->first()->newQueryWithoutRelationships()->with($relations);

            foreach ($query->getEagerLoads() as $key => $value) {
                $key = (string) $key;
                $segments = explode('.', explode(':', $key)[0]);

                if (str_contains($key, ':')) {
                    $segments[count($segments) - 1] .= ':' . explode(':', $key)[1];
                }

                $path = [];

                foreach ($segments as $segment) {
                    $path[] = [$segment => $segment];
                }

                if (is_callable($value)) {
                    $path[count($segments) - 1][array_last($segments)] = $value;
                }

                $this->loadMissingRelation($this, $path);
            }
        }

        return $this;
    }

    /**
     * Load a relationship path for models of the given type if it is not already eager loaded.
     *
     * @param non-empty-array<int, array{string, class-string}> $tuples
     */
    public function loadMissingRelationshipChain(array $tuples): void
    {
        [$relation, $class] = array_shift($tuples);

        $this->filter(function (mixed $model) use ($relation, $class): bool {
            // The collection may contain nulls at runtime.
            return ! is_null($model)
                && $model::class === $class
                && ! $model->relationLoaded($relation);
        })->load($relation);

        if (empty($tuples)) {
            return;
        }

        $models = $this->pluck($relation)->whereNotNull();

        if ($models->first() instanceof BaseCollection) {
            $models = $models->collapse();
        }

        (new static($models))->loadMissingRelationshipChain($tuples);
    }

    /**
     * Load a relationship path if it is not already eager loaded.
     *
     * @param Collection<int, TModel> $models
     * @param non-empty-array<int, array<array-key, callable|string>> $path
     */
    protected function loadMissingRelation(self $models, array $path): void
    {
        $relation = array_shift($path);

        $name = explode(':', (string) key($relation))[0];

        if (is_string(reset($relation))) {
            $relation = reset($relation);
        }

        // The collection may contain nulls at runtime.
        $models->filter(fn ($model) => ! is_null($model) && ! $model->relationLoaded($name))->load($relation);

        if (empty($path)) {
            return;
        }

        $models = $models->pluck($name)->filter();

        if ($models->first() instanceof BaseCollection) {
            $models = $models->collapse();
        }

        $models->groupBy(fn (Model $model): string => $model::class)->each(
            function (BaseCollection $models) use ($path): void {
                $this->loadMissingRelation(new static($models), $path);
            }
        );
    }

    /**
     * Load a set of relationships onto the mixed relationship collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array<array-key, array|(callable(Relation<*, *, *>): mixed)|string>|string>  $relations
     * @phpstan-param  morph-eager-loads<TRelations>  $relations
     * @return $this
     */
    public function loadMorph(string $relation, array $relations): static
    {
        $this->pluck($relation)
            ->filter()
            ->groupBy(fn ($model): string => $model::class)
            ->each(fn ($models, $className) => static::make($models)->load(
                $relations[$className] ?? $relations[$models->first()->getMorphClass()] ?? []
            ));

        return $this;
    }

    /**
     * Load a set of relationship counts onto the mixed relationship collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param  array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string>  $relations
     * @phpstan-param  morph-aggregates<TRelations>  $relations
     * @return $this
     */
    public function loadMorphCount(string $relation, array $relations): static
    {
        $this->pluck($relation)
            ->filter()
            ->groupBy(fn ($model): string => $model::class)
            ->each(fn ($models, $className) => static::make($models)->loadCount(
                $relations[$className] ?? $relations[$models->first()->getMorphClass()] ?? []
            ));

        return $this;
    }

    /**
     * Determine if a key exists in the collection.
     *
     * @param (callable(TModel, TKey): bool)|int|string|Stringable|TModel|UnitEnum $key
     * @param mixed $operator
     * @param mixed $value
     */
    #[Override]
    public function contains($key, $operator = null, $value = null): bool
    {
        if (func_num_args() > 1 || $this->useAsCallable($key)) {
            return parent::contains(...func_get_args());
        }

        if ($key instanceof Model) {
            return parent::contains(fn ($model) => $model === $key || $model->is($key));
        }

        return $this->findByKey(Model::normalizeKeyValue($key)) !== null;
    }

    /**
     * Determine if a key does not exist in the collection.
     *
     * @param (callable(TModel, TKey): bool)|int|string|Stringable|TModel|UnitEnum $key
     * @param mixed $operator
     * @param mixed $value
     */
    #[Override]
    public function doesntContain($key, $operator = null, $value = null): bool
    {
        return ! $this->contains(...func_get_args());
    }

    /**
     * Get the array of primary keys.
     *
     * @return array<array-key, null|array-key>
     */
    public function modelKeys(): array
    {
        return array_map(fn ($model) => $model->getKey(), $this->items);
    }

    /**
     * Merge the collection with the given items.
     *
     * @param iterable<array-key, TModel> $items
     * @return static<int, TModel>
     */
    #[Override]
    public function merge($items): static
    {
        $dictionary = $this->getDictionary();

        foreach ($items as $item) {
            $key = $this->getDictionaryKey($item->getKey());

            if ($key !== null) {
                $dictionary[$key] = $item;
            } elseif (! $item->hasPrimaryKey()) {
                // Match getDictionary() without allocating a second dictionary for incoming models.
                throw new LogicException('No primary key defined on model.');
            }
        }

        return $this->newInstance(array_values($dictionary));
    }

    /**
     * Run a map over each of the items.
     *
     * @template TMapValue
     *
     * @param callable(TModel, TKey): TMapValue $callback
     * @return (array{TMapValue} is array{Model} ? static<TKey, Model&TMapValue> : BaseCollection<TKey, TMapValue>)
     */
    #[Override]
    public function map(callable $callback): BaseCollection
    {
        $result = parent::map($callback);

        // The callback may transform the items to non-model values.
        return $result->contains(fn ($item) => ! $item instanceof Model) ? $result->toBase() : $result;
    }

    /**
     * Run an associative map over each of the items.
     *
     * The callback should return an associative array with a single key / value pair.
     *
     * @template TMapWithKeysKey of array-key
     * @template TMapWithKeysValue
     *
     * @param callable(TModel, TKey): array<TMapWithKeysKey, TMapWithKeysValue> $callback
     * @return (array{TMapWithKeysValue} is array{Model} ? static<TMapWithKeysKey, Model&TMapWithKeysValue> : BaseCollection<TMapWithKeysKey, TMapWithKeysValue>)
     */
    #[Override]
    public function mapWithKeys(callable $callback): BaseCollection
    {
        $result = parent::mapWithKeys($callback);

        // The callback may transform the items to non-model values.
        return $result->contains(fn ($item) => ! $item instanceof Model) ? $result->toBase() : $result;
    }

    /**
     * Reload a fresh model instance from the database for all the entities.
     *
     * @phpstan-template TRelations of array
     *
     * @param array<array-key, array|(callable(Relation<*, *, *>): mixed)|string>|string $with
     * @phpstan-param eager-loads<TModel, TRelations>|string $with
     *
     * @throws MissingAttributeException
     */
    public function fresh(array|string $with = []): static
    {
        if ($this->isEmpty()) {
            return $this->newInstance();
        }

        $modelKeys = [];

        foreach ($this->items as $collectionKey => $item) {
            if (! $item->exists) {
                continue;
            }

            $key = $item->getKeyForDatabase();

            if ($key === null) {
                throw new MissingAttributeException($item, $item->getKeyName());
            }

            $modelKeys[$collectionKey] = $key;
        }

        if ($modelKeys === []) {
            return $this->newInstance();
        }

        $model = $this->first();

        $freshModels = $model->newQueryWithoutScopes()
            ->with(Builder::eagerLoadArguments(func_get_args()))
            ->whereIn($model->getKeyName(), array_values($modelKeys))
            ->get()
            ->getDictionary();

        $freshItems = [];

        foreach ($modelKeys as $collectionKey => $key) {
            $dictionaryKey = $this->getDictionaryKey($key instanceof BinaryParameter ? $this->items[$collectionKey]->getKey() : $key);

            // @phpstan-ignore offsetAccess.invalidOffset (the model keys were checked above)
            if (isset($freshModels[$dictionaryKey])) {
                // @phpstan-ignore offsetAccess.invalidOffset (the model keys were checked above)
                $freshItems[$collectionKey] = $freshModels[$dictionaryKey];
            }
        }

        return $this->newInstance($freshItems);
    }

    /**
     * Diff the collection with the given items.
     *
     * @param iterable<array-key, TModel> $items
     */
    #[Override]
    public function diff($items): static
    {
        $diff = $this->newInstance();

        $dictionary = $this->getDictionary($items);

        foreach ($this->items as $item) {
            $key = $this->getDictionaryKey($item->getKey());

            if ($key === null || ! isset($dictionary[$key])) {
                $diff->add($item);
            }
        }

        return $diff;
    }

    /**
     * Intersect the collection with the given items.
     *
     * @param iterable<array-key, TModel> $items
     */
    #[Override]
    public function intersect(mixed $items): static
    {
        $intersect = $this->newInstance();

        if (empty($items)) {
            return $intersect;
        }

        $dictionary = $this->getDictionary($items);

        foreach ($this->items as $item) {
            $key = $this->getDictionaryKey($item->getKey());

            if ($key !== null && isset($dictionary[$key])) {
                $intersect->add($item);
            }
        }

        return $intersect;
    }

    /**
     * Return only unique items from the collection.
     *
     * @param null|(callable(TModel, TKey): mixed)|int|string $key
     */
    #[Override]
    public function unique(mixed $key = null, bool $strict = false): static
    {
        if (! is_null($key)) {
            return parent::unique($key, $strict);
        }

        return $this->newInstance(array_values($this->getDictionary()));
    }

    /**
     * Return only the models from the collection with the specified keys.
     *
     * @param null|array<array-key, mixed> $keys
     */
    #[Override]
    public function only($keys): static
    {
        if (is_null($keys)) {
            return $this->newInstance($this->items);
        }

        $dictionary = Arr::only(
            $this->getDictionary(),
            Arr::whereNotNull(array_map($this->getDictionaryKey(...), (array) $keys))
        );

        return $this->newInstance(array_values($dictionary));
    }

    /**
     * Return all models in the collection except the models with specified keys.
     *
     * @param null|array<array-key, mixed> $keys
     */
    #[Override]
    public function except($keys): static
    {
        if (is_null($keys)) {
            return $this->newInstance($this->items);
        }

        // Unlike upstream, a key such as "shop.name" is never read as a path into the model "shop".
        $dictionary = array_diff_key(
            $this->getDictionary(),
            array_flip(Arr::whereNotNull(array_map($this->getDictionaryKey(...), (array) $keys)))
        );

        return $this->newInstance(array_values($dictionary));
    }

    /**
     * Make the given, typically visible, attributes hidden across the entire collection.
     *
     * @param array<array-key, string>|string $attributes
     * @return $this
     */
    public function makeHidden(array|string $attributes): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->makeHidden($attributes);
    }

    /**
     * Merge the given, typically visible, attributes hidden across the entire collection.
     *
     * @param array<array-key, string>|string $attributes
     * @return $this
     */
    public function mergeHidden(array|string $attributes): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->mergeHidden((array) $attributes);
    }

    /**
     * Set the hidden attributes across the entire collection.
     *
     * @param array<int, string> $hidden
     * @return $this
     */
    public function setHidden(array $hidden): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->setHidden($hidden);
    }

    /**
     * Make the given, typically hidden, attributes visible across the entire collection.
     *
     * @param array<array-key, string>|string $attributes
     * @return $this
     */
    public function makeVisible(array|string $attributes): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->makeVisible($attributes);
    }

    /**
     * Merge the given, typically hidden, attributes visible across the entire collection.
     *
     * @param array<array-key, string>|string $attributes
     * @return $this
     */
    public function mergeVisible(array|string $attributes): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->mergeVisible((array) $attributes);
    }

    /**
     * Set the visible attributes across the entire collection.
     *
     * @param array<int, string> $visible
     * @return $this
     */
    public function setVisible(array $visible): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->setVisible($visible);
    }

    /**
     * Append an attribute across the entire collection.
     *
     * @param array<array-key, string>|string $attributes
     * @return $this
     */
    public function append(array|string $attributes): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->append($attributes);
    }

    /**
     * Sets the appends on every element of the collection, overwriting the existing appends for each.
     *
     * @param array<array-key, mixed> $appends
     * @return $this
     */
    public function setAppends(array $appends): static
    {
        // @phpstan-ignore return.type (HigherOrderProxy returns $this, not TModel)
        return $this->each->setAppends($appends);
    }

    /**
     * Remove appended properties from every element in the collection.
     *
     * @return $this
     */
    public function withoutAppends(): static
    {
        return $this->setAppends([]);
    }

    /**
     * Get the collection of items as a plain array.
     *
     * @return array<TKey, mixed>
     */
    #[Override]
    public function toArray(): array
    {
        // Unlike Laravel, the models are converted within one serialization pass, so they share its work,
        // and together where serializeModels() can, which saves each model its own toArray() call.
        // One model has nothing to share a pass with. Its child collections start their own.
        return count($this->items) < 2
            ? parent::toArray()
            : SerializationPass::run(fn (SerializationPass $pass): array => $this->serializeModels($pass) ?? parent::toArray());
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<TKey, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        // Unlike Laravel, this runs within a serialization pass, as toArray() does.
        return count($this->items) < 2
            ? parent::jsonSerialize()
            : SerializationPass::run(fn (SerializationPass $pass): array => $this->serializeModels($pass) ?? parent::jsonSerialize());
    }

    /**
     * Convert the models together, or return null when each has to convert itself.
     *
     * @return null|array<TKey, array<array-key, mixed>>
     */
    protected function serializeModels(SerializationPass $pass): ?array
    {
        // A collection converted while related models are converted ahead of their parents keeps Laravel's path,
        // and so does a collection class with its own all(), which that path reads the models through.
        if ($pass->convertsRelatedModels
            || ! (static::$defaultSerialization[static::class] ??= ! is_subclass_of((new ReflectionMethod(static::class, 'all'))->class, self::class))) {
            return null;
        }

        return Model::serializeModels($this->items, $pass);
    }

    /**
     * Get a dictionary keyed by primary keys.
     *
     * @param null|iterable<array-key, TModel> $items
     * @return array<array-key, TModel>
     */
    public function getDictionary(?iterable $items = null): array
    {
        $items ??= $this->items;

        $dictionary = [];

        foreach ($items as $value) {
            $key = $this->getDictionaryKey($value->getKey());

            if ($key !== null) {
                $dictionary[$key] = $value;
            } elseif (! $value->hasPrimaryKey()) {
                // Keyless results cannot be deduplicated by identity. Unsaved keyed models still skip.
                throw new LogicException('No primary key defined on model.');
            }
        }

        return $dictionary;
    }

    /**
     * The following methods are intercepted to always return base collections.
     */

    /**
     * Count the number of items in the collection by a field or using a callback.
     *
     * @return BaseCollection<array-key, int>
     */
    #[Override]
    public function countBy(callable|int|string|null $countBy = null): BaseCollection
    {
        return $this->toBase()->countBy($countBy);
    }

    /**
     * Collapse the collection of items into a single array.
     *
     * @return BaseCollection<int, mixed>
     */
    #[Override]
    public function collapse(): BaseCollection
    {
        return $this->toBase()->collapse();
    }

    /**
     * Get a flattened array of the items in the collection.
     *
     * @return BaseCollection<int, mixed>
     */
    #[Override]
    public function flatten(int|float $depth = INF): BaseCollection
    {
        return $this->toBase()->flatten($depth);
    }

    /**
     * Flip the items in the collection.
     *
     * @return BaseCollection<array-key, TKey>
     */
    #[Override]
    public function flip(): BaseCollection
    {
        return $this->toBase()->flip();
    }

    /**
     * Get the keys of the collection items.
     *
     * @return BaseCollection<int, TKey>
     */
    #[Override]
    public function keys(): BaseCollection
    {
        return $this->toBase()->keys();
    }

    /**
     * Pad collection to the specified length with a value.
     *
     * @template TPadValue
     *
     * @param TPadValue $value
     * @return BaseCollection<int|TKey, TModel|TPadValue>
     */
    #[Override]
    public function pad(int $size, mixed $value): BaseCollection
    {
        return $this->toBase()->pad($size, $value);
    }

    /**
     * Partition the collection into two arrays using the given callback or key.
     *
     * @return BaseCollection<int<0, 1>, static<TKey, TModel>>
     */
    #[Override]
    public function partition(mixed $key, mixed $operator = null, mixed $value = null): BaseCollection
    {
        return parent::partition(...func_get_args())->toBase();
    }

    /**
     * Get the values of a given key.
     *
     * @template TPluckValue
     * @template TPluckKey of array-key|Stringable
     *
     * @param null|array<array-key, int|string>|(Closure(TModel): TPluckValue)|int|string $value
     * @param null|array<array-key, int|string>|(Closure(TModel): TPluckKey)|int|string $key
     * @return BaseCollection<($key is Closure ? (TPluckKey is int ? int : string) : array-key), ($value is Closure ? TPluckValue : mixed)>
     */
    #[Override]
    public function pluck(Closure|string|int|array|null $value, Closure|string|int|array|null $key = null): BaseCollection
    {
        return $this->toBase()->pluck($value, $key);
    }

    /**
     * Zip the collection together with one or more arrays.
     *
     * @template TZipValue
     *
     * @param Arrayable<array<array-key, TZipValue>>|iterable<array-key, TZipValue> ...$items
     * @return BaseCollection<int, BaseCollection<int, null|TModel|TZipValue>>
     */
    #[Override]
    public function zip(Arrayable|iterable ...$items): BaseCollection
    {
        return $this->toBase()->zip(...$items);
    }

    /**
     * Retrieve duplicate items from the collection.
     *
     * @param null|(callable(TModel): mixed)|int|string $callback
     * @return ($callback is null ? static : BaseCollection<array-key, mixed>)
     */
    #[Override]
    public function duplicates(callable|int|string|null $callback = null, bool $strict = false): BaseCollection
    {
        if (! is_null($callback)) {
            return $this->toBase()->duplicates($callback, $strict);
        }

        return parent::duplicates($callback, $strict);
    }

    /**
     * Retrieve duplicate items from the collection using strict comparison.
     *
     * @param null|(callable(TModel): mixed)|int|string $callback
     * @return ($callback is null ? static : BaseCollection<array-key, mixed>)
     */
    #[Override]
    public function duplicatesStrict(callable|int|string|null $callback = null): BaseCollection
    {
        if (! is_null($callback)) {
            return $this->toBase()->duplicatesStrict($callback);
        }

        return parent::duplicatesStrict($callback);
    }

    /**
     * Get the comparison function to detect duplicates.
     *
     * @return callable(TModel, TModel): bool
     */
    #[Override]
    protected function duplicateComparator(bool $strict): callable
    {
        return fn ($a, $b) => $a->is($b);
    }

    /**
     * Enable relationship autoloading for all models in this collection.
     *
     * @return $this
     */
    public function withRelationshipAutoloading(): static
    {
        $callback = $this->loadMissingRelationshipChain(...);

        foreach ($this as $model) {
            if (! $model->hasRelationAutoloadCallback()) {
                $model->autoloadRelationsUsing($callback, $this);
            }
        }

        return $this;
    }

    /**
     * Get the type of the entities being queued.
     *
     * @return null|class-string<Model>
     *
     * @throws LogicException
     */
    public function getQueueableClass(): ?string
    {
        if ($this->isEmpty()) {
            return null;
        }

        $class = $this->getQueueableModelClass($this->first());

        $this->each(function ($model) use ($class) {
            if ($this->getQueueableModelClass($model) !== $class) {
                throw new LogicException('Queueing collections with multiple model types is not supported.');
            }
        });

        return $class;
    }

    /**
     * Get the queueable class name for the given model.
     *
     * @param TModel $model
     * @return class-string<Model>
     */
    protected function getQueueableModelClass(mixed $model): string
    {
        return method_exists($model, 'getQueueableClassName')
            ? $model->getQueueableClassName()
            : $model::class;
    }

    /**
     * Get the identifiers for all of the entities.
     *
     * @return array<TKey, mixed>
     *
     * @throws LogicException
     * @throws MissingAttributeException
     */
    public function getQueueableIds(): array
    {
        if ($this->isEmpty()) {
            return [];
        }

        return $this->map(function ($model) {
            $queueableId = $model->getQueueableId();

            if ($queueableId === null) {
                throw new LogicException(sprintf(
                    'Model [%s] has no queueable ID.',
                    $model::class
                ));
            }

            return $queueableId;
        })->all();
    }

    /**
     * Get the relationships of the entities being queued.
     *
     * @return array<int, string>
     */
    public function getQueueableRelations(): array
    {
        if ($this->isEmpty()) {
            return [];
        }

        $relations = $this->map->getQueueableRelations()->all();

        if (count($relations) === 0 || $relations === [[]]) {
            return [];
        }
        if (count($relations) === 1) {
            return reset($relations);
        }
        return array_intersect(...array_values($relations));
    }

    /**
     * Get the connection of the entities being queued.
     *
     * @throws LogicException
     */
    public function getQueueableConnection(): ?string
    {
        if ($this->isEmpty()) {
            return null;
        }

        $connection = $this->first()->getConnectionName();

        $this->each(function ($model) use ($connection) {
            if ($model->getConnectionName() !== $connection) {
                throw new LogicException('Queueing collections with multiple model connections is not supported.');
            }
        });

        return $connection;
    }

    /**
     * Get the Eloquent query builder from the collection.
     *
     * @return Builder<TModel>
     *
     * @throws LogicException
     * @throws MissingAttributeException
     */
    public function toQuery(): Builder
    {
        $model = $this->first();

        if (! $model) {
            throw new LogicException('Unable to create query for empty collection.');
        }

        $class = $model::class;

        if ($this->contains(fn ($model) => ! $model instanceof $class)) {
            throw new LogicException('Unable to create query for collection with mixed types.');
        }

        $modelKeys = [];

        foreach ($this->items as $item) {
            $key = $item->getKeyForDatabase();

            if ($key === null) {
                throw new MissingAttributeException($item, $item->getKeyName());
            }

            $modelKeys[] = $key;
        }

        return $model->newModelQuery()->whereKey($modelKeys);
    }

    /**
     * Prepare the object after unserialization.
     */
    public function __wakeup(): void
    {
        if (! Model::isAutomaticallyEagerLoadingRelationships()) {
            return;
        }

        $callback = $this->loadMissingRelationshipChain(...);

        foreach ($this->items as $model) {
            if ($model instanceof Model) {
                $model->autoloadRelationsUsing($callback, $this);
            }
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        parent::flushState();
        static::$defaultSerialization = [];
    }
}
