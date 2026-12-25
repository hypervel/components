<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Closure;
use Faker\Generator;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Macroable;
use LogicException;
use ReflectionClass;
use Throwable;
use UnitEnum;

use function array_all;
use function array_fill;
use function array_intersect;
use function array_is_list;
use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function class_exists;
use function count;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_callable;
use function is_numeric;
use function is_string;
use function method_exists;
use function range;
use function sprintf;
use function str_starts_with;

/**
 * @template TModel of Model
 *
 * @method $this trashed()
 */
abstract class Factory
{
    use Conditionable, ForwardsCalls, Macroable {
        __call as macroCall;
    }

    /**
     * The name of the factory's corresponding model.
     *
     * @var null|class-string<TModel>
     */
    protected ?string $model = null;

    /**
     * The number of models that should be generated.
     */
    protected ?int $count = null;

    /**
     * The state transformations that will be applied to the model.
     *
     * @var Collection<int, callable>
     */
    protected Collection $states;

    /**
     * The parent relationships that will be applied to the model.
     *
     * @var Collection<int, BelongsToManyRelationship|Relationship>
     */
    protected Collection $has;

    /**
     * The child relationships that will be applied to the model.
     *
     * @var Collection<int, BelongsToRelationship>
     */
    protected Collection $for;

    /**
     * The model instances to always use when creating relationships.
     *
     * @var Collection<class-string<Model>, Collection<int, Model>>
     */
    protected Collection $recycle;

    /**
     * The "after making" callbacks that will be applied to the model.
     *
     * @var Collection<int, Closure(TModel): mixed>
     */
    protected Collection $afterMaking;

    /**
     * The "after creating" callbacks that will be applied to the model.
     *
     * @var Collection<int, Closure(TModel, null|Model): mixed>
     */
    protected Collection $afterCreating;

    /**
     * Whether relationships should not be automatically created.
     */
    protected bool $expandRelationships = true;

    /**
     * The relationships that should not be automatically created.
     *
     * @var array<array-key, string>
     */
    protected array $excludeRelationships = [];

    /**
     * The name of the database connection that will be used to create the models.
     */
    protected UnitEnum|string|null $connection = null;

    /**
     * The current Faker instance.
     */
    protected ?Generator $faker = null;

    /**
     * The default namespace where factories reside.
     */
    public static string $namespace = 'Database\Factories\\';

    // REMOVED: Laravel's deprecated singular model-name resolver is omitted;
    // use the class-keyed modelNameResolvers map.

    /**
     * The default model name resolvers.
     *
     * @var array<class-string, callable(self<*>): class-string<TModel>>
     */
    protected static array $modelNameResolvers = [];

    /**
     * The factory name resolver.
     *
     * @var null|callable
     */
    protected static mixed $factoryNameResolver = null;

    /**
     * Whether to expand relationships by default.
     */
    protected static bool $expandRelationshipsByDefault = true;

    /**
     * The factory classes checked for unsupported model declarations.
     *
     * @var array<class-string, true>
     */
    protected static array $checkedFactoryClasses = [];

    /**
     * Create a new factory instance.
     *
     * @param null|Collection<int, callable> $states
     * @param null|Collection<int, BelongsToManyRelationship|Relationship> $has
     * @param null|Collection<int, BelongsToRelationship> $for
     * @param null|Collection<int, Closure(TModel): mixed> $afterMaking
     * @param null|Collection<int, Closure(TModel, null|Model): mixed> $afterCreating
     * @param null|Collection<class-string<Model>, Collection<int, Model>> $recycle
     * @param array<array-key, string> $excludeRelationships
     * @param null|class-string<TModel> $model
     */
    public function __construct(
        ?int $count = null,
        ?Collection $states = null,
        ?Collection $has = null,
        ?Collection $for = null,
        ?Collection $afterMaking = null,
        ?Collection $afterCreating = null,
        UnitEnum|string|null $connection = null,
        ?Collection $recycle = null,
        ?bool $expandRelationships = null,
        array $excludeRelationships = [],
        ?string $model = null,
    ) {
        $this->count = $count;
        $this->states = $states ?? new Collection;
        $this->has = $has ?? new Collection;
        $this->for = $for ?? new Collection;
        $this->afterMaking = $afterMaking ?? new Collection;
        $this->afterCreating = $afterCreating ?? new Collection;
        $this->connection = $connection;
        $this->recycle = $recycle ?? new Collection;
        $this->faker = $this->withFaker();
        $this->expandRelationships = $expandRelationships ?? self::$expandRelationshipsByDefault;
        $this->excludeRelationships = $excludeRelationships;
        $this->model = $model ?? $this->model;
    }

    /**
     * Define the model's default state.
     *
     * @return array<array-key, mixed>
     */
    abstract public function definition(): array;

    /**
     * Get a new factory instance for the given attributes.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $attributes
     */
    public static function new(callable|array $attributes = []): static
    {
        return (new static)->state($attributes)->configure();
    }

    /**
     * Get a new factory instance for the given number of models.
     */
    public static function times(int $count): static
    {
        return static::new()->count($count);
    }

    /**
     * Configure the factory.
     */
    public function configure(): static
    {
        return $this;
    }

    /**
     * Get the raw attributes generated by the factory.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $attributes
     * @param TParent $parent
     * @return array<int|string, mixed>
     */
    public function raw(callable|array $attributes = [], ?Model $parent = null): array
    {
        if ($this->count === null) {
            return $this->state($attributes)->getExpandedAttributes($parent);
        }

        if ($this->count < 1) {
            return [];
        }

        return array_map(function () use ($attributes, $parent) {
            return $this->state($attributes)->getExpandedAttributes($parent);
        }, range(1, $this->count));
    }

    /**
     * Create a single model and persist it to the database.
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, null): array<array-key, mixed>) $attributes
     * @return TModel
     */
    public function createOne(callable|array $attributes = []): Model
    {
        // @phpstan-ignore return.type (a null count produces one model)
        return $this->count(null)->create($attributes);
    }

    /**
     * Create a single model and persist it to the database without dispatching any model events.
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, null): array<array-key, mixed>) $attributes
     * @return TModel
     */
    public function createOneQuietly(callable|array $attributes = []): Model
    {
        // @phpstan-ignore return.type (a null count produces one model)
        return $this->count(null)->createQuietly($attributes);
    }

    /**
     * Create a collection of models and persist them to the database.
     *
     * @param null|int|iterable<int, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TModel>
     */
    public function createMany(int|iterable|null $records = null): EloquentCollection
    {
        $records ??= ($this->count ?? 1);

        // Each record needs a single model. Keep the original count for subsequent batches.
        $factory = $this->count === null ? $this : $this->count(null);

        if (is_numeric($records)) {
            $records = array_fill(0, $records, []);
        }

        $models = (new Collection($records))->map(function ($record) use ($factory) {
            /** @var TModel $model */
            $model = $factory->state($record)->create();

            return $model;
        });

        // Unlike Laravel, use the model's own collection rather than a plain Eloquent collection, as make() does
        // for a count. Like make(), build it without automatic eager loading.
        return Model::withoutAutomaticallyEagerLoadingRelationships(
            fn () => $this->newModel()->newCollection($models->all()),
        );
    }

    /**
     * Create a collection of models and persist them to the database without dispatching any model events.
     *
     * @param null|int|iterable<int, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TModel>
     */
    public function createManyQuietly(int|iterable|null $records = null): EloquentCollection
    {
        return Model::withoutEvents(fn () => $this->createMany($records));
    }

    /**
     * Create a collection of models and persist them to the database.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $attributes
     * @param TParent $parent
     * @return EloquentCollection<int, TModel>|TModel
     */
    public function create(callable|array $attributes = [], ?Model $parent = null): EloquentCollection|Model
    {
        if (! empty($attributes)) {
            return $this->state($attributes)->create([], $parent);
        }

        $results = $this->make($attributes, $parent);

        if ($results instanceof Model) {
            $this->store(new Collection([$results]));

            $this->callAfterCreating(new Collection([$results]), $parent);
        } else {
            $this->store($results);

            $this->callAfterCreating($results, $parent);
        }

        return $results;
    }

    /**
     * Create a collection of models and persist them to the database without dispatching any model events.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $attributes
     * @param TParent $parent
     * @return EloquentCollection<int, TModel>|TModel
     */
    public function createQuietly(callable|array $attributes = [], ?Model $parent = null): EloquentCollection|Model
    {
        return Model::withoutEvents(fn () => $this->create($attributes, $parent));
    }

    /**
     * Create a callback that persists a model in the database when invoked.
     *
     * @param array<array-key, mixed> $attributes
     * @return Closure(): (EloquentCollection<int, TModel>|TModel)
     */
    public function lazy(array $attributes = [], ?Model $parent = null): Closure
    {
        return fn () => $this->create($attributes, $parent);
    }

    /**
     * Set the connection name on the results and store them.
     *
     * @param Collection<int, TModel> $results
     */
    protected function store(Collection $results): void
    {
        $results->each(function ($model) {
            if (! isset($this->connection)) {
                $model->setConnection($model->newQueryWithoutScopes()->getConnection()->getWritableName());
            }

            $model->save();

            foreach ($model->getRelations() as $name => $items) {
                if ($items instanceof Enumerable && $items->isEmpty()) {
                    $model->unsetRelation((string) $name);
                }
            }

            $this->createChildren($model);
        });
    }

    /**
     * Create the children for the given model.
     *
     * @param TModel $model
     */
    protected function createChildren(Model $model): void
    {
        Model::unguarded(function () use ($model) {
            $this->has->each(function ($has) use ($model) {
                $has->createFor($model);
            });
        });
    }

    /**
     * Make a single instance of the model.
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, null): array<array-key, mixed>) $attributes
     * @return TModel
     */
    public function makeOne(callable|array $attributes = []): Model
    {
        // @phpstan-ignore return.type (a null count produces one model)
        return $this->count(null)->make($attributes);
    }

    /**
     * Create a collection of models.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $attributes
     * @param TParent $parent
     * @return EloquentCollection<int, TModel>|TModel
     */
    public function make(callable|array $attributes = [], ?Model $parent = null): EloquentCollection|Model
    {
        // Unlike Laravel, which toggles the worker-wide setting, suppress it only for this coroutine.
        return Model::withoutAutomaticallyEagerLoadingRelationships(function () use ($attributes, $parent) {
            if (! empty($attributes)) {
                return $this->state($attributes)->make([], $parent);
            }

            if ($this->count === null) {
                return tap($this->makeInstance($parent), function ($instance) {
                    $this->callAfterMaking(new Collection([$instance]));
                });
            }

            if ($this->count < 1) {
                return $this->newModel()->newCollection();
            }

            $instances = $this->newModel()->newCollection(array_map(function () use ($parent) {
                return $this->makeInstance($parent);
            }, range(1, $this->count)));

            $this->callAfterMaking($instances);

            return $instances;
        });
    }

    /**
     * Create a collection of models.
     *
     * @param null|int|iterable<int, array<array-key, mixed>> $records
     * @return EloquentCollection<int, TModel>
     */
    public function makeMany(iterable|int|null $records = null): EloquentCollection
    {
        $records ??= ($this->count ?? 1);

        $factory = $this->count === null ? $this : $this->count(null);

        if (is_numeric($records)) {
            $records = array_fill(0, $records, []);
        }

        $models = (new Collection($records))->map(function ($record) use ($factory) {
            /** @var TModel $model */
            $model = $factory->state($record)->make();

            return $model;
        });

        // Unlike Laravel, use the model's own collection rather than a plain Eloquent collection, as make() does
        // for a count. Like make(), build it without automatic eager loading.
        return Model::withoutAutomaticallyEagerLoadingRelationships(
            fn () => $this->newModel()->newCollection($models->all()),
        );
    }

    /**
     * Insert the model records in bulk. No model events are emitted.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function insert(array $attributes = [], ?Model $parent = null): void
    {
        $made = $this->make($attributes, $parent);

        $madeCollection = $made instanceof Collection
            ? $made
            : $this->newModel()->newCollection([$made]);

        if ($madeCollection->isEmpty()) {
            return;
        }

        $model = $madeCollection->first();

        if (isset($this->connection)) {
            $model->setConnection($this->connection);
        }

        $query = $model->newQueryWithoutScopes();

        $timestamps = [];

        if ($model->usesTimestamps()) {
            $timestamp = $model->freshTimestampString();

            foreach ([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] as $column) {
                if ($column !== null && $column !== '') {
                    $timestamps[$column] = $timestamp;
                }
            }
        }

        // These models have already applied their casts and mutators. Serializing or
        // filling them again can drop attributes or transform stored values twice.
        $values = $madeCollection->map(static function (Model $model) use ($timestamps): array {
            $model->setUniqueIds();

            return array_replace($timestamps, $model->prepareBinaryAttributesForDatabase($model->getAttributes()));
        })->all();

        $query->insert($values);
    }

    /**
     * Make an instance of the model with the given attributes.
     *
     * @return TModel
     */
    protected function makeInstance(?Model $parent): Model
    {
        return Model::unguarded(function () use ($parent) {
            return tap($this->newModel($this->getExpandedAttributes($parent)), function ($instance) {
                if (isset($this->connection)) {
                    $instance->setConnection($this->connection);
                }
            });
        });
    }

    /**
     * Get a raw attributes array for the model.
     *
     * @return array<array-key, mixed>
     */
    protected function getExpandedAttributes(?Model $parent): array
    {
        return $this->expandAttributes($this->getRawAttributes($parent));
    }

    /**
     * Get the raw attributes for the model as an array.
     *
     * @return array<array-key, mixed>
     */
    protected function getRawAttributes(?Model $parent): array
    {
        return $this->states->pipe(function ($states) {
            return $this->for->isEmpty() ? $states : new Collection(array_merge([function () {
                return $this->parentResolvers();
            }], $states->all()));
        })->reduce(function ($carry, $state) use ($parent) {
            if ($state instanceof Closure) {
                // PHP warns when a static closure or first-class callable cannot be rebound.
                $state = @$state->bindTo($this) ?? $state;
            }

            return array_replace($carry, $state($carry, $parent));
        }, $this->definition());
    }

    /**
     * Create the parent relationship resolvers (as deferred Closures).
     *
     * @return array<array-key, Closure|string>
     */
    protected function parentResolvers(): array
    {
        return $this->for
            ->map(fn (BelongsToRelationship $for) => $for->attributesFor($this->newModel()))
            ->collapseWithKeys()
            ->all();
    }

    /**
     * Expand all attributes to their underlying values.
     *
     * @param array<array-key, mixed> $definition
     * @return array<array-key, mixed>
     */
    protected function expandAttributes(array $definition): array
    {
        return (new Collection($definition))
            ->map($evaluateRelations = function ($attribute, $key) {
                if (! $this->expandRelationships && $attribute instanceof self) {
                    $attribute = null;
                } elseif ($attribute instanceof self
                    && array_intersect([$attribute->modelName(), $key], $this->excludeRelationships)) {
                    $attribute = null;
                } elseif ($attribute instanceof self) {
                    $attribute = $this->getRandomRecycledModel($attribute->modelName())?->getKey()
                        // @phpstan-ignore method.notFound (a foreign key requires one parent from an uncounted factory)
                        ?? $attribute->recycle($this->recycle)->create()->getKey();
                } elseif ($attribute instanceof Model) {
                    $attribute = $attribute->getKey();
                }

                return $attribute;
            })
            ->map(function ($attribute, $key) use (&$definition, $evaluateRelations) {
                if (is_callable($attribute) && ! is_string($attribute) && ! is_array($attribute)) {
                    $attribute = $attribute($definition);
                }

                $attribute = $evaluateRelations($attribute, $key);

                $definition[$key] = $attribute;

                return $attribute;
            })
            ->all();
    }

    /**
     * Add a new state transformation to the model definition.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $state
     */
    public function state(callable|array $state): static
    {
        return $this->newInstance([
            'states' => $this->states->concat([
                is_callable($state) ? $state : fn () => $state,
            ]),
        ]);
    }

    /**
     * Prepend a new state transformation to the model definition.
     *
     * @template TParent of Model|null
     *
     * @param array<array-key, mixed>|(callable(array<array-key, mixed>, TParent): array<array-key, mixed>) $state
     */
    public function prependState(callable|array $state): static
    {
        return $this->newInstance([
            'states' => (new Collection($this->states))->prepend(
                is_callable($state) ? $state : fn () => $state,
            ),
        ]);
    }

    /**
     * Set a single model attribute.
     */
    public function set(string|int $key, mixed $value): static
    {
        return $this->state([$key => $value]);
    }

    /**
     * Add a new sequenced state transformation to the model definition.
     */
    public function sequence(mixed ...$sequence): static
    {
        return $this->state(new Sequence(...$sequence));
    }

    /**
     * Add a new sequenced state transformation to the model definition and update the pending creation count to the size of the sequence.
     *
     * @param array<array-key, mixed> ...$sequence
     */
    public function forEachSequence(array ...$sequence): static
    {
        return $this->state(new Sequence(...$sequence))->count(count($sequence));
    }

    /**
     * Add a new cross joined sequenced state transformation to the model definition.
     *
     * @param array<int, array<array-key, mixed>> ...$sequence
     */
    public function crossJoinSequence(array ...$sequence): static
    {
        return $this->state(new CrossJoinSequence(...$sequence));
    }

    /**
     * Define a child relationship for the model.
     *
     * @param self<*> $factory
     */
    public function has(self $factory, ?string $relationship = null): static
    {
        $definition = new Relationship(
            $factory,
            $relationship ?? $this->guessRelationship($factory->modelName())
        );

        if ($this->recycle->isNotEmpty()) {
            $definition = $definition->recycle($this->recycle);
        }

        return $this->newInstance([
            'has' => $this->has->concat([$definition]),
        ]);
    }

    /**
     * Attempt to guess the relationship name for a "has" relationship.
     */
    protected function guessRelationship(string $related): string
    {
        $guess = StrCache::camel(StrCache::plural(class_basename($related)));

        return method_exists($this->modelName(), $guess) ? $guess : StrCache::singular($guess);
    }

    /**
     * Define an attached relationship for the model.
     *
     * @param array<array-key, mixed>|Collection<array-key, mixed>|Model|self<*> $factory
     * @param array<array-key, mixed>|(callable(TModel): array<array-key, mixed>)|list<array<array-key, mixed>> $pivot
     */
    public function hasAttached(self|Collection|Model|array $factory, callable|array $pivot = [], ?string $relationship = null): static
    {
        if (is_array($pivot) && $pivot !== [] && array_is_list($pivot) && array_all($pivot, fn ($parameter) => is_array($parameter))) {
            $factory = $factory instanceof Factory && $factory->count === null
                ? $factory->count(count($pivot))
                : $factory;

            $pivot = new Sequence(...$pivot);
        }

        $definition = new BelongsToManyRelationship(
            $factory,
            $pivot,
            $relationship ?? StrCache::camel(StrCache::plural(class_basename(
                $factory instanceof Factory
                    ? $factory->modelName()
                    : Collection::wrap($factory)->first()
            )))
        );

        if ($this->recycle->isNotEmpty()) {
            $definition = $definition->recycle($this->recycle);
        }

        return $this->newInstance(['has' => $this->has->concat([$definition])]);
    }

    /**
     * Define a parent relationship for the model.
     *
     * @param Model|self<*> $factory
     */
    public function for(self|Model $factory, ?string $relationship = null): static
    {
        $definition = new BelongsToRelationship(
            $factory,
            $relationship ?? StrCache::camel(class_basename(
                $factory instanceof Factory ? $factory->modelName() : $factory
            ))
        );

        if ($this->recycle->isNotEmpty()) {
            $definition = $definition->recycle($this->recycle);
        }

        return $this->newInstance(['for' => $this->for->concat([$definition])]);
    }

    /**
     * Provide model instances to use instead of any nested factory calls when creating relationships.
     *
     * @param array<array-key, mixed>|Collection<array-key, mixed>|Model $model
     */
    public function recycle(Model|Collection|array $model): static
    {
        $models = Collection::wrap($model instanceof Model ? func_get_args() : $model)->flatten();

        if ($models->isEmpty()) {
            return $this->newInstance();
        }

        // Group provided models by the type and merge them into existing recycle collection
        $recycle = $this->recycle->flatten()->merge($models)->groupBy(fn ($model): string => $model::class);

        // Recycle relationship copies when configured, not per model: counted groups
        // share one parent without leaking it or repeatedly merging the same candidates.
        return $this->newInstance([
            'recycle' => $recycle,
            'for' => $this->for->map(fn (BelongsToRelationship $relationship): BelongsToRelationship => $relationship->recycle($models)),
            'has' => $this->has->map(fn (BelongsToManyRelationship|Relationship $relationship): BelongsToManyRelationship|Relationship => $relationship->recycle($models)),
        ]);
    }

    /**
     * Retrieve a random model of a given type from previously provided models to recycle.
     *
     * @template TClass of Model
     *
     * @param class-string<TClass> $modelClassName
     * @return null|TClass
     */
    public function getRandomRecycledModel(string $modelClassName): ?Model
    {
        // @phpstan-ignore return.type (recycled models are grouped by exact class)
        return $this->recycle->get($modelClassName)?->random();
    }

    /**
     * Add a new "after making" callback to the model definition.
     *
     * @param Closure(TModel): mixed $callback
     */
    public function afterMaking(Closure $callback): static
    {
        return $this->newInstance(['afterMaking' => $this->afterMaking->concat([$callback])]);
    }

    /**
     * Prepend a new "after making" callback to the model definition.
     *
     * @param Closure(TModel): mixed $callback
     */
    public function prependAfterMaking(Closure $callback): static
    {
        return $this->newInstance(['afterMaking' => (new Collection([$callback]))->concat($this->afterMaking)]);
    }

    /**
     * Add a new "after creating" callback to the model definition.
     *
     * @template TParent of Model|null
     *
     * @param Closure(TModel, TParent): mixed $callback
     */
    public function afterCreating(Closure $callback): static
    {
        return $this->newInstance(['afterCreating' => $this->afterCreating->concat([$callback])]);
    }

    /**
     * Remove the "after making" callbacks from the factory.
     */
    public function withoutAfterMaking(): static
    {
        return $this->newInstance(['afterMaking' => new Collection]);
    }

    /**
     * Remove the "after creating" callbacks from the factory.
     */
    public function withoutAfterCreating(): static
    {
        return $this->newInstance(['afterCreating' => new Collection]);
    }

    /**
     * Call the "after making" callbacks for the given model instances.
     *
     * @param Collection<int, TModel> $instances
     */
    protected function callAfterMaking(Collection $instances): void
    {
        $instances->each(function ($model) {
            foreach ($this->for as $for) {
                $for->associate($model);
            }

            if ($this->afterMaking->isEmpty()) {
                return;
            }

            $this->afterMaking->each(function ($callback) use ($model) {
                $callback($model);
            });

            foreach ($this->for as $for) {
                $for->dissociateIfChanged($model);
            }
        });
    }

    /**
     * Call the "after creating" callbacks for the given model instances.
     *
     * @param Collection<int, TModel> $instances
     */
    protected function callAfterCreating(Collection $instances, ?Model $parent = null): void
    {
        $instances->each(function ($model) use ($parent) {
            $this->afterCreating->each(function ($callback) use ($model, $parent) {
                $callback($model, $parent);
            });
        });
    }

    /**
     * Specify how many models should be generated.
     */
    public function count(?int $count): static
    {
        return $this->newInstance(['count' => $count]);
    }

    /**
     * Indicate that related parent models should not be created.
     *
     * @param array<class-string<Model>|string> $parents
     */
    public function withoutParents(array $parents = []): static
    {
        return $this->newInstance(! $parents ? ['expandRelationships' => false] : ['excludeRelationships' => $parents]);
    }

    /**
     * Get the name of the database connection that is used to generate models.
     */
    public function getConnectionName(): ?string
    {
        return $this->connection instanceof UnitEnum
            ? (string) enum_value($this->connection)
            : $this->connection;
    }

    /**
     * Specify the database connection that should be used to generate models.
     */
    public function connection(UnitEnum|string|null $connection): static
    {
        return $this->newInstance(['connection' => $connection]);
    }

    /**
     * Create a new instance of the factory builder with the given mutated properties.
     *
     * @param array<string, mixed> $arguments
     */
    protected function newInstance(array $arguments = []): static
    {
        // @phpstan-ignore return.type (new static preserves TModel at runtime, PHPStan can't track)
        return new static(...array_values(array_merge([
            'count' => $this->count,
            'states' => $this->states,
            'has' => $this->has,
            'for' => $this->for,
            'afterMaking' => $this->afterMaking,
            'afterCreating' => $this->afterCreating,
            'connection' => $this->connection,
            'recycle' => $this->recycle,
            'expandRelationships' => $this->expandRelationships,
            'excludeRelationships' => $this->excludeRelationships,
            'model' => $this->model,
        ], $arguments)));
    }

    /**
     * Specify the model that should be generated by the factory.
     *
     * @param class-string<TModel> $model
     */
    public function useModel(string $model): static
    {
        return $this->newInstance(['model' => $model]);
    }

    /**
     * Get a new model instance.
     *
     * @param array<array-key, mixed> $attributes
     * @return TModel
     */
    public function newModel(array $attributes = []): Model
    {
        $model = $this->modelName();

        return new $model($attributes);
    }

    /**
     * Get the name of the model that is generated by the factory.
     *
     * @return class-string<TModel>
     */
    public function modelName(): string
    {
        if (! isset(static::$checkedFactoryClasses[static::class])) {
            if ((new ReflectionClass($this))->getAttributes('Hypervel\Database\Eloquent\Factories\Attributes\UseModel') !== []) {
                throw new LogicException(sprintf(
                    'The #[UseModel] attribute on [%s] is not supported in Hypervel. Declare the factory\'s $model property instead.',
                    static::class,
                ));
            }

            static::$checkedFactoryClasses[static::class] = true;
        }

        if ($this->model !== null) {
            return $this->model;
        }

        $resolver = static::$modelNameResolvers[static::class] ?? static::$modelNameResolvers[self::class] ?? function (self $factory) {
            // A factory in a module generates a model of that module.
            $module = static::moduleFor($factory::class);

            $rootNamespace = $module?->namespace() ?? static::appNamespace();

            $namespacedFactoryBasename = Str::replaceLast(
                'Factory',
                '',
                Str::replaceFirst($module ? $rootNamespace . 'Database\Factories\\' : static::$namespace, '', $factory::class)
            );

            $factoryBasename = Str::replaceLast('Factory', '', class_basename($factory));

            return class_exists($rootNamespace . 'Models\\' . $namespacedFactoryBasename)
                ? $rootNamespace . 'Models\\' . $namespacedFactoryBasename
                : $rootNamespace . $factoryBasename;
        };

        // @phpstan-ignore return.type (the resolver maps the current factory to its declared model)
        return $resolver($this);
    }

    /**
     * Specify the callback that should be invoked to guess model names based on factory names.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs on every model-name guess across all coroutines.
     *
     * @param callable(self<*>): class-string<TModel> $callback
     */
    #[BootOrTestsOnly]
    public static function guessModelNamesUsing(callable $callback): void
    {
        static::$modelNameResolvers[static::class] = $callback;
    }

    /**
     * Specify the default namespace that contains the application's model factories.
     *
     * The namespace persists in a static property for the worker lifetime and
     * applies to every subsequent factory-name lookup.
     */
    #[BootOrTestsOnly]
    public static function useNamespace(string $namespace): void
    {
        static::$namespace = $namespace;
    }

    /**
     * Get a new factory instance for the given model name.
     *
     * @template TClass of Model
     *
     * @param class-string<TClass> $modelName
     * @return Factory<TClass>
     */
    public static function factoryForModel(string $modelName): self
    {
        $factory = static::resolveFactoryName($modelName);

        return $factory::new();
    }

    /**
     * Specify the callback that should be invoked to guess factory names based on dynamic relationship names.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs on every factory-name guess across all coroutines.
     *
     * @param callable(class-string<Model>): class-string<Factory<*>> $callback
     */
    #[BootOrTestsOnly]
    public static function guessFactoryNamesUsing(callable $callback): void
    {
        static::$factoryNameResolver = $callback;
    }

    /**
     * Specify that relationships should create parent relationships by default.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every factory build across all coroutines.
     */
    #[BootOrTestsOnly]
    public static function expandRelationshipsByDefault(): void
    {
        static::$expandRelationshipsByDefault = true;
    }

    /**
     * Specify that relationships should not create parent relationships by default.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every factory build across all coroutines.
     */
    #[BootOrTestsOnly]
    public static function dontExpandRelationshipsByDefault(): void
    {
        static::$expandRelationshipsByDefault = false;
    }

    /**
     * Get a new Faker instance.
     */
    protected function withFaker(): ?Generator
    {
        if (! class_exists(Generator::class)) {
            return null;
        }

        return Container::getInstance()->make(Generator::class);
    }

    /**
     * Get the factory name for the given model name.
     *
     * @template TClass of Model
     *
     * @param class-string<TClass> $modelName
     * @return class-string<Factory<TClass>>
     */
    public static function resolveFactoryName(string $modelName): string
    {
        $resolver = static::$factoryNameResolver ?? function (string $modelName) {
            // A model in a module has its factory in that module.
            $module = static::moduleFor($modelName);

            $rootNamespace = $module?->namespace() ?? static::appNamespace();

            $modelName = Str::startsWith($modelName, $rootNamespace . 'Models\\')
                ? Str::after($modelName, $rootNamespace . 'Models\\')
                : Str::after($modelName, $rootNamespace);

            return ($module ? $rootNamespace . 'Database\Factories\\' : static::$namespace) . $modelName . 'Factory';
        };

        return $resolver($modelName);
    }

    /**
     * Get the module that the given model or factory class belongs to.
     */
    protected static function moduleFor(string $class): ?Module
    {
        $container = Container::getInstance();

        return $container->bound(ModuleRegistry::class)
            ? $container->make(ModuleRegistry::class)->forClass($class)
            : null;
    }

    /**
     * Get the application namespace for the application.
     */
    protected static function appNamespace(): string
    {
        try {
            return Container::getInstance()
                ->make(Application::class)
                ->getNamespace();
        } catch (Throwable) {
            return 'App\\';
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$modelNameResolvers = [];
        static::$factoryNameResolver = null;
        static::$namespace = 'Database\Factories\\';
        static::$expandRelationshipsByDefault = true;
        static::$checkedFactoryClasses = [];
        static::flushMacros();
    }

    /**
     * Proxy dynamic factory methods onto their proper methods.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if ($method === 'trashed' && $this->modelName()::isSoftDeletable()) {
            return $this->state([
                $this->newModel()->getDeletedAtColumn() => $parameters[0] ?? CarbonImmutable::now()->subDay(),
            ]);
        }

        if (! Str::startsWith($method, ['for', 'has'])) {
            static::throwBadMethodCallException($method);
        }

        $relationship = StrCache::camel(Str::substr($method, 3));

        /** @var Relation<*, *, *> $relation */
        $relation = $this->newModel()->{$relationship}();
        $relatedModel = $relation->getRelatedClass();

        if (method_exists($relatedModel, 'newFactory')) {
            $factory = $relatedModel::newFactory() ?? static::factoryForModel($relatedModel);
        } else {
            $factory = static::factoryForModel($relatedModel);
        }

        if (str_starts_with($method, 'for')) {
            return $this->for($factory->state($parameters[0] ?? []), $relationship);
        }

        if (count($parameters) > 1 && array_all($parameters, fn ($parameter) => is_array($parameter))) {
            return $this->has($factory->forEachSequence(...$parameters), $relationship);
        }

        return $this->has(
            $factory
                ->count(is_numeric($parameters[0] ?? null) ? (int) $parameters[0] : 1)
                ->state((is_callable($parameters[0] ?? null) || is_array($parameters[0] ?? null)) ? $parameters[0] : ($parameters[1] ?? [])),
            $relationship
        );
    }
}
