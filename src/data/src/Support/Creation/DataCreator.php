<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Creation;

use BackedEnum;
use DateTimeInterface;
use Hypervel\Container\Container as ConcreteContainer;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Hypervel\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Data\Attributes\AutoLazy;
use Hypervel\Data\Attributes\AutoWhenLoadedLazy;
use Hypervel\Data\Casts\Cast;
use Hypervel\Data\Casts\IterableItemCast;
use Hypervel\Data\Casts\Uncastable;
use Hypervel\Data\Contracts\BaseData;
use Hypervel\Data\Contracts\PropertyMorphableData;
use Hypervel\Data\CursorPaginatedDataCollection;
use Hypervel\Data\DataCollection;
use Hypervel\Data\Enums\CustomCreationMethodType;
use Hypervel\Data\Enums\DataPropertyOperation;
use Hypervel\Data\Exceptions\CannotCreateAbstractClass;
use Hypervel\Data\Exceptions\CannotCreateData;
use Hypervel\Data\Exceptions\CannotCreateDataCollectable;
use Hypervel\Data\Exceptions\CannotSetComputedValue;
use Hypervel\Data\Lazy;
use Hypervel\Data\Normalizers\Normalized\Normalized;
use Hypervel\Data\Normalizers\Normalized\UnknownProperty;
use Hypervel\Data\Optional;
use Hypervel\Data\PaginatedDataCollection;
use Hypervel\Data\Support\DataClass;
use Hypervel\Data\Support\DataClassRepository;
use Hypervel\Data\Support\DataConfig;
use Hypervel\Data\Support\DataMethod;
use Hypervel\Data\Support\DataMethodMatch;
use Hypervel\Data\Support\DataProperty;
use Hypervel\Data\Support\Types\NamedType;
use Hypervel\Data\Support\Types\Type;
use Hypervel\Data\Support\Validation\DataValidator;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Pagination\AbstractCursorPaginator;
use Hypervel\Pagination\AbstractPaginator;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\LazyCollection;
use ReflectionAttribute;
use Stringable;
use Traversable;
use UnitEnum;

use function array_diff_key;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_replace;
use function array_values;
use function count;
use function data_set;
use function get_debug_type;
use function Hypervel\Support\enum_try_from;
use function in_array;
use function is_a;
use function is_array;
use function is_int;
use function is_object;

/**
 * Creates data objects by filling, validating, and constructing them over one ConstructionState.
 *
 * Fill normalizes and prepares the input and records each decision that depends on the raw input:
 * selected union types, wire-key mappings, morph classes, automatic lazy and paginator sources, and
 * deferred named factories. Validation and construction read those records instead of deciding again
 * from normalized values. When a validation hook replaces a value, reconciliation prepares it again.
 *
 * Beneath a property with an explicit cast, validated input is still normalized and prepared, but named
 * factories and object construction wait until the cast declines the value.
 */
class DataCreator
{
    /** @var class-string-map<T of BaseData, CreationContext<T>> */
    protected array $defaultContexts = [];

    /**
     * The empty extensions each operation clones; it is never used directly.
     *
     * Cloning costs a fraction of a constructor call, which the direct creation path would otherwise pay
     * for every object.
     */
    protected readonly CreationExtensions $emptyExtensions;

    /**
     * Create a data creator.
     */
    public function __construct(
        protected readonly Container $container,
        protected readonly DataClassRepository $dataClasses,
        protected readonly DataConfig $config,
        protected readonly DataCollectableFactory $dataCollectables,
        protected readonly DataInstantiator $instantiator,
        protected readonly DataValidator $validator,
    ) {
        $this->emptyExtensions = new CreationExtensions($container, $config);
    }

    /**
     * Create a fresh construction factory for a data class.
     *
     * A given creation context supplies its options, but not its hooks, which belong to its own operation.
     *
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param null|CreationContext<BaseData> $creationContext
     * @return CreationContextFactory<TData>
     */
    public function factory(string $class, ?CreationContext $creationContext = null): CreationContextFactory
    {
        if ($creationContext !== null) {
            return (new CreationContextFactory($this, $this->config, $class))
                ->validationStrategy($creationContext->validationStrategy)
                ->withScenario($creationContext->scenario)
                ->withPropertyNameMapping($creationContext->mapPropertyNames)
                ->withoutMagicalCreation($creationContext->disableMagicalCreation)
                ->withOptionalValues($creationContext->useOptionalValues)
                ->ignoreMagicalMethod(...$creationContext->ignoredMagicalMethods)
                ->withCastCollection($creationContext->casts)
                ->withNormalizers(...$creationContext->normalizers);
        }

        $factory = new CreationContextFactory(
            $this,
            $this->config,
            $class,
            $this->defaultContexts[$class] ?? null,
        );

        $this->defaultContexts[$class] ??= $factory->get();

        return $factory;
    }

    /**
     * Create a data object through one fixed construction operation.
     *
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @return TData
     */
    public function create(
        string $class,
        CreationContext $context,
        mixed ...$payloads,
    ): BaseData {
        /** @var TData $data */
        $data = $this->execute($class, $context, $payloads);

        return $data;
    }

    /**
     * Validate a payload without casting or construction.
     *
     * @param class-string<BaseData> $class
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads
     * @return array<array-key, mixed>
     */
    public function validate(
        string $class,
        CreationContext $context,
        array $payloads,
    ): array {
        /** @var array<array-key, mixed> $validated */
        $validated = $this->execute($class, $context, $payloads);

        return $validated;
    }

    /**
     * Get validation rules for a payload without running the Validator.
     *
     * @param class-string<BaseData> $class
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads
     * @return array<array-key, list<array<int, mixed>|object|string>>
     */
    public function getValidationRules(
        string $class,
        CreationContext $context,
        array $payloads,
    ): array {
        /** @var array<array-key, list<array<int, mixed>|object|string>> $rules */
        $rules = $this->execute($class, $context, $payloads);

        return $rules;
    }

    /**
     * Resolve one deferred automatic lazy property.
     *
     * @param null|array<string, mixed> $castInputs
     * @internal
     */
    public function resolveAutoLazyProperty(
        string $propertyName,
        mixed $value,
        ConstructionState $state,
        ?AutoLazyReplayMode $replay,
        ?array $castInputs = null,
    ): mixed {
        $class = $state->nodeClass() ?? $state->context->dataClass;
        $property = $this->dataClasses->get($class)->properties[$propertyName];
        $extensions = clone $this->emptyExtensions;

        if ($replay !== null && ! $property->isFinishedValue($value)) {
            $wireKey = $state->originalKey($propertyName);
            $inputPath = $property->inputPath($wireKey);
            $this->fillResolvedProperty(
                $property,
                $inputPath,
                $value,
                $state,
                $extensions,
                false,
                false,
                $replay === AutoLazyReplayMode::Hook,
            );
            $value = $state->getValue($inputPath);
        }

        return $this->castProperty($property, $value, $state, $extensions, [], $castInputs);
    }

    /**
     * Collect data objects through one root operation.
     *
     * @template TValue
     * @template TCollectValue of BaseData
     * @template TModelValue of Model
     * @template TData of BaseData
     * @template TKey of array-key = array-key
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param null|AbstractCursorPaginator<TKey, TValue>|AbstractPaginator<TKey, TValue>|array<TKey, TValue>|Collection<TKey, TValue>|CursorPaginatedDataCollection<TKey, TCollectValue>|CursorPaginatorContract<TKey, TValue>|DataCollection<TKey, TCollectValue>|EloquentCollection<TKey, TModelValue>|Enumerable<TKey, TValue>|LazyCollection<TKey, TValue>|LengthAwarePaginatorContract<TKey, TValue>|PaginatedDataCollection<TKey, TCollectValue>|PaginatorContract<TKey, TValue>|Traversable<TKey, TValue> $items null collects an empty `$into` target
     * @param null|'array'|class-string $into
     * @return AbstractCursorPaginator<TKey, TData>|AbstractPaginator<TKey, TData>|array<TKey, TData>|CursorPaginatedDataCollection<TKey, TData>|CursorPaginatorContract<TKey, TData>|DataCollection<TKey, TData>|Enumerable<TKey, TData>|LengthAwarePaginatorContract<TKey, TData>|PaginatedDataCollection<TKey, TData>|PaginatorContract<TKey, TData>
     */
    public function collect(
        string $class,
        CreationContext $context,
        mixed $items,
        ?string $into = null,
    ): array|DataCollection|PaginatedDataCollection|CursorPaginatedDataCollection|Enumerable|AbstractPaginator|PaginatorContract|AbstractCursorPaginator|CursorPaginatorContract|LazyCollection|Collection {
        $shouldValidate = $this->validator->shouldValidate($context, [$items]);

        if ($items instanceof LazyCollection && ! $shouldValidate) {
            // @phpstan-ignore return.type (the lazy source keeps TKey even when intersected with paginator interfaces)
            return $this->collectLazy($class, $context, $items, $into);
        }

        // A missing collection with an explicit target collects as that empty target.
        $values = $items === null && $into !== null
            ? []
            : $this->dataCollectables->items($items);

        if ($values === null) {
            throw CannotCreateDataCollectable::create(
                get_debug_type($items),
                $into ?? 'inferred collection',
            );
        }

        return $this->collectEager(
            $class,
            $context,
            $items,
            $values,
            $into,
            $shouldValidate,
        );
    }

    /**
     * Create typed items through one internal collection operation.
     *
     * @internal
     *
     * @template TKey of array-key
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param null|array<TKey, mixed>|DataCollection<TKey, BaseData>|Enumerable<TKey, mixed> $items
     * @return Enumerable<TKey, TData>
     */
    public function collectItems(
        string $class,
        CreationContext $context,
        mixed $items,
    ): Enumerable {
        if ($items === null) {
            return new Collection;
        }

        $shouldValidate = $this->validator->shouldValidate($context, [$items]);

        if ($items instanceof LazyCollection && ! $shouldValidate) {
            return $this->deferCollectionItems($class, $context, $items);
        }

        $values = $this->dataCollectables->items($items);

        if ($values === null) {
            throw CannotCreateDataCollectable::create(
                get_debug_type($items),
                DataCollection::class,
            );
        }

        return new Collection($this->createEagerCollectionItems(
            $class,
            $context,
            $items,
            $values,
            $shouldValidate,
        ));
    }

    /**
     * Collect a deferred source without enumerating it.
     *
     * @template TKey of array-key
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param LazyCollection<TKey, mixed> $source
     * @return AbstractCursorPaginator<TKey, TData>|AbstractPaginator<TKey, TData>|array<TKey, TData>|CursorPaginatedDataCollection<TKey, TData>|CursorPaginatorContract<TKey, TData>|DataCollection<TKey, TData>|Enumerable<TKey, TData>|LengthAwarePaginatorContract<TKey, TData>|PaginatedDataCollection<TKey, TData>|PaginatorContract<TKey, TData>
     */
    protected function collectLazy(
        string $class,
        CreationContext $context,
        LazyCollection $source,
        ?string $into,
    ): array|DataCollection|PaginatedDataCollection|CursorPaginatedDataCollection|Enumerable|AbstractPaginator|PaginatorContract|AbstractCursorPaginator|CursorPaginatorContract|LazyCollection|Collection {
        $items = $this->deferCollectionItems($class, $context, $source);
        $methodSource = $this->dataCollectables->forMethodSource($class, $source, $items);
        $dataClass = $this->dataClasses->get($class);
        $match = $methodSource === null
            ? null
            : $this->matchNamedCollectionFactory($dataClass, $context, $methodSource, $into);

        return $match !== null
            ? $this->invokeNamedFactory($dataClass, ...$match)
            : $this->dataCollectables->forTarget($class, $source, $items, $into);
    }

    /**
     * Create a deferred item collection with one shared operation memo.
     *
     * @template TKey of array-key
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param LazyCollection<TKey, mixed> $source
     * @return LazyCollection<TKey, TData>
     */
    protected function deferCollectionItems(
        string $class,
        CreationContext $context,
        LazyCollection $source,
    ): LazyCollection {
        $extensions = clone $this->emptyExtensions;

        // Deferred traversal remains part of this root operation, so its resolved extensions stay shared.
        return $source->map(
            function (mixed $item) use ($class, $context, $extensions): BaseData {
                return $this->createUnvalidatedNode(
                    $class,
                    $context,
                    [$item],
                    $extensions,
                );
            },
        );
    }

    /**
     * Create one nested node without restarting root validation or authorization.
     *
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads caller keys remain meaningful until named factory matching
     * @return TData
     */
    protected function createUnvalidatedNode(
        string $class,
        CreationContext $context,
        array $payloads,
        CreationExtensions $extensions,
    ): BaseData {
        if (count($payloads) === 1) {
            $key = array_key_first($payloads);

            if ($payloads[$key] instanceof $class) {
                return $payloads[$key];
            }
        }

        $dataClass = $this->dataClasses->get($class);
        $payloads = $this->resolveFactoryPayloads($dataClass, $context, $payloads);

        if ($payloads instanceof BaseData) {
            // @phpstan-ignore return.type (named factories and direct creation enforce the class)
            return $payloads;
        }

        $direct = $this->tryCreateDirectArrayNode(
            $dataClass,
            $payloads,
            $context,
            $extensions,
            false,
            false,
        );

        if ($direct !== null) {
            // @phpstan-ignore return.type (named factories and direct creation enforce the class)
            return $direct;
        }

        $state = ConstructionState::create($context, $class);
        $this->fillGeneralNode(
            $dataClass,
            $payloads,
            $state,
            $extensions,
            false,
            false,
        );

        // Named factories, morph selection, instantiation, and after-creation hooks all enforce this class.
        /** @var TData $data */
        $data = $this->castAndInstantiateNode($state, $extensions);

        return $data;
    }

    /**
     * Collect an eager source through one Fill and validation graph.
     *
     * @template TKey of array-key
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param array<TKey, mixed> $values
     * @return AbstractCursorPaginator<TKey, TData>|AbstractPaginator<TKey, TData>|array<TKey, TData>|CursorPaginatedDataCollection<TKey, TData>|CursorPaginatorContract<TKey, TData>|DataCollection<TKey, TData>|Enumerable<TKey, TData>|LengthAwarePaginatorContract<TKey, TData>|PaginatedDataCollection<TKey, TData>|PaginatorContract<TKey, TData>
     */
    protected function collectEager(
        string $class,
        CreationContext $context,
        mixed $source,
        array $values,
        ?string $into,
        bool $shouldValidate,
    ): array|DataCollection|PaginatedDataCollection|CursorPaginatedDataCollection|Enumerable|AbstractPaginator|PaginatorContract|AbstractCursorPaginator|CursorPaginatorContract|LazyCollection|Collection {
        $items = $this->createEagerCollectionItems(
            $class,
            $context,
            $source,
            $values,
            $shouldValidate,
        );
        $methodSource = $this->dataCollectables->forMethodSource($class, $source, $items);
        $dataClass = $this->dataClasses->get($class);
        $match = $methodSource === null
            ? null
            : $this->matchNamedCollectionFactory($dataClass, $context, $methodSource, $into);

        return $match !== null
            ? $this->invokeNamedFactory($dataClass, ...$match)
            : $this->dataCollectables->forTarget($class, $source, $items, $into);
    }

    /**
     * Create every eager item through one Fill and validation graph.
     *
     * @template TKey of array-key
     * @template TData of BaseData
     *
     * @param class-string<TData> $class
     * @param CreationContext<BaseData> $context
     * @param array<TKey, mixed> $values
     * @return array<TKey, TData>
     */
    protected function createEagerCollectionItems(
        string $class,
        CreationContext $context,
        mixed $source,
        array $values,
        bool $shouldValidate,
    ): array {
        $request = $shouldValidate
            ? $this->validator->authorize($class, [$source])
            : null;
        $state = ConstructionState::create($context, $class);
        $extensions = clone $this->emptyExtensions;

        if ($source instanceof EloquentCollection) {
            $this->loadMissingRelations($class, $source);
        }

        $this->fillCollectionItems(
            $class,
            $values,
            $state,
            $extensions,
            $shouldValidate,
        );

        if ($shouldValidate && $context->beforeValidationHooks !== []) {
            $this->applyPayloadHooks(
                $class,
                $context->beforeValidationHooks,
                $state,
                $extensions,
                true,
                true,
                collection: true,
            );
        }

        if ($shouldValidate) {
            $compiled = $this->validator->compileCollection($state, $class);
            $this->validator->validate($state, $compiled, $request, $class);
        }

        if ($shouldValidate && $context->afterValidationHooks !== []) {
            $this->applyPayloadHooks(
                $class,
                $context->afterValidationHooks,
                $state,
                $extensions,
                false,
                false,
                collection: true,
            );
        }

        // Fill and construction preserve source keys and enforce the requested class at every object exit.
        /** @var array<TKey, TData> $items */
        $items = $this->castCollectionItems($class, $state, $extensions);

        return $items;
    }

    /**
     * Batch relations explicitly selected by data properties.
     *
     * @param class-string<BaseData> $class
     * @param EloquentCollection<array-key, *> $models
     */
    protected function loadMissingRelations(string $class, EloquentCollection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $model = $models->first();
        $relations = [];

        foreach ($this->dataClasses->get($class)->properties as $property) {
            if (! $property->loadRelation) {
                continue;
            }

            if (($relation = $property->resolveModelRelation($model)) !== null) {
                $relations[] = $relation;
            }
        }

        if ($relations !== []) {
            $models->loadMissing($relations);
        }
    }

    /**
     * Fill every eager root collection item into one construction state.
     *
     * @param class-string<BaseData> $class
     * @param array<array-key, mixed> $values
     */
    protected function fillCollectionItems(
        string $class,
        array $values,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
    ): void {
        foreach ($values as $key => $item) {
            if ($item instanceof $class) {
                $state->writeFinishedItemValue($key, $item);

                continue;
            }

            $state->writeItemValue($key, []);
            $state->enterItem($key);

            try {
                $direct = $this->fillNode(
                    $class,
                    [$item],
                    $state,
                    $extensions,
                    $shouldValidate,
                    $shouldValidate,
                );
            } finally {
                $state->leave();
            }

            if ($direct !== null) {
                $state->writeFinishedItemValue($key, $direct);
            }
        }
    }

    /**
     * Cast and instantiate every eager root collection item.
     *
     * @param class-string<BaseData> $class
     * @return array<array-key, BaseData>
     */
    protected function castCollectionItems(
        string $class,
        ConstructionState $state,
        CreationExtensions $extensions,
    ): array {
        $items = [];

        foreach ($state->payload() as $key => $item) {
            if ($item instanceof $class) {
                $items[$key] = $item;

                continue;
            }

            $state->enterItem($key);

            try {
                $items[$key] = $this->castAndInstantiateNode($state, $extensions);
            } finally {
                $state->leave();
            }
        }

        return $items;
    }

    /**
     * Run the fixed operation through its selected exit point.
     *
     * @param class-string<BaseData> $class
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads
     * @return array<array-key, mixed>|BaseData
     */
    protected function execute(
        string $class,
        CreationContext $context,
        array $payloads,
    ): BaseData|array {
        if ($context->mode === CreationMode::Create && count($payloads) === 1) {
            $key = array_key_first($payloads);

            if ($payloads[$key] instanceof $class) {
                return $payloads[$key];
            }
        }

        $shouldValidate = $context->mode !== CreationMode::Rules
            && $this->validator->shouldValidate($context, $payloads);
        $compilesRules = $shouldValidate || $context->mode === CreationMode::Rules;

        $extensions = clone $this->emptyExtensions;

        if ($context->mode === CreationMode::Create
            && count($payloads) === 1
            && ! $shouldValidate
            && ! $compilesRules
        ) {
            return $this->createUnvalidatedNode($class, $context, $payloads, $extensions);
        }

        $request = $shouldValidate
            ? $this->validator->authorize($class, $payloads)
            : null;

        $state = ConstructionState::create($context, $class);
        $direct = $this->fillNode(
            $class,
            $payloads,
            $state,
            $extensions,
            $shouldValidate,
            $compilesRules,
        );

        if ($direct !== null) {
            return $direct;
        }

        if ($compilesRules && $context->beforeValidationHooks !== []) {
            $this->applyPayloadHooks(
                $class,
                $context->beforeValidationHooks,
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
            );
        }

        if ($context->mode === CreationMode::Rules) {
            return $this->validator->compile($state)->rules;
        }

        if ($shouldValidate) {
            $compiled = $this->validator->compile($state);
            $this->validator->validate($state, $compiled, $request);
        }

        if ($shouldValidate && $context->afterValidationHooks !== []) {
            $this->applyPayloadHooks(
                $class,
                $context->afterValidationHooks,
                $state,
                $extensions,
                false,
                false,
                reconcile: $context->mode === CreationMode::Create,
            );
        }

        if ($context->mode === CreationMode::Validate) {
            return $state->payload();
        }

        return $this->castAndInstantiateNode($state, $extensions);
    }

    /**
     * Normalize and fill one data node into the root construction state.
     *
     * Factory matching consumes caller keys. Every later source-indexed operation receives a list.
     *
     * @param class-string<BaseData> $class
     * @param array<array-key, mixed> $payloads caller keys remain meaningful until named factory matching
     */
    protected function fillNode(
        string $class,
        array $payloads,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): ?BaseData {
        $dataClass = $this->dataClasses->get($class);

        if ($state->executionDeferred()) {
            // Beneath a cast-owned value, the input is prepared and validated as usual, while a matching named
            // factory waits to run with the input it matched until the cast declines. A match is no exemption
            // from validation.
            $match = $this->matchNamedFactory($dataClass, $state->context, $payloads);
            $filled = $this->fillGeneralNode(
                $dataClass,
                array_values($payloads),
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
            );

            if ($filled && $match !== null) {
                $state->recordNamedFactory($dataClass, ...$match);
            }

            return null;
        }

        $payloads = $this->resolveFactoryPayloads($dataClass, $state->context, $payloads);

        if ($payloads instanceof BaseData) {
            return $payloads;
        }

        $direct = $this->tryCreateDirectArrayNode(
            $dataClass,
            $payloads,
            $state->context,
            $extensions,
            $shouldValidate,
            $compilesRules,
        );

        if ($direct !== null) {
            return $direct;
        }

        $this->fillGeneralNode(
            $dataClass,
            $payloads,
            $state,
            $extensions,
            $shouldValidate,
            $compilesRules,
        );

        return null;
    }

    /**
     * Fill one post-factory value through the general construction path.
     *
     * @param list<mixed> $payloads
     * @return bool false when nested input could not be read and was kept as given
     */
    protected function fillGeneralNode(
        DataClass $dataClass,
        array $payloads,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): bool {
        $class = $dataClass->name;
        $normalizers = $extensions->normalizers($dataClass, $state->context);
        $payloads = $payloads === [] ? [[]] : $payloads;
        $sources = [];
        // Requests read by fixed handling, keyed by source position, check unknown fields against their body.
        $fixedRequests = [];

        foreach ($payloads as $payload) {
            $source = SourceResolver::normalize($payload, $normalizers);

            if ($source === null && $payload instanceof Request) {
                $fixedRequests[count($sources)] = $payload;
            }

            $source ??= SourceResolver::resolve($payload);

            if ($source === null) {
                // Nested input Fill cannot read stays as given, so validation reports it. Beneath a cast,
                // the cast or a named factory may still read it.
                if ($state->executionDeferred() || ($compilesRules && $state->depth() > 0)) {
                    $state->writeNodeValue($payload);

                    return false;
                }

                throw CannotCreateData::noNormalizerFound($class, $payload);
            }

            $sources[] = $source;
        }

        $propertySources = $sources;
        $resolvedProperties = $this->resolveProperties($dataClass, $propertySources, $state->context, $compilesRules);

        if ($state->context->prepareDataHooks !== []) {
            $input = $this->prepareDataInput($dataClass, $propertySources, $resolvedProperties, $state->context, $compilesRules);

            foreach ($state->context->prepareDataHooks as $hook) {
                $input = $hook($input);
            }

            $propertySources = [$input];
            $resolvedProperties = $this->resolveProperties($dataClass, $propertySources, $state->context, $compilesRules);
        }

        $class = $this->resolveMorphClass($dataClass, $resolvedProperties, $compilesRules);

        if ($class !== $dataClass->name) {
            $dataClass = $this->dataClasses->get($class);
            $resolvedProperties = $this->resolveProperties($dataClass, $propertySources, $state->context, $compilesRules);
        }

        if ($dataClass->hasLifecycleMethod('prepareForPipeline')) {
            $propertySources = $this->prepareSourcesForPipeline($dataClass, $propertySources, $state->context, $compilesRules);
            $resolvedProperties = $this->resolveProperties($dataClass, $propertySources, $state->context, $compilesRules);
        }

        if ($compilesRules) {
            // Rules may read undeclared input, such as a confirmation field or a condition.
            $state->writeNodeInput($this->mergeArraySources($propertySources));
        }

        $state->setNodeClass($class);

        if ($shouldValidate && $dataClass->failOnUnknownFields) {
            $unknownInputSources = $sources;

            foreach ($fixedRequests as $index => $request) {
                $unknownInputSources[$index] = $request->isJson() ? $request->json()->all() : $request->request->all();
            }

            $state->recordUnknownInput(
                $this->mergeSources($dataClass, $unknownInputSources, $state->context, $compilesRules),
            );
        }

        // Checked here so the common path, with no constructor inputs, skips the call.
        if ($dataClass->constructorInputs !== []) {
            $this->fillConstructorInputs($dataClass, $propertySources, $state);
        }

        $this->fillResolvedProperties(
            $dataClass,
            $resolvedProperties,
            $sources,
            $payloads,
            $state,
            $extensions,
            $shouldValidate,
            $compilesRules,
            false,
        );

        return true;
    }

    /**
     * Create one fixed array node without entering the general Fill path.
     *
     * The complete node is checked before conversion so a later miss cannot repeat a
     * nested factory, hook, or constructor when the caller enters general Fill.
     *
     * @param array<array-key, mixed> $payloads
     * @param CreationContext<BaseData> $context
     */
    protected function tryCreateDirectArrayNode(
        DataClass $dataClass,
        array $payloads,
        CreationContext $context,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): ?BaseData {
        if ($context->mode !== CreationMode::Create
            || $shouldValidate
            || $compilesRules
            || $dataClass->creationRecipe === null
            || count($payloads) !== 1
            || $context->normalizers !== []
            || $context->casts !== []
            || $context->prepareDataHooks !== []
            || $context->beforeCreationHooks !== []
            || $context->afterCreationHooks !== []) {
            return null;
        }

        $payload = $payloads[array_key_first($payloads)];

        if (! is_array($payload)) {
            return null;
        }

        $properties = [];
        $conversions = [];
        $requiresOrdinaryInstantiation = false;

        foreach ($dataClass->creationRecipe->properties as $property) {
            $mappedKey = $this->propertyInputKey($property, $context);

            // This recipe only accepts arrays, so one-segment paths do not need SourceReader's Normalized branch.
            $value = $context->mapPropertyNames
                && $property->inputMappedPath !== null
                && count($property->inputMappedPath) > 1
                    ? SourceReader::read($payload, $property->inputMappedPath, $property)
                    : (array_key_exists($mappedKey, $payload)
                        ? $payload[$mappedKey]
                        : UnknownProperty::create());

            if ($value instanceof UnknownProperty && $mappedKey !== $property->name) {
                $value = array_key_exists($property->name, $payload)
                    ? $payload[$property->name]
                    : UnknownProperty::create();
            }

            if ($value instanceof UnknownProperty) {
                // Computed values are assigned by the class and never enter construction input.
                if ($property->computed) {
                    continue;
                }

                // Absent properties outside the constructor are resolved after construction, keeping any value it assigned.
                if ($property->hasDefaultValue || ! $property->isConstructorParameter) {
                    continue;
                }

                if ($property->type->isOptional && ($context->useOptionalValues || ! $property->type->isNullable)) {
                    $properties[$property->name] = Optional::create();

                    continue;
                }

                if ($property->type->isNullable) {
                    $properties[$property->name] = null;

                    continue;
                }

                $requiresOrdinaryInstantiation = true;

                continue;
            }

            if ($property->computed) {
                if ($this->config->ignoreComputedPropertyInput) {
                    continue;
                }

                throw CannotSetComputedValue::create($property);
            }

            if ($value === null || $value instanceof Optional) {
                $properties[$property->name] = $value;

                continue;
            }

            // Null and Optional values exited above, so DataType's wrapper checks are redundant here.
            if (! $property->type->type->acceptsValue($value)) {
                $operation = $property->constructionOperation;

                if ($operation === DataPropertyOperation::Copy) {
                    return null;
                }

                $conversions[] = [$property, $value, $operation];

                continue;
            }

            $properties[$property->name] = $value;
        }

        foreach ($conversions as [$property, $value, $operation]) {
            // Targetless families compile to Copy and return before reaching conversion.
            $target = $property->constructionTarget;
            $properties[$property->name] = match ($operation) {
                // @phpstan-ignore argument.type (the operation fixes the target's kind)
                DataPropertyOperation::Builtin => ValueCaster::castBuiltin($target, $value),
                // @phpstan-ignore argument.type (the operation fixes the target's kind)
                DataPropertyOperation::Enum => ValueCaster::castEnum($target, $value, $property),
                // @phpstan-ignore argument.type (the operation fixes the target's kind)
                DataPropertyOperation::Date => ValueCaster::castDate($target, $value, $context),
                DataPropertyOperation::Data => $this->createUnvalidatedNode(
                    // @phpstan-ignore argument.type (the operation fixes the target's kind)
                    $target,
                    $context,
                    [$value],
                    $extensions,
                ),
            };
        }

        return $dataClass->directConstructorInstantiation && ! $requiresOrdinaryInstantiation
            ? $this->instantiator->instantiateDirect($dataClass, $properties)
            : $this->instantiator->instantiate($dataClass, $properties, $context->useOptionalValues);
    }

    /**
     * Fill one node introduced or changed by a validation payload hook.
     *
     * @param class-string<BaseData> $class
     */
    protected function fillHookNode(
        string $class,
        mixed $payload,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): ?BaseData {
        $dataClass = $this->dataClasses->get($class);
        $deferred = $state->executionDeferred();
        $match = $this->matchNamedFactory($dataClass, $state->context, [$payload]);

        if ($match !== null && ! $deferred) {
            return $this->invokeNamedObjectFactory($dataClass, ...$match);
        }

        $source = SourceResolver::resolve($payload);

        if ($source === null) {
            // Nested input Fill cannot read stays as given, so validation reports it. Beneath a cast,
            // the cast or a named factory may still read it.
            if ($deferred || ($compilesRules && $state->depth() > 0)) {
                $state->writeNodeValue($payload);

                return null;
            }

            throw CannotCreateData::noNormalizerFound($class, $payload);
        }

        if ($match !== null) {
            $state->recordNamedFactory($dataClass, ...$match);
        }
        $resolvedProperties = $this->resolveProperties($dataClass, [$source], $state->context, $compilesRules);
        $class = $this->resolveMorphClass($dataClass, $resolvedProperties, $compilesRules);

        if ($class !== $dataClass->name) {
            $dataClass = $this->dataClasses->get($class);
            $resolvedProperties = $this->resolveProperties($dataClass, [$source], $state->context, $compilesRules);
        }

        if ($compilesRules && is_array($source)) {
            $state->writeNodeInput($source);
        }

        $state->setNodeClass($class);
        $this->fillConstructorInputs($dataClass, [$source], $state);
        $this->fillResolvedProperties(
            $dataClass,
            $resolvedProperties,
            [$source],
            [$payload],
            $state,
            $extensions,
            $shouldValidate,
            $compilesRules,
            true,
        );

        return null;
    }

    /**
     * Write the raw input of constructor parameters that have no public data property.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     */
    protected function fillConstructorInputs(DataClass $dataClass, array $sources, ConstructionState $state): void
    {
        foreach ($dataClass->constructorInputs as $input) {
            // Later sources win; normalized sources such as models provide only declared properties.
            for ($index = count($sources) - 1; $index >= 0; --$index) {
                if (is_array($sources[$index]) && array_key_exists($input, $sources[$index])) {
                    $state->writePropertyValue([$input], $sources[$index][$input]);

                    break;
                }
            }
        }
    }

    /**
     * Write one resolved data node and recursively fill its declared children.
     *
     * @param array<string, array{array-key, mixed}> $resolvedProperties
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param list<mixed> $payloads
     */
    protected function fillResolvedProperties(
        DataClass $dataClass,
        array $resolvedProperties,
        array $sources,
        array $payloads,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
        bool $fromValidationHook,
    ): void {
        $contextualParameters = $dataClass->contextualParameters;
        $contextualValues = null;

        if ($compilesRules && $contextualParameters !== []) {
            // Promoted contextual values are validated with the object, so they are resolved once here and replace
            // any input. Constructor-only parameters are not validated and stay with construction.
            $promoted = array_keys(array_intersect_key($contextualParameters, $dataClass->properties));

            if ($promoted !== []) {
                $contextualValues = $this->instantiator->resolveContextualParameters($dataClass, $promoted);
                $state->markContextualValuesPrepared();
            }
        }

        foreach ($dataClass->properties as $property) {
            [$wireKey, $value] = $resolvedProperties[$property->name];
            $state->recordMapping($property->name, $wireKey);

            if (isset($contextualParameters[$property->name])) {
                if ($contextualValues === null) {
                    continue;
                }

                $value = $contextualValues[$property->name];
            }

            $inputPath = $property->inputPath($wireKey);
            $autoLazySource = null;

            if ($property->autoLazy !== null) {
                $autoLazySource = $this->resolveAutoLazySource(
                    $property,
                    $sources,
                    $payloads,
                    $state->context,
                    $compilesRules,
                );
                $state->recordAutoLazy($property->name, $autoLazySource);
            }

            if ($value instanceof UnknownProperty) {
                if ($property->autoLazy !== null
                    && $this->requiresAutoLazyReplay($property, $state->context, $extensions)
                    && ($property->hasDefaultValue || $this->isAutoWhenLoaded($property))
                ) {
                    $state->recordAutoLazy(
                        $property->name,
                        $autoLazySource,
                        $fromValidationHook
                            ? AutoLazyReplayMode::Hook
                            : AutoLazyReplayMode::Normal,
                    );
                }

                continue;
            }

            if ($property->computed) {
                if ($this->config->ignoreComputedPropertyInput) {
                    continue;
                }

                throw CannotSetComputedValue::create($property);
            }

            if ($property->isFinishedValue($value)) {
                $state->writeFinishedPropertyValue($inputPath, $value);

                continue;
            }

            if ($property->autoLazy !== null
                && (! $compilesRules || ! $property->validate)
                && $this->requiresAutoLazyReplay($property, $state->context, $extensions)
                && $value !== null
                && ! $value instanceof Optional
                && ! $value instanceof Lazy
            ) {
                $state->recordAutoLazy(
                    $property->name,
                    $autoLazySource,
                    $fromValidationHook
                        ? AutoLazyReplayMode::Hook
                        : AutoLazyReplayMode::Normal,
                );
                $state->writePropertyValue($inputPath, $value);

                continue;
            }

            $this->fillResolvedProperty(
                $property,
                $inputPath,
                $value,
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
                $fromValidationHook,
            );
        }
    }

    /**
     * Write one resolved property and recursively fill its declared children.
     *
     * @param non-empty-list<array-key> $inputPath
     */
    protected function fillResolvedProperty(
        DataProperty $property,
        array $inputPath,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
        bool $fromValidationHook,
    ): void {
        if ($compilesRules
            && $property->type->isDataRelated
            && ! $state->executionDeferred()
            && $this->isCastOwned($property, $state->context, $extensions)
        ) {
            // Rules beneath a cast check the value's prepared input, so the value is filled as usual,
            // but named factories and constructors wait until the cast declines.
            $state->setExecutionDeferred(true);

            try {
                $this->fillResolvedProperty(
                    $property,
                    $inputPath,
                    $value,
                    $state,
                    $extensions,
                    $shouldValidate,
                    $compilesRules,
                    $fromValidationHook,
                );
            } finally {
                $state->setExecutionDeferred(false);
            }

            return;
        }

        // Every property passes through here, so the common cases avoid the selection and cast lookups.
        if ($property->type->recordsSelectedType) {
            $selectedType = $this->selectType($property, $value, $state);
            $dataIterable = $selectedType?->kind->isDataCollectable() ? $selectedType : null;
            $typedIterable = $dataIterable === null && $selectedType?->iterableItemType !== null ? $selectedType : null;
        } else {
            $dataIterable = $property->type->getDataCollectableType();
            $typedIterable = $dataIterable === null ? $property->type->getNonDataIterableType() : null;
        }

        if ($dataIterable !== null || $typedIterable !== null) {
            $this->retainPaginatorSource(
                $property,
                $dataIterable ?? $typedIterable,
                $value,
                $inputPath,
                $state,
            );
        }

        if (! $compilesRules
            && $property->type->isDataRelated
            && $this->isCastOwned($property, $state->context, $extensions)
        ) {
            // Without validation, the cast receives the value exactly as given.
            $state->writePropertyValue($inputPath, $value);

            return;
        }

        if ($dataIterable !== null && $value instanceof LazyCollection) {
            if (! $compilesRules) {
                $state->writePropertyValue($inputPath, $value);

                return;
            }

            $value = $value->all();
        }

        if ($dataIterable !== null && $value instanceof EloquentCollection) {
            /** @var class-string<BaseData> $itemDataClass */
            $itemDataClass = $dataIterable->dataClass;
            $this->loadMissingRelations($itemDataClass, $value);
        }

        $iterableValues = $dataIterable === null ? null : $this->iterableValues($value);

        if ($dataIterable !== null && $iterableValues !== null) {
            /** @var class-string<BaseData> $itemDataClass */
            $itemDataClass = $dataIterable->dataClass;
            $state->writePropertyValue($inputPath, []);
            $state->enterProperty($property->name, $inputPath);

            try {
                foreach ($iterableValues as $key => $item) {
                    if ($item instanceof $itemDataClass) {
                        $state->writeFinishedItemValue($key, $item);

                        continue;
                    }

                    $state->writeItemValue($key, []);
                    $state->enterItem($key);

                    try {
                        $direct = $fromValidationHook
                            ? $this->fillHookNode(
                                $itemDataClass,
                                $item,
                                $state,
                                $extensions,
                                $shouldValidate,
                                $compilesRules,
                            )
                            : $this->fillNode(
                                $itemDataClass,
                                [$item],
                                $state,
                                $extensions,
                                $shouldValidate,
                                $compilesRules,
                            );
                    } finally {
                        $state->leave();
                    }

                    if ($direct !== null) {
                        $state->writeFinishedItemValue($key, $direct);
                    }
                }
            } finally {
                $state->leave();
            }

            return;
        }

        $nestedDataClass = $property->type->getDataObjectClass();

        if ($nestedDataClass !== null
            && $value !== null
            && ! $value instanceof Optional
            && ! $property->type->acceptsValue($value)
        ) {
            $state->writePropertyValue($inputPath, []);
            $state->enterProperty($property->name, $inputPath);

            try {
                $direct = $fromValidationHook
                    ? $this->fillHookNode(
                        $nestedDataClass,
                        $value,
                        $state,
                        $extensions,
                        $shouldValidate,
                        $compilesRules,
                    )
                    : $this->fillNode(
                        $nestedDataClass,
                        [$value],
                        $state,
                        $extensions,
                        $shouldValidate,
                        $compilesRules,
                    );
            } finally {
                $state->leave();
            }

            if ($direct !== null) {
                $state->writeFinishedPropertyValue($inputPath, $direct);
            }

            return;
        }

        $state->writePropertyValue($inputPath, $value);
    }

    /**
     * Apply one root payload-hook stage and reconcile changed selections.
     *
     * @param class-string<BaseData> $class
     * @param list<callable> $hooks
     */
    protected function applyPayloadHooks(
        string $class,
        array $hooks,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
        bool $reconcile = true,
        bool $collection = false,
    ): void {
        $previousPayload = $state->payload();
        $payload = $previousPayload;

        foreach ($hooks as $hook) {
            $payload = $hook($payload);
        }

        if ($payload === $previousPayload) {
            return;
        }

        $state->replacePayload($payload);

        if ($reconcile) {
            if ($collection) {
                $this->reconcileCollection(
                    $class,
                    $previousPayload,
                    $payload,
                    $state,
                    $extensions,
                    $shouldValidate,
                    $compilesRules,
                );
            } else {
                $this->reconcileNode(
                    $class,
                    $previousPayload,
                    $payload,
                    $state,
                    $extensions,
                    $shouldValidate,
                    $compilesRules,
                );
            }
        }
    }

    /**
     * Reconcile changed eager root collection items.
     *
     * @param class-string<BaseData> $class
     * @param array<array-key, mixed> $previousPayload
     * @param array<array-key, mixed> $payload
     */
    protected function reconcileCollection(
        string $class,
        array $previousPayload,
        array $payload,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): void {
        foreach ($payload as $key => $item) {
            $previousItem = $previousPayload[$key] ?? UnknownProperty::create();

            if ($item === $previousItem) {
                continue;
            }

            if ($item instanceof $class) {
                $state->enterItem($key);

                try {
                    $state->resetNodeStructure();
                } finally {
                    $state->leave();
                }

                $state->writeFinishedItemValue($key, $item);

                continue;
            }

            if (is_array($previousItem) && is_array($item)) {
                $state->enterItem($key);

                try {
                    if ($state->nodeClass() !== null) {
                        $this->reconcileNode(
                            $class,
                            $previousItem,
                            $item,
                            $state,
                            $extensions,
                            $shouldValidate,
                            $compilesRules,
                        );

                        continue;
                    }
                } finally {
                    $state->leave();
                }
            }

            $state->writeItemValue($key, []);
            $state->enterItem($key);

            try {
                $state->resetNodeStructure();
                $direct = $this->fillHookNode(
                    $class,
                    $item,
                    $state,
                    $extensions,
                    $shouldValidate,
                    $compilesRules,
                );
            } finally {
                $state->leave();
            }

            if ($direct !== null) {
                $state->writeFinishedItemValue($key, $direct);
            }
        }
    }

    /**
     * Reconcile one changed assembled data node without replaying prepare hooks.
     *
     * @param class-string<BaseData> $declaredClass
     * @param array<array-key, mixed> $previousPayload
     * @param array<array-key, mixed> $payload
     */
    protected function reconcileNode(
        string $declaredClass,
        array $previousPayload,
        array $payload,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): void {
        $declaredDataClass = $this->dataClasses->get($declaredClass);
        $declaredProperties = $this->resolveProperties(
            $declaredDataClass,
            [$payload],
            $state->context,
            $compilesRules,
        );
        $class = $this->resolveMorphClass($declaredDataClass, $declaredProperties, $compilesRules);
        $previousClass = $state->nodeClass() ?? $declaredClass;

        if ($class !== $previousClass) {
            $dataClass = $this->dataClasses->get($class);
            $resolvedProperties = $class === $declaredClass
                ? $declaredProperties
                : $this->resolveProperties($dataClass, [$payload], $state->context, $compilesRules);
            $state->resetNodeStructure();
            $state->setNodeClass($class);
            $this->rematchDeferredFactory($declaredDataClass, $payload, $state);
            $this->fillResolvedProperties(
                $dataClass,
                $resolvedProperties,
                [$payload],
                [$payload],
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
                true,
            );

            return;
        }

        $this->rematchDeferredFactory($declaredDataClass, $payload, $state);
        $dataClass = $this->dataClasses->get($class);
        $resolvedProperties = $class === $declaredClass
            ? $declaredProperties
            : $this->resolveProperties($dataClass, [$payload], $state->context, $compilesRules);
        $contextualParameters = $dataClass->contextualParameters;
        $contextualPrepared = $contextualParameters !== [] && $state->contextualValuesPrepared();

        foreach ($dataClass->properties as $property) {
            $previousWireKey = $state->originalKey($property->name);
            $previousInputPath = $property->inputPath($previousWireKey);
            $previousValue = SourceReader::read($previousPayload, $previousInputPath, $property);

            if (isset($contextualParameters[$property->name])) {
                // A prepared contextual value keeps its pre-hook value, including its absence after validation
                // excluded it, so a hook can neither replace nor restore it.
                if ($contextualPrepared
                    && SourceReader::read($payload, $previousInputPath, $property) !== $previousValue
                ) {
                    $previousValue instanceof UnknownProperty
                        ? $state->forgetPropertyValue($previousInputPath)
                        : $state->writePropertyValue($previousInputPath, $previousValue);
                }

                continue;
            }

            [$wireKey, $value] = $resolvedProperties[$property->name];

            if ($wireKey !== $previousWireKey) {
                $state->replaceMapping($property->name, $wireKey);
            }

            if ($value === $previousValue) {
                continue;
            }

            if (! $value instanceof UnknownProperty && $property->computed) {
                if ($this->config->ignoreComputedPropertyInput) {
                    continue;
                }

                throw CannotSetComputedValue::create($property);
            }

            $this->reconcileProperty(
                $property,
                $previousValue,
                $value,
                $wireKey,
                $payload,
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
            );
        }
    }

    /**
     * Match the named factory again for a node beneath a cast whose input a validation hook replaced.
     *
     * A recorded match holds the earlier input, so it no longer describes the node.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function rematchDeferredFactory(DataClass $dataClass, array $payload, ConstructionState $state): void
    {
        if (! $state->executionDeferred()) {
            return;
        }

        $state->forgetNamedFactory();
        $match = $this->matchNamedFactory($dataClass, $state->context, [$payload]);

        if ($match !== null) {
            $state->recordNamedFactory($dataClass, ...$match);
        }
    }

    /**
     * Reconcile one changed property selection.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function reconcileProperty(
        DataProperty $property,
        mixed $previousValue,
        mixed $value,
        string|int $wireKey,
        array $payload,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): void {
        if ($compilesRules
            && $property->type->isDataRelated
            && ! $state->executionDeferred()
            && $this->isCastOwned($property, $state->context, $extensions)
        ) {
            // As in Fill, a replaced value beneath a cast is prepared for its rules, but nothing runs until the cast declines.
            $state->setExecutionDeferred(true);

            try {
                $this->reconcileProperty(
                    $property,
                    $previousValue,
                    $value,
                    $wireKey,
                    $payload,
                    $state,
                    $extensions,
                    $shouldValidate,
                    $compilesRules,
                );
            } finally {
                $state->setExecutionDeferred(false);
            }

            return;
        }

        $inputPath = $property->inputPath($wireKey);
        $autoLazySource = null;

        if ($property->autoLazy !== null) {
            $autoLazySource = $this->resolveAutoLazySource(
                $property,
                [$payload],
                [$payload],
                $state->context,
                $compilesRules,
            );
            $state->recordAutoLazy($property->name, $autoLazySource);
        }

        if ($property->type->recordsSelectedType) {
            $selectedType = $this->selectType($property, $value, $state);
            $dataIterable = $selectedType?->kind->isDataCollectable() ? $selectedType : null;
            $typedIterable = $dataIterable === null && $selectedType?->iterableItemType !== null ? $selectedType : null;

            // A changed union value may select another type, so its children are rebuilt.
            $state->clearChildStructure($property->name);
            $previousValue = UnknownProperty::create();
        } else {
            $dataIterable = $property->type->getDataCollectableType();
            $typedIterable = $dataIterable === null ? $property->type->getNonDataIterableType() : null;
        }

        if ($property->autoLazy !== null
            && (! $compilesRules || ! $property->validate)
            && $this->requiresAutoLazyReplay($property, $state->context, $extensions)
            && (
                ($value instanceof UnknownProperty
                    && ($property->hasDefaultValue || $this->isAutoWhenLoaded($property)))
                || ($value !== null
                    && ! $value instanceof UnknownProperty
                    && ! $value instanceof Optional
                    && ! $value instanceof Lazy
                    && ! $property->isFinishedValue($value))
            )
        ) {
            $state->clearChildStructure($property->name);
            $state->recordAutoLazy(
                $property->name,
                $autoLazySource,
                AutoLazyReplayMode::Hook,
            );

            return;
        }

        if ($dataIterable !== null || $typedIterable !== null) {
            $this->retainPaginatorSource(
                $property,
                $dataIterable ?? $typedIterable,
                $value,
                $inputPath,
                $state,
            );
        }

        if (! $compilesRules && $this->isCastOwned($property, $state->context, $extensions)) {
            // Without validation, the cast receives the hook's value exactly as given.
            $state->clearChildStructure($property->name);

            if ($property->isFinishedValue($value)) {
                $state->writeFinishedPropertyValue($inputPath, $value);
            }

            return;
        }

        if ($dataIterable !== null) {
            $this->reconcileDataIterable(
                $property,
                $dataIterable,
                $previousValue,
                $value,
                $inputPath,
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
            );

            return;
        }

        $nestedDataClass = $property->type->getDataObjectClass();

        if ($nestedDataClass === null) {
            return;
        }

        if ($value instanceof UnknownProperty
            || $value === null
            || $value instanceof Optional
            || $property->type->acceptsValue($value)
        ) {
            $state->clearChildStructure($property->name);

            if ($value instanceof BaseData) {
                $state->writeFinishedPropertyValue($inputPath, $value);
            }

            return;
        }

        if (is_array($previousValue) && is_array($value)) {
            $state->enterProperty($property->name, $inputPath);

            try {
                if ($state->nodeClass() !== null) {
                    $this->reconcileNode(
                        $nestedDataClass,
                        $previousValue,
                        $value,
                        $state,
                        $extensions,
                        $shouldValidate,
                        $compilesRules,
                    );

                    return;
                }
            } finally {
                $state->leave();
            }
        }

        $state->clearChildStructure($property->name);
        $state->writePropertyValue($inputPath, []);
        $state->enterProperty($property->name, $inputPath);

        try {
            $state->resetNodeStructure();
            $direct = $this->fillHookNode(
                $nestedDataClass,
                $value,
                $state,
                $extensions,
                $shouldValidate,
                $compilesRules,
            );
        } finally {
            $state->leave();
        }

        if ($direct !== null) {
            $state->writeFinishedPropertyValue($inputPath, $direct);
        }
    }

    /**
     * Reconcile one changed typed data iterable.
     *
     * @param non-empty-list<array-key> $inputPath
     */
    protected function reconcileDataIterable(
        DataProperty $property,
        NamedType $type,
        mixed $previousValue,
        mixed $value,
        array $inputPath,
        ConstructionState $state,
        CreationExtensions $extensions,
        bool $shouldValidate,
        bool $compilesRules,
    ): void {
        if ($property->isFinishedValue($value)) {
            $state->clearChildStructure($property->name);
            $state->writeFinishedPropertyValue($inputPath, $value);

            return;
        }

        if ($value instanceof LazyCollection) {
            if (! $compilesRules) {
                $state->clearChildStructure($property->name);

                return;
            }

            $value = $value->all();
            $state->writePropertyValue($inputPath, $value);
        }

        $values = $this->iterableValues($value);

        if ($values === null) {
            $state->clearChildStructure($property->name);

            return;
        }

        $previousValues = $this->iterableValues($previousValue) ?? [];
        /** @var class-string<BaseData> $itemDataClass */
        $itemDataClass = $type->dataClass;
        $state->enterProperty($property->name, $inputPath);

        try {
            foreach ($values as $key => $item) {
                $previousItem = $previousValues[$key] ?? UnknownProperty::create();

                if ($item === $previousItem) {
                    continue;
                }

                if ($item instanceof $itemDataClass) {
                    $state->enterItem($key);

                    try {
                        $state->resetNodeStructure();
                    } finally {
                        $state->leave();
                    }

                    $state->writeFinishedItemValue($key, $item);

                    continue;
                }

                if (is_array($previousItem) && is_array($item)) {
                    $state->enterItem($key);

                    try {
                        if ($state->nodeClass() !== null) {
                            $this->reconcileNode(
                                $itemDataClass,
                                $previousItem,
                                $item,
                                $state,
                                $extensions,
                                $shouldValidate,
                                $compilesRules,
                            );

                            continue;
                        }
                    } finally {
                        $state->leave();
                    }
                }

                $state->writeItemValue($key, []);
                $state->enterItem($key);

                try {
                    $state->resetNodeStructure();
                    $direct = $this->fillHookNode(
                        $itemDataClass,
                        $item,
                        $state,
                        $extensions,
                        $shouldValidate,
                        $compilesRules,
                    );
                } finally {
                    $state->leave();
                }

                if ($direct !== null) {
                    $state->writeFinishedItemValue($key, $direct);
                }
            }
        } finally {
            $state->leave();
        }
    }

    /**
     * Cast and instantiate the node at the current construction path.
     */
    protected function castAndInstantiateNode(
        ConstructionState $state,
        CreationExtensions $extensions,
    ): BaseData {
        // A named factory that matched beneath a cast runs only now, after that cast declined.
        $namedFactory = $state->namedFactory();

        if ($namedFactory !== null) {
            return $this->invokeNamedObjectFactory(...$namedFactory);
        }

        $class = $state->nodeClass() ?? $state->context->dataClass;
        $dataClass = $this->dataClasses->get($class);

        // Validation keeps an unresolved morph for its rules; one that passed still cannot be created.
        if ($dataClass->isAbstract) {
            throw CannotCreateAbstractClass::morphClassWasNotResolved($class);
        }

        $properties = [];
        // The declared values given to user casts, built on the first one that needs them.
        $castInputs = null;
        $contextualParameters = $dataClass->contextualParameters;
        // Prepared contextual values were filled and validated with the node, so they are cast from its state.
        $contextualPrepared = $contextualParameters !== [] && $state->contextualValuesPrepared();

        foreach ($dataClass->properties as $property) {
            $contextual = isset($contextualParameters[$property->name]);

            if ($property->computed || ($contextual && ! $contextualPrepared)) {
                continue;
            }

            $wireKey = $state->originalKey($property->name);
            $inputPath = $property->inputPath($wireKey);
            $value = $state->read($inputPath);

            if ($value instanceof UnknownProperty) {
                if ($contextual) {
                    // Validation excluded the value. The container would resolve an absent contextual parameter
                    // again, so the ordinary missing value is passed explicitly.
                    $properties[$property->name] = match (true) {
                        $property->hasDefaultValue => $this->propertyDefaultValue($dataClass, $property),
                        $property->type->isOptional
                            && ($state->context->useOptionalValues || ! $property->type->isNullable) => Optional::create(),
                        $property->type->isNullable => null,
                        default => throw CannotCreateData::propertyMissing($dataClass, $property),
                    };

                    continue;
                }

                if ($property->autoLazy !== null && $property->hasDefaultValue) {
                    $value = $castInputs !== null && array_key_exists($property->name, $castInputs)
                        ? $castInputs[$property->name]
                        : $this->propertyDefaultValue($dataClass, $property);
                    $state->writePropertyValue($inputPath, $value);
                    $properties[$property->name] = $this->buildAutoLazy(
                        $property,
                        $property->autoLazy,
                        $value,
                        $state,
                        $extensions,
                        $properties,
                        $castInputs,
                    );

                    if ($castInputs !== null) {
                        $castInputs[$property->name] = $properties[$property->name];
                    }

                    continue;
                }

                if ($property->autoLazy !== null && $this->isAutoWhenLoaded($property)) {
                    $properties[$property->name] = $this->buildAutoLazy(
                        $property,
                        $property->autoLazy,
                        UnknownProperty::create(),
                        $state,
                        $extensions,
                        $properties,
                        $castInputs,
                    );

                    if ($castInputs !== null) {
                        $castInputs[$property->name] = $properties[$property->name];
                    }

                    continue;
                }

                // Absent properties outside the constructor are resolved after construction, keeping any value it assigned.
                if ($property->hasDefaultValue || ! $property->isConstructorParameter) {
                    continue;
                }

                if ($property->type->isOptional
                    && ($state->context->useOptionalValues || ! $property->type->isNullable)
                ) {
                    $properties[$property->name] = Optional::create();
                } elseif ($property->type->isNullable) {
                    $properties[$property->name] = null;
                }

                continue;
            }

            $properties[$property->name] = $property->autoLazy === null
                ? $this->castProperty($property, $value, $state, $extensions, $properties, $castInputs)
                : $this->buildAutoLazy($property, $property->autoLazy, $value, $state, $extensions, $properties, $castInputs);

            if ($castInputs !== null && ! $contextual) {
                $castInputs[$property->name] = $properties[$property->name];
            }
        }

        if ($castInputs !== null) {
            // A default given to a user cast is the same instance the object is constructed with.
            foreach ($dataClass->properties as $property) {
                if ($property->hasDefaultValue
                    && ! array_key_exists($property->name, $properties)
                    && array_key_exists($property->name, $castInputs)
                ) {
                    $properties[$property->name] = $castInputs[$property->name];
                }
            }
        }

        foreach ($dataClass->constructorInputs as $input) {
            $value = $state->read([$input]);

            if (! $value instanceof UnknownProperty) {
                $properties[$input] = $value;
            }
        }

        $preparedContextualValues = $contextualPrepared
            ? array_intersect_key($properties, $contextualParameters)
            : [];

        foreach ($state->context->beforeCreationHooks as $hook) {
            $properties = $hook($properties);
        }

        if ($contextualPrepared) {
            // Hooks cannot replace validated contextual values. Constructor-only parameters are resolved now.
            $properties = [...$properties, ...$preparedContextualValues];
            $constructorOnly = array_keys(array_diff_key($contextualParameters, $dataClass->properties));

            if ($constructorOnly !== []) {
                foreach ($this->instantiator->resolveContextualParameters($dataClass, $constructorOnly) as $name => $value) {
                    $properties[$name] = $value;
                }
            }
        } elseif ($contextualParameters !== []) {
            // A node not prepared for validation resolves its contextual values after the hooks so they always win,
            // and a promoted property's value is prepared and cast like unvalidated input. Null stays null.
            foreach ($this->instantiator->resolveContextualParameters($dataClass) as $name => $value) {
                $property = $dataClass->properties[$name] ?? null;

                if ($property !== null && $value !== null) {
                    $inputPath = $property->inputPath($state->originalKey($name));
                    $this->fillResolvedProperty($property, $inputPath, $value, $state, $extensions, false, false, false);
                    $value = $this->castProperty($property, $state->getValue($inputPath), $state, $extensions, $properties, $castInputs);
                }

                $properties[$name] = $value;
            }
        }

        $data = $this->instantiator->instantiate($dataClass, $properties, $state->context->useOptionalValues);

        foreach ($state->context->afterCreationHooks as $hook) {
            $data = $hook($data);

            if (! $data instanceof $class) {
                throw CannotCreateData::invalidAfterCreationResult($dataClass, $data);
            }
        }

        return $data;
    }

    /**
     * Build one automatic lazy property around the ordinary cast path.
     *
     * @param ReflectionAttribute<AutoLazy> $autoLazy
     * @param array<string, mixed> $properties
     * @param null|array<string, mixed> $castInputs
     */
    protected function buildAutoLazy(
        DataProperty $property,
        ReflectionAttribute $autoLazy,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
        array $properties = [],
        ?array &$castInputs = null,
    ): mixed {
        if ($value === null || $value instanceof Optional || $value instanceof Lazy) {
            return $value;
        }

        // A deferred user cast sees the declared values as they are now, like a non-lazy cast would.
        if ($castInputs === null && $this->requiresCastInputs($property, $state->context, $extensions)) {
            $castInputs = $this->castInputs($state, $properties);
        }

        /** @var array{source: mixed, replay?: AutoLazyReplayMode} $recipe */
        $recipe = $state->autoLazy($property->name);
        $snapshot = $state->snapshotForProperty($property->name);
        $propertyName = $property->name;
        $replay = $recipe['replay'] ?? null;
        $inputs = $castInputs;
        $castValue = static function (mixed $resolvedValue) use (
            $propertyName,
            $replay,
            $snapshot,
            $inputs,
        ): mixed {
            $state = clone $snapshot;
            /** @var self $creator */
            $creator = ConcreteContainer::getInstance()->make(self::class);

            return $creator->resolveAutoLazyProperty(
                $propertyName,
                $resolvedValue,
                $state,
                $replay,
                $inputs,
            );
        };

        return $extensions->autoLazy($autoLazy)->build(
            $castValue,
            $recipe['source'],
            $property,
            $value,
        );
    }

    /**
     * Cast one supplied property value.
     *
     * @param array<string, mixed> $properties
     * @param null|array<string, mixed> $castInputs
     */
    protected function castProperty(
        DataProperty $property,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
        array $properties = [],
        ?array &$castInputs = null,
    ): mixed {
        if ($value === null || $value instanceof Optional) {
            return $value;
        }

        if ($property->isFinishedValue($value)) {
            return $value;
        }

        if ($property->type->recordsSelectedType) {
            $selectedType = $state->selectedType($property->name);
            $dataIterable = $selectedType?->kind->isDataCollectable() ? $selectedType : null;
            $iterable = $dataIterable === null && $selectedType?->iterableItemType !== null ? $selectedType : null;
        } else {
            $selectedType = null;
            $dataIterable = $property->type->getDataCollectableType();
            $iterable = $property->type->getNonDataIterableType();
        }

        $shouldCast = ! is_object($value)
            || $property->type->getDataCollectableTypes() !== []
            || ! $property->type->acceptsValue($value);
        $casts = $shouldCast
            ? $extensions->propertyCasts($property, $state->context)
            : [];

        if ($casts !== []) {
            $castInputs ??= $this->castInputs($state, $properties);
        }

        foreach ($casts as $cast) {
            $casted = $cast->cast($property, $value, $castInputs, $state->context);

            if (! $casted instanceof Uncastable) {
                return $casted;
            }
        }

        if ($dataIterable !== null) {
            return $this->castDataIterable($property, $dataIterable, $value, $state, $extensions);
        }

        if ($iterable !== null) {
            return $this->castTypedIterable(
                $property,
                $iterable,
                $value,
                $state,
                $extensions,
                $casts,
                $properties,
                $castInputs,
            );
        }

        if ($property->type->recordsSelectedType) {
            if ($selectedType === null) {
                foreach ($property->type->getNamedTypes() as $type) {
                    if (! $type->kind->isDataRelated()
                        && ! $type->kind->isNonDataIterable()
                        && $type->acceptsValue($value)
                    ) {
                        return $value;
                    }
                }

                if ($property->type->hasContainerUnion) {
                    $candidates = [];

                    foreach ($property->type->getContainerTypes() as $type) {
                        $candidates[] = $type->dataClass === null ? $type->name : "{$type->name}<{$type->dataClass}>";
                    }

                    throw CannotCreateData::ambiguousContainerUnion($property, $candidates);
                }
            } elseif (! $selectedType->kind->isDataObject()) {
                // A selected container type without item metadata keeps the value it accepted.
                return $value;
            }
        } elseif ($property->type->acceptsValue($value)) {
            // The lean recipe relies on accepted values passing before the fallback conversions below.
            return $value;
        }

        $dataObjectClass = $property->type->recordsSelectedType
            ? $selectedType?->dataClass
            : $property->type->getDataObjectClass();

        if ($dataObjectClass !== null) {
            $wireKey = $state->originalKey($property->name);
            $state->enterProperty($property->name, $property->inputPath($wireKey));

            try {
                if ($state->nodeClass() !== null) {
                    return $this->castAndInstantiateNode($state, $extensions);
                }
            } finally {
                $state->leave();
            }

            // Without validation, a value its casts declined was stored as given, so it is created in full.
            if ($casts !== []) {
                return $this->createUnvalidatedNode($dataObjectClass, $state->context, [$value], $extensions);
            }
        }

        // The only container type left here has no item metadata, but it still converts between
        // collection shapes, such as an array into a Collection.
        $containerTypes = $property->type->getContainerTypes();

        if ($containerTypes !== [] && ($values = $this->iterableValues($value)) !== null) {
            return $this->dataCollectables->forProperty($containerTypes[0], $values, $state);
        }

        $dataObjectTypes = $property->type->getDataObjectTypes();

        if (count($dataObjectTypes) > 1) {
            $candidates = [];

            foreach ($dataObjectTypes as $dataObjectType) {
                /** @var class-string<BaseData> $candidate */
                $candidate = $dataObjectType->dataClass;
                $candidates[] = $candidate;
            }

            throw CannotCreateData::ambiguousDataObjectUnion($property, $candidates);
        }

        foreach ($property->type->getNamedTypes() as $type) {
            if (! $type->isCastable) {
                continue;
            }

            // @phpstan-ignore argument.type (a castable type names a Castable class)
            $cast = $extensions->castableCast($type->name);
            $castInputs ??= $this->castInputs($state, $properties);
            $casted = $cast->cast($property, $value, $castInputs, $state->context);

            if (! $casted instanceof Uncastable) {
                return $casted;
            }
        }

        $dateType = $property->type->findAcceptedTypeForBaseType(DateTimeInterface::class);

        if ($dateType !== null) {
            // The fixed built-in casts ignore sibling values, so none are built for them.
            return $extensions->dateCast($dateType)->cast(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        $enumType = $property->type->findAcceptedTypeForBaseType(BackedEnum::class);

        if ($enumType !== null) {
            return $extensions->enumCast($enumType)->cast(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        $builtin = $property->type->type->getSingleBuiltinType();

        if ($builtin !== null) {
            return $extensions->builtinCast($builtin)->cast(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        return $value;
    }

    /**
     * Cast every item in one declared data iterable.
     */
    protected function castDataIterable(
        DataProperty $property,
        NamedType $type,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
    ): mixed {
        /** @var class-string<BaseData> $dataClass */
        $dataClass = $type->dataClass;

        if ($value instanceof LazyCollection
            && ! $type->kind->isPaginator()
            && ! $type->kind->isCursorPaginator()
        ) {
            return $value->map(
                function (mixed $item) use ($dataClass, $state, $extensions): BaseData {
                    return $this->createUnvalidatedNode(
                        $dataClass,
                        $state->context,
                        [$item],
                        $extensions,
                    );
                },
            );
        }

        $values = $this->iterableValues($value);

        if ($values === null) {
            return $value;
        }

        $items = [];
        $wireKey = $state->originalKey($property->name);
        $state->enterProperty($property->name, $property->inputPath($wireKey));

        try {
            foreach ($values as $key => $item) {
                if ($item instanceof $dataClass) {
                    $items[$key] = $item;

                    continue;
                }

                $state->enterItem($key);

                try {
                    $items[$key] = $state->nodeClass() === null
                        ? $this->createUnvalidatedNode(
                            $dataClass,
                            $state->context,
                            [$item],
                            $extensions,
                        )
                        : $this->castAndInstantiateNode($state, $extensions);
                } finally {
                    $state->leave();
                }
            }

            return $this->dataCollectables->forProperty(
                $type,
                $items,
                $state,
            );
        } finally {
            $state->leave();
        }
    }

    /**
     * Cast every item in one declared non-data iterable.
     *
     * @param list<Cast> $casts
     * @param array<string, mixed> $properties
     * @param null|array<string, mixed> $castInputs
     */
    protected function castTypedIterable(
        DataProperty $property,
        NamedType $type,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
        array $casts,
        array $properties,
        ?array &$castInputs,
    ): mixed {
        /** @var Type $itemType An iterable type with item metadata has an item type. */
        $itemType = $type->iterableItemType;
        // Property casts run first, followed by the factory and configured casts for the item type.
        $casts = [...$casts, ...$extensions->itemCasts($property, $type->name, $itemType, $state->context)];

        // Built before entering the property, so every item's cast sees the owning object's values.
        if ($castInputs === null
            && ($casts !== [] || $this->hasCastableType($itemType))
        ) {
            $castInputs = $this->castInputs($state, $properties);
        }

        $itemInputs = $castInputs ?? [];

        if ($value instanceof LazyCollection
            && ! $type->kind->isPaginator()
            && ! $type->kind->isCursorPaginator()
        ) {
            return $value->map(function (mixed $item) use ($property, $itemType, $state, $extensions, $casts, $itemInputs): mixed {
                return $this->castIterableItem(
                    $property,
                    $itemType,
                    $item,
                    $state,
                    $extensions,
                    $casts,
                    $itemInputs,
                );
            });
        }

        $values = $this->iterableValues($value);

        if ($values === null) {
            return $value;
        }

        $items = [];
        $wireKey = $state->originalKey($property->name);
        $state->enterProperty($property->name, $property->inputPath($wireKey));

        try {
            foreach ($values as $key => $item) {
                $items[$key] = $this->castIterableItem(
                    $property,
                    $itemType,
                    $item,
                    $state,
                    $extensions,
                    $casts,
                    $itemInputs,
                );
            }

            return $this->dataCollectables->forProperty($type, $items, $state);
        } finally {
            $state->leave();
        }
    }

    /**
     * Cast one declared iterable item.
     *
     * @param list<Cast> $casts
     * @param array<string, mixed> $castInputs
     */
    protected function castIterableItem(
        DataProperty $property,
        Type $type,
        mixed $value,
        ConstructionState $state,
        CreationExtensions $extensions,
        array $casts,
        array $castInputs,
    ): mixed {
        if ($value === null) {
            return $value;
        }

        foreach ($casts as $cast) {
            if (! $cast instanceof IterableItemCast) {
                continue;
            }

            $casted = $cast->castIterableItem($property, $value, $castInputs, $state->context);

            if (! $casted instanceof Uncastable) {
                return $casted;
            }
        }

        if ($type->acceptsValue($value)) {
            // A float property widens an assigned int itself; a float item needs the same widening here.
            return is_int($value) && $type->getSingleBuiltinType() === 'float' ? (float) $value : $value;
        }

        foreach ($type->getNamedTypes() as $namedType) {
            if (! $namedType->isCastable) {
                continue;
            }

            // @phpstan-ignore argument.type (a castable type names a Castable class)
            $casted = $extensions->castableCast($namedType->name)->cast($property, $value, $castInputs, $state->context);

            if (! $casted instanceof Uncastable) {
                return $casted;
            }
        }

        $dateType = $type->findAcceptedTypeForBaseType(DateTimeInterface::class);

        if ($dateType !== null) {
            return $extensions->dateCast($dateType)->castIterableItem(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        $enumType = $type->findAcceptedTypeForBaseType(BackedEnum::class);

        if ($enumType !== null) {
            return $extensions->enumCast($enumType)->castIterableItem(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        $builtin = $type->getSingleBuiltinType();

        if ($builtin !== null) {
            return $extensions->builtinCast($builtin)->castIterableItem(
                $property,
                $value,
                [],
                $state->context,
            );
        }

        return $value;
    }

    /**
     * Build the declared property values a user cast receives for the current node.
     *
     * Values already cast for this node are used as they are, other supplied input stays raw,
     * and absent properties resolve as construction would resolve them. Contextual constructor
     * values are excluded.
     *
     * @param array<string, mixed> $properties values already cast for this node
     * @return array<string, mixed>
     */
    protected function castInputs(ConstructionState $state, array $properties): array
    {
        $dataClass = $this->dataClasses->get($state->nodeClass() ?? $state->context->dataClass);
        $inputs = [];

        foreach ($dataClass->properties as $property) {
            $name = $property->name;

            if ($property->computed || isset($dataClass->contextualParameters[$name])) {
                continue;
            }

            if (array_key_exists($name, $properties)) {
                $inputs[$name] = $properties[$name];

                continue;
            }

            $value = $state->read($property->inputPath($state->originalKey($name)));

            if (! $value instanceof UnknownProperty) {
                $inputs[$name] = $value;
            } elseif ($property->hasDefaultValue) {
                $inputs[$name] = $this->propertyDefaultValue($dataClass, $property);
            } elseif ($property->type->isOptional
                && ($state->context->useOptionalValues || ! $property->type->isNullable)
            ) {
                $inputs[$name] = Optional::create();
            } elseif ($property->type->isNullable) {
                $inputs[$name] = null;
            }
        }

        return $inputs;
    }

    /**
     * Determine if casting a property can reach a user cast that receives the declared values.
     *
     * @param CreationContext<BaseData> $context
     */
    protected function requiresCastInputs(
        DataProperty $property,
        CreationContext $context,
        CreationExtensions $extensions,
    ): bool {
        if ($extensions->propertyCasts($property, $context) !== []) {
            return true;
        }

        foreach ($property->type->getNamedTypes() as $type) {
            if ($type->isCastable) {
                return true;
            }

            $itemType = $type->iterableItemType;

            if ($itemType !== null
                && ($this->hasCastableType($itemType)
                    || (! $type->kind->isDataCollectable() && $extensions->itemCasts($property, $type->name, $itemType, $context) !== []))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a type accepts a Castable class.
     */
    protected function hasCastableType(Type $type): bool
    {
        foreach ($type->getNamedTypes() as $namedType) {
            if ($namedType->isCastable) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if casts own the construction of a data object or collection property.
     *
     * Casts receive such a value before any of its objects are built. Under validation it is prepared
     * and validated first, while its named factories and constructors wait until the casts decline it.
     *
     * @param CreationContext<BaseData> $context
     */
    protected function isCastOwned(DataProperty $property, CreationContext $context, CreationExtensions $extensions): bool
    {
        return $property->type->isDataRelated
            && ($property->cast !== null || $property->configuredCasts !== [] || $context->casts !== [])
            && $extensions->propertyCasts($property, $context) !== [];
    }

    /**
     * Resolve every declared property against the normalized sources.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param CreationContext<BaseData> $context
     * @return array<string, array{array-key, mixed}>
     */
    protected function resolveProperties(
        DataClass $dataClass,
        array $sources,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        $properties = [];

        foreach ($dataClass->properties as $property) {
            $properties[$property->name] = $this->resolveProperty($sources, $property, $context, $compilesRules);
        }

        return $properties;
    }

    /**
     * Resolve one property from the last source that supplies it, with mapped-key precedence inside each source.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param CreationContext<BaseData> $context
     * @return array{array-key, mixed}
     */
    protected function resolveProperty(
        array $sources,
        DataProperty $property,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        $mappedKey = $this->propertyInputKey($property, $context);
        $optional = null;

        for ($index = count($sources) - 1; $index >= 0; --$index) {
            $match = $this->matchPropertySource($sources[$index], $property, $mappedKey, $compilesRules);

            if ($match === null) {
                continue;
            }

            // Optional marks absence, so it never overrides a value from an earlier source.
            if ($match[1] instanceof Optional) {
                $optional ??= $match;

                continue;
            }

            return $match;
        }

        return $optional ?? [$mappedKey, UnknownProperty::create()];
    }

    /**
     * Resolve the raw source aligned with one automatic lazy property.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param list<mixed> $payloads
     * @param CreationContext<BaseData> $context
     */
    protected function resolveAutoLazySource(
        DataProperty $property,
        array $sources,
        array $payloads,
        CreationContext $context,
        bool $compilesRules,
    ): mixed {
        if ($this->isAutoWhenLoaded($property)) {
            foreach ($payloads as $payload) {
                if ($payload instanceof Model) {
                    return $payload;
                }
            }

            throw CannotCreateData::autoWhenLoadedRequiresModel($property);
        }

        $mappedKey = $this->propertyInputKey($property, $context);

        for ($index = count($sources) - 1; $index >= 0; --$index) {
            $match = $this->matchPropertySource($sources[$index], $property, $mappedKey, $compilesRules);

            if ($match !== null && ! $match[1] instanceof Optional) {
                return $payloads[$index];
            }
        }

        return $payloads[0] ?? [];
    }

    /**
     * Match one property against one normalized source.
     *
     * Validated input must use the mapped name, as its rules do. Otherwise, as upstream, the PHP
     * property name is read when the mapped name is missing.
     *
     * @param array<array-key, mixed>|Normalized $source
     * @return null|array{array-key, mixed}
     */
    protected function matchPropertySource(
        array|Normalized $source,
        DataProperty $property,
        string|int $mappedKey,
        bool $compilesRules,
    ): ?array {
        $value = SourceReader::read($source, $property->inputPath($mappedKey), $property);

        if (! $value instanceof UnknownProperty) {
            return [$mappedKey, $value];
        }

        if ($compilesRules || $mappedKey === $property->name) {
            return null;
        }

        $value = SourceReader::read($source, $property->inputPath($property->name), $property);

        return $value instanceof UnknownProperty
            ? null
            : [$property->name, $value];
    }

    /**
     * Get the effective input key for one property.
     *
     * @param CreationContext<BaseData> $context
     */
    protected function propertyInputKey(
        DataProperty $property,
        CreationContext $context,
    ): string|int {
        return $context->mapPropertyNames
            ? ($property->inputMappedName ?? $property->name)
            : $property->name;
    }

    /**
     * Pass each normalized source through the class's prepareForPipeline() method.
     *
     * A model source is first projected to its declared properties, as upstream does.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param CreationContext<BaseData> $context
     * @return list<array<array-key, mixed>>
     */
    protected function prepareSourcesForPipeline(
        DataClass $dataClass,
        array $sources,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        $class = $dataClass->name;
        $prepared = [];

        foreach ($sources as $source) {
            $prepared[] = $class::prepareForPipeline(
                is_array($source) ? $source : $this->projectNormalizedSource($dataClass, $source, $context, $compilesRules),
            );
        }

        return $prepared;
    }

    /**
     * Build the prepare-data hook input from the values property resolution selects.
     *
     * Later array sources supply undeclared keys. Each declared property's selected value is written
     * under the spelling resolution reads first, so a hook that returns its input changes nothing.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @param array<string, array{array-key, mixed}> $resolvedProperties
     * @param CreationContext<BaseData> $context
     * @return array<array-key, mixed>
     */
    protected function prepareDataInput(
        DataClass $dataClass,
        array $sources,
        array $resolvedProperties,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        if (count($sources) === 1) {
            return is_array($sources[0])
                ? $sources[0]
                : $this->projectNormalizedSource($dataClass, $sources[0], $context, $compilesRules);
        }

        $input = $this->mergeArraySources($sources);

        foreach ($dataClass->properties as $property) {
            $value = $resolvedProperties[$property->name][1];

            if ($value instanceof UnknownProperty) {
                continue;
            }

            $target = &$input;

            foreach ($property->inputPath($this->propertyInputKey($property, $context)) as $segment) {
                if (! is_array($target)) {
                    $target = [];
                }

                $target = &$target[$segment];
            }

            $target = $value;
            unset($target);
        }

        return $input;
    }

    /**
     * Merge the array sources, with later sources taking precedence.
     *
     * @param list<array<array-key, mixed>|Normalized> $sources
     * @return array<array-key, mixed>
     */
    protected function mergeArraySources(array $sources): array
    {
        $input = [];

        foreach ($sources as $source) {
            if (is_array($source)) {
                $input = $input === [] ? $source : array_replace($input, $source);
            }
        }

        return $input;
    }

    /**
     * Merge the keys of every normalized source for unknown-field detection.
     *
     * @param array<int, array<array-key, mixed>|Normalized> $sources
     * @param CreationContext<BaseData> $context
     * @return array<array-key, mixed>
     */
    protected function mergeSources(
        DataClass $dataClass,
        array $sources,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        $merged = [];

        foreach ($sources as $source) {
            $values = is_array($source)
                ? $source
                : $this->projectNormalizedSource($dataClass, $source, $context, $compilesRules);
            $merged = $this->mergeMissingValues($merged, $values);
        }

        return $merged;
    }

    /**
     * Project a non-enumerable normalized source into declared wire keys.
     *
     * @param CreationContext<BaseData> $context
     * @return array<array-key, mixed>
     */
    protected function projectNormalizedSource(
        DataClass $dataClass,
        Normalized $source,
        CreationContext $context,
        bool $compilesRules,
    ): array {
        $values = [];

        foreach ($dataClass->properties as $property) {
            [$key, $value] = $this->resolveProperty([$source], $property, $context, $compilesRules);

            if ($value instanceof UnknownProperty) {
                continue;
            }

            if (is_int($key)) {
                $values[$key] = $value;
            } else {
                data_set($values, $key, $value);
            }
        }

        return $values;
    }

    /**
     * Recursively fill only values absent from the earlier source.
     *
     * @param array<array-key, mixed> $target
     * @param array<array-key, mixed> $source
     * @return array<array-key, mixed>
     */
    protected function mergeMissingValues(array $target, array $source): array
    {
        foreach ($source as $key => $value) {
            if (! array_key_exists($key, $target)) {
                $target[$key] = $value;

                continue;
            }

            if (is_array($target[$key]) && is_array($value)) {
                $target[$key] = $this->mergeMissingValues($target[$key], $value);
            }
        }

        return $target;
    }

    /**
     * Find the first compatible named object factory.
     *
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads
     * @return null|array{DataMethod, DataMethodMatch}
     */
    protected function matchNamedFactory(
        DataClass $dataClass,
        CreationContext $context,
        array $payloads,
    ): ?array {
        if ($context->disableMagicalCreation) {
            return null;
        }

        foreach ($dataClass->methods as $method) {
            if ($method->customCreationMethodType !== CustomCreationMethodType::Object
                || in_array($method->name, $context->ignoredMagicalMethods, true)
            ) {
                continue;
            }

            $match = $method->matchPayloads($context, ...$payloads);

            if ($match !== null) {
                return [$method, $match];
            }
        }

        return null;
    }

    /**
     * Create the object with a matching named factory, or list the payloads for ordinary creation.
     *
     * Caller keys remain meaningful through factory matching and are discarded afterwards.
     *
     * @param CreationContext<BaseData> $context
     * @param array<array-key, mixed> $payloads
     * @return BaseData|list<mixed>
     */
    protected function resolveFactoryPayloads(
        DataClass $dataClass,
        CreationContext $context,
        array $payloads,
    ): BaseData|array {
        $match = $this->matchNamedFactory($dataClass, $context, $payloads);

        if ($match !== null) {
            return $this->invokeNamedObjectFactory($dataClass, ...$match);
        }

        return array_is_list($payloads) ? $payloads : array_values($payloads);
    }

    /**
     * Find the first compatible named collection factory.
     *
     * @param CreationContext<BaseData> $context
     * @return null|array{DataMethod, DataMethodMatch}
     */
    protected function matchNamedCollectionFactory(
        DataClass $dataClass,
        CreationContext $context,
        mixed $items,
        ?string $into,
    ): ?array {
        if ($context->disableMagicalCreation) {
            return null;
        }

        foreach ($dataClass->methods as $method) {
            if ($method->customCreationMethodType !== CustomCreationMethodType::Collection
                || in_array($method->name, $context->ignoredMagicalMethods, true)
                || ($into !== null && ! $method->returns($into))
            ) {
                continue;
            }

            $match = $method->matchPayloads($context, $items);

            if ($match !== null) {
                return [$method, $match];
            }
        }

        return null;
    }

    /**
     * Invoke one matched named factory without method-binding interception.
     */
    protected function invokeNamedFactory(
        DataClass $dataClass,
        DataMethod $method,
        DataMethodMatch $match,
    ): mixed {
        $class = $dataClass->name;
        $methodName = $method->name;

        return $match->requiresContainerCall
            ? $this->container->call($class . '::' . $methodName, $match->arguments)
            : $class::$methodName(...$match->arguments);
    }

    /**
     * Invoke one matched named object factory, which must return the requested object.
     */
    protected function invokeNamedObjectFactory(
        DataClass $dataClass,
        DataMethod $method,
        DataMethodMatch $match,
    ): BaseData {
        $data = $this->invokeNamedFactory($dataClass, $method, $match);

        if (! $data instanceof $dataClass->name) {
            throw CannotCreateData::invalidNamedFactoryResult($dataClass, $method, $data);
        }

        return $data;
    }

    /**
     * Resolve the concrete class selected by an abstract property's discriminator.
     *
     * When rules compile, a missing discriminator or a null morph() result keeps the abstract class,
     * so validation reports the discriminator instead of creation failing.
     *
     * @param array<string, array{array-key, mixed}> $resolvedProperties
     * @return class-string<BaseData>
     */
    protected function resolveMorphClass(DataClass $dataClass, array $resolvedProperties, bool $compilesRules): string
    {
        if (! $dataClass->isAbstract) {
            return $dataClass->name;
        }

        if (! $dataClass->propertyMorphable) {
            throw CannotCreateAbstractClass::morphClassWasNotResolved($dataClass->name);
        }

        $properties = [];

        foreach ($dataClass->properties as $property) {
            if (! $property->morphable) {
                continue;
            }

            $value = $resolvedProperties[$property->name][1];

            if ($value instanceof UnknownProperty) {
                $value = $this->propertyDefaultValue($dataClass, $property);
            }

            if ($value instanceof UnknownProperty) {
                if ($compilesRules) {
                    return $dataClass->name;
                }

                throw CannotCreateAbstractClass::morphClassWasNotResolved($dataClass->name);
            }

            if ($value instanceof Stringable) {
                $value = (string) $value;
            }

            if ($value === null || is_array($value) || (is_object($value) && ! $value instanceof UnitEnum)) {
                $value = null;
            } elseif (! $property->type->acceptsValue($value)
                && ($enum = $property->type->findAcceptedTypeForBaseType(BackedEnum::class)) !== null
            ) {
                $value = enum_try_from($enum, $value);
            }

            $properties[$property->name] = $value;
        }

        /** @var class-string<BaseData&PropertyMorphableData> $class */
        $class = $dataClass->name;
        $resolvedClass = $class::morph($properties);

        if ($resolvedClass === null) {
            if ($compilesRules) {
                return $class;
            }

            throw CannotCreateAbstractClass::morphClassWasNotResolved($class);
        }

        if (! is_a($resolvedClass, $class, true)) {
            throw CannotCreateAbstractClass::invalidMorphClass($class, $resolvedClass);
        }

        if ($this->dataClasses->get($resolvedClass)->isAbstract) {
            throw CannotCreateAbstractClass::invalidMorphClass($class, $resolvedClass);
        }

        return $resolvedClass;
    }

    /**
     * Materialize a property default only when morph selection requires it.
     */
    protected function propertyDefaultValue(DataClass $dataClass, DataProperty $property): mixed
    {
        if (! $property->hasDefaultValue) {
            return UnknownProperty::create();
        }

        if (! $property->isConstructorParameter) {
            return $property->reflection->getDefaultValue();
        }

        foreach ($dataClass->constructorParameters as $parameter) {
            if ($parameter->name === $property->name) {
                return $parameter->reflection->getDefaultValue();
            }
        }

        return UnknownProperty::create();
    }

    /**
     * Determine if an automatic lazy property needs deferred Fill replay.
     *
     * @param CreationContext<BaseData> $context
     */
    protected function requiresAutoLazyReplay(
        DataProperty $property,
        CreationContext $context,
        CreationExtensions $extensions,
    ): bool {
        // A cast-owned value is filled now or kept as given, and its deferred cast reads what was stored.
        if ($this->isCastOwned($property, $context, $extensions)) {
            return false;
        }

        if ($property->type->getDataObjectClass() !== null
            || $property->type->getDataCollectableTypes() !== []
        ) {
            return true;
        }

        // Without a value, any typed paginator a union can select may need its source replayed.
        foreach ($property->type->getIterableTypes() as $type) {
            if ($type->kind->isPaginator() || $type->kind->isCursorPaginator()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a property uses model relation automatic lazy loading.
     */
    protected function isAutoWhenLoaded(DataProperty $property): bool
    {
        return $property->autoLazy !== null
            && is_a($property->autoLazy->getName(), AutoWhenLoadedLazy::class, true);
    }

    /**
     * Select and record the declared type that receives a union value.
     *
     * The one container type accepting the value receives it. Otherwise a value no declared type
     * accepts selects the data object type, and any other value is kept.
     */
    protected function selectType(DataProperty $property, mixed $value, ConstructionState $state): ?NamedType
    {
        $type = $property->type->acceptingContainerType($value);

        if ($type === null && ! $property->type->acceptsValue($value)) {
            $type = $property->type->getDataObjectType();
        }

        $state->recordSelectedType($property->name, $type);

        return $type;
    }

    /**
     * Retain source metadata for one declared paginator property.
     *
     * @param non-empty-list<array-key> $inputPath
     */
    protected function retainPaginatorSource(
        DataProperty $property,
        NamedType $type,
        mixed $value,
        array $inputPath,
        ConstructionState $state,
    ): void {
        if (! $type->kind->isPaginator() && ! $type->kind->isCursorPaginator()) {
            return;
        }

        $state->enterProperty($property->name, $inputPath);

        try {
            $this->dataCollectables->retainPaginatorSource($type, $value, $state);
        } finally {
            $state->leave();
        }
    }

    /**
     * Convert an eager iterable to its keyed values.
     *
     * @return null|array<array-key, mixed>
     */
    protected function iterableValues(mixed $value): ?array
    {
        return $this->dataCollectables->items($value);
    }
}
