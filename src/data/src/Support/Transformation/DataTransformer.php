<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Transformation;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Data\Attributes\WithCastAndTransformer;
use Hypervel\Data\Attributes\WithTransformer;
use Hypervel\Data\Contracts\AppendableData;
use Hypervel\Data\Contracts\BaseData;
use Hypervel\Data\Contracts\BaseDataCollectable;
use Hypervel\Data\Contracts\IncludeableData;
use Hypervel\Data\Contracts\TransformableData;
use Hypervel\Data\Contracts\WrappableData;
use Hypervel\Data\CursorPaginatedDataCollection;
use Hypervel\Data\DataCollection;
use Hypervel\Data\Enums\DataPropertyOperation;
use Hypervel\Data\Exceptions\CannotPerformPartialOnDataField;
use Hypervel\Data\Exceptions\CannotTransformData;
use Hypervel\Data\Exceptions\MaxTransformationDepthReached;
use Hypervel\Data\Lazy;
use Hypervel\Data\Optional;
use Hypervel\Data\PaginatedDataCollection;
use Hypervel\Data\Support\DataClass;
use Hypervel\Data\Support\DataClassRepository;
use Hypervel\Data\Support\DataConfig;
use Hypervel\Data\Support\DataProperty;
use Hypervel\Data\Support\Lazy\DefaultLazy;
use Hypervel\Data\Support\Partials\PartialsDefinition;
use Hypervel\Data\Support\Types\NamedType;
use Hypervel\Data\Support\Types\Type;
use Hypervel\Data\Support\Wrapping\WrapExecutionType;
use Hypervel\Data\Transformers\Transformer;
use Hypervel\Pagination\AbstractCursorPaginator;
use Hypervel\Pagination\AbstractPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;

use function array_intersect_key;
use function array_key_exists;
use function array_replace;
use function count;
use function get_debug_type;
use function get_object_vars;
use function is_a;
use function is_array;
use function is_iterable;
use function is_object;
use function ltrim;
use function spl_object_id;

class DataTransformer
{
    protected readonly ?DateTimeZone $dateTimezone;

    protected readonly TransformationContext $defaultContext;

    protected readonly TransformationContext $allContext;

    protected readonly TransformationContext $persistenceContext;

    /**
     * Create a data transformer.
     */
    public function __construct(
        protected readonly Container $container,
        protected readonly DataClassRepository $dataClasses,
        protected readonly DataConfig $config,
    ) {
        $this->dateTimezone = $config->dateTimezone === null
            ? null
            : new DateTimeZone($config->dateTimezone);
        $this->defaultContext = new TransformationContext(
            maxDepth: $config->maxTransformationDepth,
            throwWhenMaxDepthReached: $config->throwWhenMaxTransformationDepthReached,
        );
        $this->allContext = new TransformationContext(
            transformValues: false,
            maxDepth: $config->maxTransformationDepth,
            throwWhenMaxDepthReached: $config->throwWhenMaxTransformationDepthReached,
        );
        $this->persistenceContext = TransformationContextFactory::persistenceContext(
            $config->maxTransformationDepth,
        );
    }

    /**
     * Get the default root context.
     *
     * Temporary instance partials are consumed when present.
     */
    public function defaultContext(object $data): TransformationContext
    {
        if (! $data instanceof IncludeableData || ! $data->hasPartialsDefinition()) {
            return $this->defaultContext;
        }

        return TransformationContextFactory::create()->get($data);
    }

    /**
     * Get the non-transforming root context.
     *
     * Temporary instance partials are consumed when present.
     */
    public function allContext(object $data): TransformationContext
    {
        if (! $data instanceof IncludeableData || ! $data->hasPartialsDefinition()) {
            return $this->allContext;
        }

        return TransformationContextFactory::create()
            ->withoutValueTransformation()
            ->get($data);
    }

    /**
     * Get the immutable constructable persistence context.
     */
    public function persistenceContext(): TransformationContext
    {
        return $this->persistenceContext;
    }

    /**
     * Transform one data object through the fixed metadata path.
     *
     * @param (BaseData&TransformableData)|(BaseDataCollectable<array-key, *>&TransformableData) $data
     * @return array<array-key, mixed>
     */
    public function transform(
        (BaseData&TransformableData)|(BaseDataCollectable&TransformableData) $data,
        TransformationContext $context,
    ): array {
        $extensions = [];

        return $data instanceof BaseDataCollectable
            ? $this->transformCollectable($data, $context, $extensions)
            : $this->transformData($data, $context, $extensions);
    }

    /**
     * Transform the root payload for Hypervel's resource response pipeline.
     *
     * The resource wraps the root and adds its additional and pagination data, so the root leaves them out.
     *
     * @param (BaseData&TransformableData)|(BaseDataCollectable<array-key, *>&TransformableData) $data
     * @param null|Collection<array-key, BaseData> $rootItems
     * @return array<array-key, mixed>
     */
    public function transformForResourceResponse(
        (BaseData&TransformableData)|(BaseDataCollectable&TransformableData) $data,
        TransformationContext $context,
        ?Collection $rootItems = null,
    ): array {
        $extensions = [];

        return $data instanceof BaseDataCollectable
            ? $this->transformCollectable(
                $data,
                $context,
                $extensions,
                resourceRoot: true,
                rootItems: $rootItems,
            )
            : $this->transformData($data, $context, $extensions, resourceRoot: true);
    }

    /**
     * Transform a nested data object within the current root operation.
     *
     * @param array<string, object> $extensions
     * @param-out array<string, object> $extensions
     * @return array<array-key, mixed>
     */
    protected function transformData(
        BaseData&TransformableData $data,
        TransformationContext $context,
        array &$extensions,
        bool $resourceRoot = false,
    ): array {
        if ($this->reachedMaxDepth($context)) {
            return [];
        }

        $dataClass = $this->dataClasses->get($data::class);

        if ($dataClass->bulkCopyTransformation) {
            // Bulk copy preserves values and includes computed output, so it cannot reconstruct the object.
            if (! $context->constructable
                && $context->transformers === []
                && ! $context->hasPartials()
            ) {
                return $this->finalizeTransformation(
                    $data,
                    $context,
                    $this->transformBulkCopy($data, $dataClass),
                    $resourceRoot,
                );
            }
        } elseif (($recipe = $dataClass->transformationRecipe) !== null) {
            if ($context->transformValues
                && ! $context->constructable
                && $context->transformers === []
                && ! $context->hasPartials()
            ) {
                return $this->finalizeTransformation(
                    $data,
                    $context,
                    $this->transformUsingRecipe($data, $recipe, $context, $extensions),
                    $resourceRoot,
                );
            }
        }

        if (! $this->config->ignoreInvalidPartials
            && (($context->include->nestedProperties ?? []) !== []
                || ($context->exclude->nestedProperties ?? []) !== []
                || ($context->only->nestedProperties ?? []) !== []
                || ($context->except->nestedProperties ?? []) !== [])
        ) {
            $this->ensureNestedPartialsExist($dataClass, $context);
        }

        // Raw storage keeps excluded property hooks from running as a side effect.
        $values = (array) $data;
        $transformed = [];

        foreach ($dataClass->properties as $property) {
            if (($property->hidden && ! $context->constructable)
                || ($context->constructable && $property->computed)
                || $context->except?->selects($property->name)
                || ($context->only !== null
                    && $context->only->children !== []
                    && ! isset($context->only->children[$property->name]))
            ) {
                continue;
            }

            if ($property->hasGetHook) {
                $value = $data->{$property->name};
            } elseif (array_key_exists($property->name, $values)) {
                $value = $values[$property->name];
            } else {
                continue;
            }

            if ($value instanceof Lazy) {
                if (! $this->includesLazy($value, $property, $context)) {
                    continue;
                }

                $value = $value->resolve();
            }

            if ($value instanceof Optional) {
                continue;
            }

            $value = $this->transformPropertyValue(
                $property,
                $value,
                $context,
                $extensions,
            );

            $name = $context->mapPropertyNames && $property->outputMappedName !== null
                ? $property->outputMappedName
                : $property->name;

            $transformed[$name] = $value;
        }

        return $this->finalizeTransformation(
            $data,
            $context,
            $transformed,
            $resourceRoot,
        );
    }

    /**
     * Transform a data collection within the current root operation.
     *
     * @param BaseDataCollectable<array-key, *>&TransformableData $data
     * @param array<string, object> $extensions
     * @param null|Collection<array-key, BaseData> $rootItems
     * @return array<array-key, mixed>
     */
    protected function transformCollectable(
        BaseDataCollectable&TransformableData $data,
        TransformationContext $context,
        array &$extensions,
        bool $resourceRoot = false,
        ?Collection $rootItems = null,
    ): array {
        if ($this->reachedMaxDepth($context)) {
            return [];
        }

        $transformed = [];

        foreach ($rootItems ?? $this->collectableItems($data) as $key => $item) {
            if (! $context->transformValues) {
                if ($context->hasPartials() && $item instanceof IncludeableData) {
                    // Non-transforming root contexts compile their selections from these same definitions.
                    $item->getPartialsDefinition()->addResolved($context->partialDefinitions);
                }

                $transformed[$key] = $item;

                continue;
            }

            $itemContext = $context->withWrapExecutionType(
                $this->resolveWrapExecutionType($item, $context),
            );
            $transformed[$key] = $this->transformNested(
                $item,
                $itemContext,
                $extensions,
            );
        }

        if ($resourceRoot) {
            return $transformed;
        }

        if (($data instanceof PaginatedDataCollection || $data instanceof CursorPaginatedDataCollection)
            && $context->transformValues
        ) {
            return $this->transformPaginatorCollectable($data, $transformed);
        }

        return $data instanceof WrappableData && $context->wrapExecutionType->shouldExecute()
            ? $data->getWrap()->wrap($transformed, $this->config->wrap)
            : $transformed;
    }

    /**
     * Determine whether a data value lies at the maximum depth, throwing when configured to.
     */
    protected function reachedMaxDepth(TransformationContext $context): bool
    {
        if ($context->maxDepth === null || $context->depth < $context->maxDepth) {
            return false;
        }

        if ($context->throwWhenMaxDepthReached) {
            throw MaxTransformationDepthReached::create($context->maxDepth);
        }

        return true;
    }

    /**
     * Transform a reached data value within the current root operation.
     *
     * @param BaseData|BaseDataCollectable<array-key, *> $value
     * @param array<string, object> $extensions
     * @return array<array-key, mixed>|BaseData|BaseDataCollectable<array-key, *>
     */
    protected function transformNested(
        BaseData|BaseDataCollectable $value,
        TransformationContext $context,
        array &$extensions,
    ): array|BaseData|BaseDataCollectable {
        if (! $value instanceof TransformableData) {
            return $value;
        }

        $context = $this->mergeInstancePartials($value, $context);

        return $value instanceof BaseDataCollectable
            ? $this->transformCollectable($value, $context, $extensions)
            : $this->transformData($value, $context, $extensions);
    }

    /**
     * Transform a paginated data collection with its pagination links and metadata.
     *
     * @param CursorPaginatedDataCollection<array-key, *>|PaginatedDataCollection<array-key, *> $data
     * @param array<array-key, mixed> $items
     * @return array<string, mixed>
     */
    protected function transformPaginatorCollectable(
        PaginatedDataCollection|CursorPaginatedDataCollection $data,
        array $items,
    ): array {
        return $this->transformPaginator(
            $data->items(),
            $items,
            $data->getWrap()->getKey($this->config->wrap),
        );
    }

    /**
     * Transform a paginator into its wrapped items, links, and metadata.
     *
     * @param AbstractCursorPaginator<array-key, mixed>|AbstractPaginator<array-key, mixed> $paginator
     * @param array<array-key, mixed> $items
     * @return array<string, mixed>
     */
    protected function transformPaginator(
        AbstractPaginator|AbstractCursorPaginator $paginator,
        array $items,
        ?string $wrapKey,
    ): array {
        return [
            $wrapKey ?? 'data' => $items,
            ...$this->paginationInformation($paginator, $items),
        ];
    }

    /**
     * Get the links and metadata describing a paginator's current page.
     *
     * @param AbstractCursorPaginator<array-key, mixed>|AbstractPaginator<array-key, mixed> $paginator
     * @param array<array-key, mixed> $items the transformed items of the current page
     * @return array{links: array<array-key, mixed>, meta: array<string, mixed>}
     */
    public function paginationInformation(
        AbstractPaginator|AbstractCursorPaginator $paginator,
        array $items,
    ): array {
        if ($paginator instanceof LengthAwarePaginator) {
            return [
                'links' => $paginator->linkCollection()->all(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'first_page_url' => $paginator->url(1),
                    'from' => $paginator->firstItem(),
                    'last_page' => $paginator->lastPage(),
                    'last_page_url' => $paginator->url($paginator->lastPage()),
                    'next_page_url' => $paginator->nextPageUrl(),
                    'path' => $paginator->path(),
                    'per_page' => $paginator->perPage(),
                    'prev_page_url' => $paginator->previousPageUrl(),
                    'to' => $paginator->lastItem(),
                    'total' => $paginator->total(),
                ],
            ];
        }

        if ($paginator instanceof AbstractCursorPaginator) {
            return [
                'links' => [],
                'meta' => $paginator->cursorMetadata(),
            ];
        }

        // Other paginators describe their own page; the transformed items keep serialization from repeating.
        $paginated = (clone $paginator)
            ->setCollection(new Collection($items))
            ->toArray();

        return [
            'links' => $paginated['links'] ?? [],
            'meta' => Arr::except($paginated, ['data', 'links']),
        ];
    }

    /**
     * Get collection items without triggering public transformation behavior.
     *
     * @param BaseDataCollectable<array-key, *> $data
     * @return iterable<array-key, BaseData>
     */
    protected function collectableItems(BaseDataCollectable $data): iterable
    {
        return match (true) {
            $data instanceof DataCollection => $data->toCollection(),
            $data instanceof PaginatedDataCollection,
            $data instanceof CursorPaginatedDataCollection => $data->items()->getCollection(),
            default => $data,
        };
    }

    /**
     * Apply wrapping and resolved top-level data.
     *
     * @param array<array-key, mixed> $transformed
     * @return array<array-key, mixed>
     */
    protected function finalizeTransformation(
        BaseData $data,
        TransformationContext $context,
        array $transformed,
        bool $resourceRoot,
    ): array {
        if ($resourceRoot) {
            return $transformed;
        }

        if ($data instanceof WrappableData && $context->wrapExecutionType->shouldExecute()) {
            $transformed = $data->getWrap()->wrap($transformed, $this->config->wrap);
        }

        if ($context->constructable
            || ! $data instanceof AppendableData
        ) {
            return $transformed;
        }

        $additional = $data->getAdditionalData();

        // array_merge() would renumber integer output names declared by the data class.
        return $additional === []
            ? $transformed
            : array_replace($transformed, $additional);
    }

    /**
     * Copy values for metadata proven to need no property transformation.
     *
     * @return array<array-key, mixed>
     */
    protected function transformBulkCopy(BaseData $data, DataClass $dataClass): array
    {
        // Every property is emitted, so public get hooks own the logical values.
        $values = get_object_vars($data);
        $transformed = array_intersect_key($dataClass->properties, $values);

        if (count($transformed) !== count($values)) {
            $values = array_intersect_key($values, $dataClass->properties);
        }

        return array_replace($transformed, $values);
    }

    /**
     * Transform values through immutable class metadata.
     *
     * @param array<string, object> $extensions
     * @param-out array<string, object> $extensions
     * @return array<array-key, mixed>
     */
    protected function transformUsingRecipe(
        BaseData $data,
        DataTransformationRecipe $recipe,
        TransformationContext $context,
        array &$extensions,
    ): array {
        // Raw storage keeps uninitialized properties from invoking public access.
        $values = (array) $data;
        $transformed = [];

        foreach ($recipe->properties as $property) {
            if ($property->hasGetHook) {
                $value = $data->{$property->name};
            } elseif (array_key_exists($property->name, $values)) {
                $value = $values[$property->name];
            } else {
                continue;
            }

            if ($value !== null) {
                $value = match ($property->transformationOperation) {
                    DataPropertyOperation::Date,
                    DataPropertyOperation::Enum => $this->transformBuiltIn($value),
                    DataPropertyOperation::Data => $value instanceof BaseData
                        ? $this->transformNested(
                            $value,
                            $context->child(
                                $property->name,
                                $this->resolveWrapExecutionType($value, $context),
                            ),
                            $extensions,
                        )
                        : $value,
                    default => $value,
                };
            }

            $name = $context->mapPropertyNames && $property->outputMappedName !== null
                ? $property->outputMappedName
                : $property->name;
            $transformed[$name] = $value;
        }

        return $transformed;
    }

    /**
     * Determine if a lazy property is visible for this transformation.
     */
    protected function includesLazy(
        Lazy $lazy,
        DataProperty $property,
        TransformationContext $context,
    ): bool {
        if ($context->constructable) {
            if (! $lazy->resolvesToData()
                || (! $lazy instanceof DefaultLazy && $lazy->shouldBeIncluded() !== true)
            ) {
                throw CannotTransformData::nonConstructableLazy($property);
            }

            return true;
        }

        if (! $lazy instanceof DefaultLazy) {
            return $lazy->shouldBeIncluded() === true;
        }

        if ($context->exclude?->selects($property->name)) {
            return false;
        }

        return $lazy->isDefaultIncluded()
            || ($context->include?->contains($property->name) ?? false);
    }

    /**
     * Transform one visible property value.
     *
     * @param array<string, object> $extensions
     */
    protected function transformPropertyValue(
        DataProperty $property,
        mixed $value,
        TransformationContext $context,
        array &$extensions,
    ): mixed {
        if ($value === null) {
            return null;
        }

        if ($context->transformValues) {
            $transformer = $this->propertyTransformer($property, $value, $context, $extensions);

            if ($transformer !== null) {
                return $transformer->transform($property, $value, $context);
            }
        }

        if ($value instanceof BaseData || $value instanceof BaseDataCollectable) {
            if (! $context->transformValues) {
                $this->propagatePartials($value, $context, $property->name);

                return $value;
            }

            $nestedContext = $context->child(
                $property->name,
                $this->resolveWrapExecutionType($value, $context),
            );

            return $this->transformNested(
                $value,
                $nestedContext,
                $extensions,
            );
        }

        $iterableType = $this->iterableTypeForValue($property, $value);

        if ($iterableType?->iterableItemType !== null) {
            if (! $context->transformValues) {
                $this->propagateIterablePartials($value, $context, $property->name);

                return $value;
            }

            $iterableContext = $context->child($property->name);

            // Data items in any container count as one level, as they do in a DataCollection.
            if ($iterableType->kind->isDataCollectable() && $this->reachedMaxDepth($iterableContext)) {
                return [];
            }

            $transformed = $this->transformIterable(
                $property,
                $value,
                $iterableType->iterableItemType,
                $iterableContext,
                $extensions,
            );

            if ($value instanceof AbstractPaginator || $value instanceof AbstractCursorPaginator) {
                return $this->transformPaginator($value, $transformed, $this->config->wrap);
            }

            // Once wrapping applies, as in a response, a nested data iterable takes the global wrap key, as in Spatie.
            return $iterableType->kind->isDataCollectable()
                && $context->wrapExecutionType !== WrapExecutionType::Disabled
                && $this->config->wrap !== null
                    ? [$this->config->wrap => $transformed]
                    : $transformed;
        }

        if (is_array($value)) {
            return $this->filterArray(
                $value,
                $context->only?->child($property->name),
                $context->except?->child($property->name),
            );
        }

        if (! $context->transformValues) {
            return $value;
        }

        return $this->transformBuiltIn($value);
    }

    /**
     * Resolve wrapping behavior for a nested transformable value.
     *
     * @param BaseData|BaseDataCollectable<array-key, *> $value
     */
    protected function resolveWrapExecutionType(
        BaseData|BaseDataCollectable $value,
        TransformationContext $context,
    ): WrapExecutionType {
        if ($context->wrapExecutionType === WrapExecutionType::Disabled) {
            return WrapExecutionType::Disabled;
        }

        if ($value instanceof BaseData) {
            return WrapExecutionType::TemporarilyDisabled;
        }

        return WrapExecutionType::Enabled;
    }

    /**
     * Ensure every nested partial path starts with a visible property of the data class.
     *
     * Flat selections of unknown names select nothing, as upstream allows.
     */
    protected function ensureNestedPartialsExist(DataClass $dataClass, TransformationContext $context): void
    {
        foreach ([
            'include' => $context->include,
            'exclude' => $context->exclude,
            'only' => $context->only,
            'except' => $context->except,
        ] as $operation => $tree) {
            if ($tree === null) {
                continue;
            }

            foreach ($tree->nestedProperties as $name) {
                $property = $dataClass->properties[$name] ?? null;

                if ($property === null || ($property->hidden && ! $context->constructable)) {
                    throw CannotPerformPartialOnDataField::missingProperty($operation, $name, $dataClass->name);
                }
            }
        }
    }

    /**
     * Merge a reached data instance's partials into its local context.
     *
     * @param BaseData|BaseDataCollectable<array-key, *> $value
     */
    protected function mergeInstancePartials(
        BaseData|BaseDataCollectable $value,
        TransformationContext $context,
    ): TransformationContext {
        if ($context->constructable
            || ! $value instanceof IncludeableData
            || ! $value->hasPartialsDefinition()
        ) {
            return $context;
        }

        return $context->withMergedPartials($value->getPartialsDefinition()->resolve(
            $value,
            consumeTemporary: true,
        ));
    }

    /**
     * Get a custom transformer for a property value.
     *
     * @param array<string, object> $extensions
     */
    protected function propertyTransformer(
        DataProperty $property,
        mixed $value,
        TransformationContext $context,
        array &$extensions,
    ): ?Transformer {
        if ($property->transformer !== null) {
            $key = 'attribute-transformer:' . spl_object_id($property->transformer);

            if (! isset($extensions[$key])) {
                /** @var WithCastAndTransformer|WithTransformer $attribute */
                $attribute = $property->transformer->newInstance();
                $extensions[$key] = $attribute->get();
            }

            /** @var Transformer */
            return $extensions[$key];
        }

        if (($transformer = $this->runtimeTransformer($value, $context, $extensions)) !== null) {
            return $transformer;
        }

        foreach ($property->configuredTransformers as $transformer) {
            return $this->resolveTransformer($transformer, $extensions);
        }

        return null;
    }

    /**
     * Get an operation transformer matching a runtime value.
     *
     * @param array<string, object> $extensions
     */
    protected function runtimeTransformer(
        mixed $value,
        TransformationContext $context,
        array &$extensions,
    ): ?Transformer {
        foreach ($context->transformers as $transformable => $transformer) {
            if (! $this->matchesTransformable($transformable, $value)) {
                continue;
            }

            return $this->resolveTransformer($transformer, $extensions);
        }

        return null;
    }

    /**
     * Determine if a transformer key matches a runtime value.
     */
    protected function matchesTransformable(string $transformable, mixed $value): bool
    {
        if (! is_object($value)) {
            return get_debug_type($value) === $transformable;
        }

        return $value::class === $transformable || is_a($value, $transformable);
    }

    /**
     * Resolve one transformer once for the current root operation.
     *
     * @param class-string<Transformer>|Transformer $transformer
     * @param array<string, object> $extensions
     */
    protected function resolveTransformer(
        Transformer|string $transformer,
        array &$extensions,
    ): Transformer {
        if ($transformer instanceof Transformer) {
            return $transformer;
        }

        $key = 'transformer:' . $transformer;

        /** @var Transformer */
        return $extensions[$key] ??= $this->container->make($transformer);
    }

    /**
     * Get the declared iterable type, with item metadata, that receives the runtime value.
     */
    protected function iterableTypeForValue(DataProperty $property, mixed $value): ?NamedType
    {
        foreach ($property->type->getIterableTypes() as $type) {
            if ($type->acceptsValue($value)) {
                return $type;
            }
        }

        // A lazy closure's result is not checked against the declared container, so data items in another
        // iterable are still transformed rather than output as objects.
        return is_iterable($value) ? $property->type->getDataCollectableType() : null;
    }

    /**
     * Transform typed iterable items while preserving supported containers.
     *
     * @param iterable<array-key, mixed> $items
     * @param array<string, object> $extensions
     * @return array<array-key, mixed>
     */
    protected function transformIterable(
        DataProperty $property,
        iterable $items,
        Type $itemType,
        TransformationContext $context,
        array &$extensions,
    ): array {
        $transformed = [];

        foreach ($items as $key => $item) {
            $transformed[$key] = $this->transformIterableItem(
                $property,
                $item,
                $itemType,
                $context,
                $extensions,
            );
        }

        return $transformed;
    }

    /**
     * Transform one typed iterable item.
     *
     * @param array<string, object> $extensions
     */
    protected function transformIterableItem(
        DataProperty $property,
        mixed $value,
        Type $type,
        TransformationContext $context,
        array &$extensions,
    ): mixed {
        if ($value === null) {
            return null;
        }

        if (($transformer = $this->runtimeTransformer($value, $context, $extensions)) !== null) {
            return $transformer->transform($property, $value, $context);
        }

        if ($value instanceof BaseData || $value instanceof BaseDataCollectable) {
            $context = $context->withWrapExecutionType(
                $this->resolveWrapExecutionType($value, $context),
            );

            return $this->transformNested(
                $value,
                $context,
                $extensions,
            );
        }

        foreach ($type->getNamedTypes() as $namedType) {
            if ($namedType->iterableItemType !== null && $namedType->acceptsValue($value)) {
                return $this->transformIterable(
                    $property,
                    $value,
                    $namedType->iterableItemType,
                    $context,
                    $extensions,
                );
            }
        }

        return $this->transformBuiltIn($value);
    }

    /**
     * Transform one fixed built-in value.
     */
    protected function transformBuiltIn(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            if ($this->dateTimezone !== null) {
                $value = DateTimeImmutable::createFromInterface($value)
                    ->setTimezone($this->dateTimezone);
            }

            return $value->format(ltrim($this->config->dateFormats[0], '!'));
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        return $value;
    }

    /**
     * Apply resolved partials to an unchanged nested data value.
     *
     * @param BaseData|BaseDataCollectable<array-key, *> $value
     */
    protected function propagatePartials(
        BaseData|BaseDataCollectable $value,
        TransformationContext $context,
        string $property,
    ): void {
        if (! $context->hasPartials() || ! $value instanceof IncludeableData) {
            return;
        }

        $definitions = $context->partialsForNestedProperty($property);

        if (! PartialsDefinition::hasResolved($definitions)) {
            return;
        }

        $value->getPartialsDefinition()->addResolved($definitions);
    }

    /**
     * Apply resolved partials to unchanged data items in a typed iterable.
     *
     * @param iterable<mixed, mixed> $items
     */
    protected function propagateIterablePartials(
        iterable $items,
        TransformationContext $context,
        string $property,
    ): void {
        if (! $context->hasPartials()) {
            return;
        }

        $definitions = $context->partialsForNestedProperty($property);

        if (! PartialsDefinition::hasResolved($definitions)) {
            return;
        }

        foreach ($items as $item) {
            if ($item instanceof IncludeableData) {
                $item->getPartialsDefinition()->addResolved($definitions);
            }
        }
    }

    /**
     * Apply only and except selections to a plain array value.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    protected function filterArray(
        array $value,
        ?PartialTree $only,
        ?PartialTree $except,
    ): array {
        if ($except?->all) {
            $value = [];
        } elseif ($except !== null) {
            foreach ($except->children as $key => $partial) {
                if ($partial->selected || $partial->all) {
                    unset($value[$key]);
                } elseif (array_key_exists($key, $value) && is_array($value[$key])) {
                    $value[$key] = $this->filterArray(
                        $value[$key],
                        null,
                        $partial,
                    );
                }
            }
        }

        if ($only === null || $only->children === []) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (! isset($only->children[$key])) {
                unset($value[$key]);

                continue;
            }

            $partial = $only->children[$key];

            if ($partial->children !== [] && is_array($item)) {
                $value[$key] = $this->filterArray(
                    $item,
                    $partial,
                    null,
                );
            }
        }

        return $value;
    }
}
