<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi\Concerns;

use ArrayObject;
use Generator;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Concerns\AsPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SerializationPass;
use Hypervel\Http\Resources\Exceptions\ResourceClassNotFoundException;
use Hypervel\Http\Resources\JsonApi\Exceptions\ResourceIdentificationException;
use Hypervel\Http\Resources\JsonApi\JsonApiRequest;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Hypervel\Http\Resources\JsonApi\RelationResolver;
use Hypervel\Http\Resources\MissingValue;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\StrCache;
use JsonSerializable;
use LogicException;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use WeakMap;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
use function basename;
use function count;
use function explode;
use function get_object_vars;
use function is_array;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function method_exists;
use function serialize;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

trait ResolvesJsonApiElements
{
    /**
     * The default maximum relationship depth.
     */
    protected const int DEFAULT_MAX_RELATIONSHIP_DEPTH = 5;

    /**
     * Determine whether the resource respects fields and includes from the request.
     */
    protected bool $usesRequestQueryString = true;

    /**
     * Determine whether included relationship for the resource from eager loaded relationship.
     */
    protected bool $includesPreviouslyLoadedRelationships = false;

    /**
     * The requested relationships for the resource.
     *
     * @var null|array<int, string>
     */
    protected ?array $requestedRelationships = null;

    /**
     * Cached loaded relationships map.
     *
     * @internal
     * @var null|array<int, array{0: JsonApiResource, 1: string, 2: string, 3: ?string, 4: ?JsonApiResource}>
     */
    protected ?array $loadedRelationshipsMap = null;

    /**
     * Cached loaded relationship identifiers.
     *
     * @var array<array-key, mixed>
     */
    protected array $loadedRelationshipIdentifiers = [];

    /**
     * The identities the response already holds in full, shared by its primary resources.
     *
     * @internal
     * @var null|ArrayObject<string, true>
     */
    protected ?ArrayObject $resolvedIdentities = null;

    /**
     * Whether each resource class uses the default relationship loader.
     *
     * @var array<class-string, bool>
     */
    protected static array $loadsRelationshipsByDefault = [];

    /**
     * The maximum relationship depth.
     */
    public static int $maxRelationshipDepth = self::DEFAULT_MAX_RELATIONSHIP_DEPTH;

    /**
     * Specify the maximum relationship depth.
     *
     * The depth limit persists in a static property for the worker lifetime
     * and affects every subsequent JSON:API resource resolution.
     *
     * @param non-negative-int $depth
     */
    #[BootOnly]
    public static function maxRelationshipDepth(int $depth): void
    {
        static::$maxRelationshipDepth = max(0, $depth);
    }

    /**
     * Resolve `data` for the resource.
     *
     * @return array<string, mixed>
     */
    protected function resolveResourceObject(JsonApiRequest $request): array
    {
        if ($this->loadedRelationshipsMap === null) {
            static::prepareResourceRelationships(new Collection([$this]), $request);
        }

        $resourceType = $this->resolveResourceType($request);

        return [
            'id' => $this->resolveResourceIdentifier($request),
            'type' => $resourceType,
            ...array_map(static fn ($value) => (object) $value, array_filter([
                'attributes' => $this->resolveResourceAttributes($request, $resourceType),
                'relationships' => $this->resolveResourceRelationshipIdentifiers($request),
                'links' => $this->resolveResourceLinks($request),
                'meta' => $this->resolveResourceMetaInformation($request),
            ])),
        ];
    }

    /**
     * Resolve the resource's identifier.
     *
     * @throws ResourceIdentificationException
     */
    public function resolveResourceIdentifier(JsonApiRequest $request): string
    {
        if (! is_null($resourceId = $this->toId($request))) {
            return $resourceId;
        }

        if (! $this->resource instanceof Model && (! is_object($this->resource) || ! method_exists($this->resource, 'getKey'))) {
            throw ResourceIdentificationException::attemptingToDetermineIdFor($this);
        }

        $resourceId = $this->resource->getKey();

        if ($resourceId === null) {
            throw ResourceIdentificationException::attemptingToDetermineIdFor($this);
        }

        return (string) $resourceId;
    }

    /**
     * Resolve the resource's type.
     *
     * @throws ResourceIdentificationException
     */
    public function resolveResourceType(JsonApiRequest $request): string
    {
        if (! is_null($resourceType = $this->toType($request))) {
            return $resourceType;
        }

        if (static::class !== JsonApiResource::class) {
            return StrCache::pluralStudly(StrCache::snake(basename(class_basename(static::class), 'Resource')));
        }

        if (! $this->resource instanceof Model) {
            throw ResourceIdentificationException::attemptingToDetermineTypeFor($this);
        }

        $modelClassName = $this->resource::class;

        $morphMap = Relation::getMorphAlias($modelClassName);

        return StrCache::pluralStudly(StrCache::snake(
            $morphMap !== $modelClassName ? (string) $morphMap : class_basename($modelClassName)
        ));
    }

    /**
     * Resolve the resource's attributes.
     *
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException
     */
    protected function resolveResourceAttributes(JsonApiRequest $request, string $resourceType): array
    {
        $data = $this->toAttributes($request);

        if ($data instanceof Arrayable) {
            $data = $data->toArray();
        } elseif ($data instanceof JsonSerializable) {
            $data = (new Collection($data->jsonSerialize()))->all();
        }

        $usesSparseFieldset = $this->usesRequestQueryString && $request->hasSparseFieldset($resourceType);

        $sparseFieldset = $usesSparseFieldset ? $request->sparseFields($resourceType) : [];

        $attributes = [];

        foreach ($this->filter($data) as $key => $value) {
            if (is_int($key) && is_string($value)) {
                $attributes[$value] = $this->resource->{$value};
            } else {
                $attributes[$key] = $value;
            }
        }

        if ($usesSparseFieldset) {
            $attributes = Arr::only($attributes, $sparseFieldset);
        }

        foreach ($attributes as $key => $value) {
            $attributes[$key] = value($value, $request);
        }

        return $this->filter($attributes);
    }

    /**
     * Resolve `relationships` for the resource's data object.
     *
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException
     */
    protected function resolveResourceRelationshipIdentifiers(JsonApiRequest $request): array
    {
        if (! $this->resource instanceof Model) {
            return [];
        }

        $this->compileResourceRelationships($request);

        return array_map(
            static fn ($relation) => $relation ?? ['data' => null],
            $this->filter($this->loadedRelationshipIdentifiers)
        );
    }

    /**
     * Compile resource relationships.
     */
    protected function compileResourceRelationships(JsonApiRequest $request): void
    {
        if (! is_null($this->loadedRelationshipsMap)) {
            return;
        }

        $resourceRelationships = $this->getResourceRelationships($request);

        if ($resourceRelationships->isEmpty()) {
            $this->loadedRelationshipsMap = $this->loadedRelationshipIdentifiers = [];

            return;
        }

        foreach ($resourceRelationships as $name => $resolver) {
            if (! $this->resource->relationLoaded((string) $name)) {
                $this->resource->loadMissing(array_map(strval(...), $resourceRelationships->keys()->all()));

                break;
            }
        }

        $this->loadedRelationshipsMap = [];
        $identifiers = [];

        foreach ($resourceRelationships as $resolver) {
            $related = $resolver->handle($this->resource);

            foreach ($this->compileResourceRelationshipUsingResolver($request, $this->resource, $resolver, $related) as $name => $identifier) {
                $identifiers[$name] = $identifier;
            }
        }

        $this->loadedRelationshipIdentifiers = $identifiers;
    }

    /**
     * Compile resource relations.
     *
     * @param null|Collection<array-key, JsonApiResource|Model>|JsonApiResource|Model $relatedModels
     * @return Generator<string, mixed>
     */
    protected function compileResourceRelationshipUsingResolver(
        JsonApiRequest $request,
        mixed $resource,
        RelationResolver $relationResolver,
        Collection|JsonApiResource|Model|null $relatedModels
    ): Generator {
        $relationName = $relationResolver->relationName;
        $resourceClass = $relationResolver->resourceClass();
        $requestedRelationships = $this->requestedResourceRelationships($request, $relationName);

        // Relationship is a collection of models...
        if ($relatedModels instanceof Collection) {
            $relatedModels = $relatedModels->values();

            if ($relatedModels->isEmpty()) {
                yield $relationName => ['data' => $relatedModels];

                return;
            }

            // Default loading stays batched across parents in prepareResourceRelationships().
            if (! empty($requestedRelationships) && ! $this->usesDefaultRelationshipLoading()) {
                $models = $relatedModels
                    ->map(static fn (JsonApiResource|Model $related): mixed => $related instanceof JsonApiResource
                        ? ($related->usesRequestQueryString ? $related->resource : null)
                        : $related)
                    ->whereInstanceOf(Model::class);

                if ($models->isNotEmpty()) {
                    $this->loadMissingRequestedRelationships($request, $models, $resourceClass, $requestedRelationships);
                }
            }

            $relationship = $resource->{$relationName}();

            $pivotAccessor = $relationship instanceof BelongsToMany ? $relationship->getPivotAccessor() : null;
            $identifiers = [];
            $seen = [];

            foreach ($relatedModels as $related) {
                $origin = $related instanceof JsonApiResource ? $related : null;
                $relatedResource = $origin !== null ? $this->cloneRelatedResource($origin) : $this->makeRelatedResource($related, $resourceClass);

                $relatedResource->requestedRelationships = $relatedResource->usesRequestQueryString ? $requestedRelationships : [];

                $identifier = $relatedResource->resolveResourceIdentifierObject($request);
                $type = $identifier['type'];
                $id = $identifier['id'];

                // Duplicate instances can carry different loaded descendants that still need merging.
                $this->loadedRelationshipsMap[] = [$relatedResource, $type, $id, $pivotAccessor, $origin];

                if (isset($seen[$type][$id])) {
                    if ($seen[$type][$id] || isset($identifier['meta'])) {
                        throw new LogicException(sprintf(
                            'Relationship [%s::%s] contains repeated resource [%s:%s] with identifier metadata. Expose the associations as separate resources.',
                            $resource::class,
                            $relationName,
                            $type,
                            $id,
                        ));
                    }

                    continue;
                }

                $seen[$type][$id] = isset($identifier['meta']);
                $identifiers[] = $identifier;
            }

            yield $relationName => ['data' => $identifiers];

            return;
        }

        // Relationship is a single model...
        $relatedModel = $relatedModels instanceof JsonApiResource ? $relatedModels->resource : $relatedModels;

        if (is_null($relatedModel)) {
            yield $relationName => null;

            return;
        }
        if ($relatedModel instanceof Model && ($relatedModel instanceof Pivot
            || isset(class_uses_recursive($relatedModel)[AsPivot::class]))) {
            yield $relationName => new MissingValue;

            return;
        }

        $origin = $relatedModels instanceof JsonApiResource ? $relatedModels : null;
        $relatedResource = $origin !== null ? $this->cloneRelatedResource($origin) : $this->makeRelatedResource($relatedModel, $resourceClass);

        $relatedResource->requestedRelationships = $relatedResource->usesRequestQueryString ? $requestedRelationships : [];

        $identifier = $relatedResource->resolveResourceIdentifierObject($request);
        $this->loadedRelationshipsMap[] = [$relatedResource, $identifier['type'], $identifier['id'], null, $origin];

        yield $relationName => ['data' => $identifier];
    }

    /**
     * Clone a supplied resource with fresh relationship traversal state.
     */
    protected function cloneRelatedResource(JsonApiResource $resource): JsonApiResource
    {
        $resource = clone $resource;
        $resource->loadedRelationshipsMap = null;
        $resource->loadedRelationshipIdentifiers = [];
        $resource->resolvedIdentities = null;
        $resource->includedResources = null;

        return $resource;
    }

    /**
     * Create a resource for the related model.
     *
     * @param null|class-string<JsonApiResource> $resourceClass
     */
    protected function makeRelatedResource(Model $relatedModel, ?string $resourceClass): JsonApiResource
    {
        // Only absent mappings fall back; failures in configured resources must propagate.
        if ($resourceClass !== null) {
            $relatedResource = $relatedModel->toResource($resourceClass);
        } else {
            try {
                $relatedResource = $relatedModel->toResource();
            } catch (ResourceClassNotFoundException $exception) {
                if ($exception->getModel() !== $relatedModel) {
                    throw $exception;
                }

                $relatedResource = new JsonApiResource($relatedModel);
            }
        }

        if (! $relatedResource instanceof JsonApiResource) {
            $relatedResource = new JsonApiResource($relatedResource->resource);
        }

        return $this->usesRequestQueryString ? $relatedResource : $relatedResource->ignoreFieldsAndIncludesInQueryString();
    }

    /**
     * Resolve a relationship identifier and its optional metadata.
     *
     * @return array{id: string, type: string, meta?: object}
     */
    protected function resolveResourceIdentifierObject(JsonApiRequest $request): array
    {
        $type = $this->resolveResourceType($request);
        $id = $this->resolveResourceIdentifier($request);
        $meta = $this->filter($this->toIdentifierMeta($request));

        return [
            'id' => $id,
            'type' => $type,
            ...$meta !== [] ? ['meta' => (object) $meta] : [],
        ];
    }

    /**
     * Load the requested relationships that are missing on the given models at once.
     *
     * @internal
     * @param Collection<array-key, Model> $models
     */
    public function loadMissingRequestedRelationshipsOn(JsonApiRequest $request, Collection $models): void
    {
        $requestedRelationships = (new Collection($this->requestedResourceRelationships($request)))
            ->flatMap(fn ($relationship) => [
                $relationship,
                ...array_map(fn ($nested) => $relationship . '.' . $nested, $this->requestedResourceRelationships($request, $relationship)),
            ])
            ->all();

        if (! empty($requestedRelationships)) {
            $this->loadMissingRequestedRelationships($request, $models, static::class, $requestedRelationships);
        }
    }

    /**
     * Load the requested relationships that are missing on the given related models.
     *
     * Collection loading starts on the first resource with every root model, then recurses with each nested batch.
     * Overrides must apply constraints to the supplied models, which may belong to different parents.
     *
     * @param Collection<array-key, Model> $relatedModels
     * @param null|class-string<JsonApiResource> $resourceClass
     * @param array<int, string> $requestedRelationships
     */
    protected function loadMissingRequestedRelationships(
        JsonApiRequest $request,
        Collection $relatedModels,
        ?string $resourceClass,
        array $requestedRelationships
    ): void {
        // Eager loading uses the first model's class and connection for the whole group.
        $relatedModels->groupBy(fn ($relatedModel) => serialize([$relatedModel::class, $relatedModel->getConnectionName()]))->each(function ($relatedModels) use ($request, $resourceClass, $requestedRelationships) {
            // Existing resources may need constructor arguments unavailable to this optional preload.
            // Skip reconstruction failures; actual rendering validates resources and rescue preserves cancellation.
            // @phpstan-ignore method.nonObject (a group has at least one model)
            $relatedResource = rescue(fn () => $relatedModels->first()->toResource($resourceClass), report: false);

            if (! $relatedResource instanceof JsonApiResource || ! $relatedResource->usesRequestQueryString) {
                return;
            }

            $resourceRelationships = $relatedResource->relationshipResolvers(
                $request,
                array_map(static fn ($relationship) => explode('.', $relationship, 2)[0], $requestedRelationships)
            );

            if ($resourceRelationships === []) {
                return;
            }

            $relatedModels = new EloquentCollection($relatedModels->all());
            $relatedModels->loadMissing(array_map(strval(...), array_keys($resourceRelationships)));

            foreach ($resourceRelationships as $relationResolver) {
                $relationName = $relationResolver->relationName;
                $nestedRelationships = (new Collection($requestedRelationships))
                    ->filter(fn ($relationship) => str_starts_with($relationship, $relationName . '.'))
                    ->map(fn ($relationship) => substr($relationship, strlen($relationName) + 1))
                    ->values()
                    ->all();

                if (empty($nestedRelationships)) {
                    continue;
                }

                $this->loadMissingRequestedRelationships(
                    $request,
                    $relatedModels->toBase()->map->getRelation($relationName)->flatten(1)->filter(),
                    $relationResolver->resourceClass(),
                    $nestedRelationships,
                );
            }
        });
    }

    /**
     * Determine whether the resource uses the framework's default relationship loader.
     *
     * @internal
     */
    public function usesDefaultRelationshipLoading(): bool
    {
        return static::$loadsRelationshipsByDefault[static::class] ??= (new ReflectionMethod(static::class, 'loadMissingRequestedRelationships'))->class === self::class;
    }

    /**
     * Get the requested relationships for this resource or one of its relationships.
     *
     * @return array<int, string>
     */
    protected function requestedResourceRelationships(JsonApiRequest $request, ?string $relationName = null): array
    {
        if (is_null($this->requestedRelationships)) {
            if ($this->includesPreviouslyLoadedRelationships) {
                return is_null($relationName) ? array_map(strval(...), array_keys($this->resource->getRelations())) : [];
            }

            return $this->usesRequestQueryString ? $request->sparseIncluded($relationName) ?? [] : [];
        }

        if (is_null($relationName)) {
            $requested = (new Collection($this->requestedRelationships))
                ->map(fn ($relationship) => explode('.', $relationship, 2)[0]);

            if ($this->includesPreviouslyLoadedRelationships) {
                $requested->push(...array_map(strval(...), array_keys($this->resource->getRelations())));
            }

            return $requested->unique()->values()->all();
        }

        return (new Collection($this->requestedRelationships))
            ->filter(fn ($relationship) => str_starts_with($relationship, $relationName . '.'))
            ->map(fn ($relationship) => substr($relationship, strlen($relationName) + 1))
            ->values()
            ->all();
    }

    /**
     * Get the declared resolvers for the requested resource relationships.
     *
     * @return Collection<array-key, RelationResolver>
     */
    protected function getResourceRelationships(JsonApiRequest $request): Collection
    {
        return new Collection($this->relationshipResolvers($request));
    }

    /**
     * Resolve requested relationships in declaration order.
     *
     * @param null|array<int, string> $requested
     * @return array<array-key, RelationResolver>
     */
    private function relationshipResolvers(JsonApiRequest $request, ?array $requested = null): array
    {
        $declared = Arr::from($this->toRelationships($request));
        $requested = array_fill_keys($requested ?? $this->requestedResourceRelationships($request), true);
        $relationships = [];

        foreach ($declared as $name => $value) {
            if (is_int($name) && is_string($value)) {
                $name = $value;
                $value = null;
            }

            if (isset($requested[$name])) {
                // @phpstan-ignore argument.type (the resolver checks that a named resource class exists)
                $relationships[$name] = new RelationResolver((string) $name, $value);
            } elseif (is_string($value)) {
                // A missing resource class is a configuration error even when the client omits the relationship.
                RelationResolver::validateResourceClass((string) $name, $value);
            }
        }

        return $relationships;
    }

    /**
     * Load requested relationships in batches before serializing their attributes.
     *
     * @internal
     * @param Collection<array-key, JsonApiResource> $resources
     */
    public static function prepareResourceRelationships(Collection $resources, JsonApiRequest $request): void
    {
        while ($resources->isNotEmpty()) {
            // A lone resource has nothing to batch; compiling it loads what is missing.
            if ($resources->count() > 1) {
                $groups = [];

                foreach ($resources as $resource) {
                    if (! $resource->resource instanceof Model || $resource->loadedRelationshipsMap !== null) {
                        continue;
                    }

                    $model = $resource->resource;

                    foreach ($resource->getResourceRelationships($request) as $resolver) {
                        $relationship = $resolver->relationName;

                        if ($model->relationLoaded($relationship)) {
                            continue;
                        }

                        // Eager loading uses the first model's class and connection for the whole group.
                        $key = serialize([$model::class, $model->getConnectionName(), $relationship]);
                        $groups[$key] ??= [$model->newCollection(), $relationship];
                        $groups[$key][0]->push($model);
                    }
                }

                foreach ($groups as [$models, $relationship]) {
                    $models->loadMissing($relationship);
                }
            }

            $next = new Collection;

            foreach ($resources as $resource) {
                if (! $resource->resource instanceof Model) {
                    continue;
                }

                $resource->compileResourceRelationships($request);

                foreach ($resource->loadedRelationshipsMap ?? [] as [$relatedResource]) {
                    // Only requested tails advance; already-loaded cycles belong to the emission walk.
                    if (! empty($relatedResource->requestedRelationships)) {
                        $next->push($relatedResource->includePreviouslyLoadedRelationships());
                    }
                }
            }

            $resources = $next;
        }
    }

    /**
     * Resolve `included` for the resource.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function resolveIncludedResourceObjects(JsonApiRequest $request): Collection
    {
        if (! $this->resource instanceof Model) {
            return new Collection;
        }

        if ($this->loadedRelationshipsMap === null) {
            static::prepareResourceRelationships(new Collection([$this]), $request);
        }

        if ($this->loadedRelationshipsMap === []) {
            return new Collection;
        }

        $relations = new Collection;
        $index = 0;

        // Map each original instance and type to true for primary data, or to loaded relationship names per resource class.
        $visitedObjects = new WeakMap;
        $expandedRelationships = new WeakMap;

        $visitedObjects[$this->resource] = [
            $this->resolveResourceType($request) => true,
        ];

        // @phpstan-ignore argument.type (the relationships were collected above)
        while ($index < count($this->loadedRelationshipsMap)) {
            [$resourceInstance, $type, $id, $pivotAccessor, $origin] = $this->loadedRelationshipsMap[$index];

            $underlyingResource = $resourceInstance->resource;

            $visited = is_object($underlyingResource) && isset($visitedObjects[$underlyingResource][$type]);
            $expansionOwner = $origin ?? ($underlyingResource instanceof Model ? $underlyingResource : $resourceInstance);
            $requested = array_fill_keys($resourceInstance->requestedRelationships ?? [], true);

            if ($visited) {
                if ($resourceInstance->loadedRelationshipsMap !== null) {
                    // Requested paths retain each occurrence's resolvers; repeated tails need no second walk.
                    if (array_diff_key($requested, $expandedRelationships[$expansionOwner][$resourceInstance::class][$type] ?? []) === []) {
                        ++$index;
                        continue;
                    }
                } elseif ($origin === null || ! $underlyingResource instanceof Model || $visitedObjects[$underlyingResource][$type] === true) {
                    // Keep primary linkage authoritative and avoid rediscovering synthesized or non-model resources.
                    ++$index;
                    continue;
                }
            } elseif (is_object($underlyingResource)) {
                $visitedObjects[$underlyingResource] ??= [];
                $visitedObjects[$underlyingResource][$type] = [];
            }

            $expandedRelationships[$expansionOwner] ??= [];
            $expandedRelationships[$expansionOwner][$resourceInstance::class][$type]
                = ($expandedRelationships[$expansionOwner][$resourceInstance::class][$type] ?? []) + $requested;

            if ($pivotAccessor !== null && $underlyingResource instanceof Model) {
                // Association data belongs on identifiers; preserve the original model for cycle tracking and callers.
                $resourceInstance = clone $resourceInstance;
                $resourceInstance->resource = (clone $underlyingResource)->unsetRelation($pivotAccessor);
            }

            if ($visited && $resourceInstance->loadedRelationshipsMap === null) {
                $resourceInstance->includePreviouslyLoadedRelationships();
                $names = array_fill_keys($resourceInstance->getResourceRelationships($request)->keys()->all(), true);
                $known = $visitedObjects[$underlyingResource][$type][$resourceInstance::class] ?? [];
                $names = array_diff_key($names, $known);

                if ($names === []) {
                    ++$index;
                    continue;
                }

                // Implicit linkage expands once per name; re-running inverse closures can make chaperone graphs quadratic.
                $resourceInstance->requestedRelationships = array_map(strval(...), array_keys($names));
                $resourceInstance->includesPreviouslyLoadedRelationships = false;
            }

            $uniqueKey = $id . ':' . $type;
            $resolved = ! $visited && isset($this->resolvedIdentities[$uniqueKey]);

            if ($visited) {
                $data = ['relationships' => $resourceInstance->resolveResourceRelationshipIdentifiers($request)];
            } elseif ($resolved) {
                // Only the first copy's attributes, links and meta reach the response; later copies add linkage.
                $data = ['relationships' => $resourceInstance->includePreviouslyLoadedRelationships()->resolveResourceRelationshipIdentifiers($request)];
            } else {
                $data = $resourceInstance->includePreviouslyLoadedRelationships()->resolve($request)['data'];

                if ($this->resolvedIdentities !== null) {
                    $this->resolvedIdentities[$uniqueKey] = true;
                }
            }

            if ($underlyingResource instanceof Model && $visitedObjects[$underlyingResource][$type] !== true) {
                $visitedObjects[$underlyingResource][$type][$resourceInstance::class]
                    = ($visitedObjects[$underlyingResource][$type][$resourceInstance::class] ?? [])
                    + array_fill_keys(array_keys($resourceInstance->loadedRelationshipIdentifiers), true);
            }

            array_push($this->loadedRelationshipsMap, ...($resourceInstance->loadedRelationshipsMap ?? []));

            if ($resolved && $data['relationships'] === []) {
                ++$index;
                continue;
            }

            $relations->push([
                'id' => $id,
                'type' => $type,
                '_uniqueKey' => $uniqueKey,
                ...array_filter([
                    'attributes' => Arr::get($data, 'attributes'),
                    'relationships' => Arr::get($data, 'relationships'),
                    'links' => Arr::get($data, 'links'),
                    'meta' => Arr::get($data, 'meta'),
                ]),
            ]);

            ++$index;
        }

        return $relations;
    }

    // REMOVED: includedResourceHash; JSON:API type/id defines uniqueness, with association data on identifiers.

    /**
     * Resolve included resources and preserve linkage when combining duplicate identities.
     *
     * @internal
     * @param Collection<array-key, JsonApiResource> $resources
     * @return list<array<string, mixed>>
     */
    public static function resolveIncludedResources(Collection $resources, JsonApiRequest $request, int $jsonOptions): array
    {
        static::prepareResourceRelationships($resources, $request);

        $roots = [];
        /** @var ArrayObject<string, true> $resolvedIdentities */
        $resolvedIdentities = new ArrayObject;

        foreach ($resources as $resource) {
            if ($resource->resource instanceof Model) {
                $type = $resource->resolveResourceType($request);
                $id = $resource->resolveResourceIdentifier($request);

                $roots[$type][$id] = $resource;
                $resolvedIdentities[$id . ':' . $type] = true;
            }
        }

        // The included models share one serialization pass, as a collection's resources do.
        return SerializationPass::run(static function () use ($resources, $request, $roots, $resolvedIdentities, $jsonOptions): array {
            $included = [];
            $positions = [];
            $identifiers = [];

            foreach ($resources as $resource) {
                $resource->resolvedIdentities = $resolvedIdentities;

                try {
                    $entries = $resource->resolveIncludedResourceObjects($request);
                } finally {
                    $resource->resolvedIdentities = null;
                }

                foreach ($entries as $entry) {
                    $key = $entry['_uniqueKey'];
                    $relationships = (array) ($entry['relationships'] ?? []);
                    $root = $roots[$entry['type']][$entry['id']] ?? null;

                    if ($root !== null) {
                        $identifiers[$key] ??= [];
                        static::mergeResourceRelationships($root->loadedRelationshipIdentifiers, $relationships, $identifiers[$key], $jsonOptions);
                    } elseif (isset($positions[$key])) {
                        $position = $positions[$key];
                        $identifiers[$key] ??= [];
                        static::mergeResourceRelationships($included[$position]['relationships'], $relationships, $identifiers[$key], $jsonOptions);
                    } else {
                        $positions[$key] = count($included);
                        $entry['relationships'] = $relationships;
                        unset($entry['_uniqueKey']);
                        $included[] = $entry;
                    }
                }
            }

            foreach ($included as &$entry) {
                if ($entry['relationships'] === []) {
                    unset($entry['relationships']);
                } else {
                    $entry['relationships'] = (object) $entry['relationships'];
                }
            }
            unset($entry);

            return $included;
        });
    }

    /**
     * Merge relationship linkage without discarding descendants of duplicate resources.
     *
     * @param array<array-key, mixed> $relationships
     * @param array<array-key, mixed> $additional
     * @param array<array-key, array<array-key, array<array-key, mixed>>> $identifiers
     */
    protected static function mergeResourceRelationships(array &$relationships, array $additional, array &$identifiers, int $jsonOptions): void
    {
        foreach ($additional as $name => $relationship) {
            if (! array_key_exists($name, $relationships)) {
                $relationships[$name] = $relationship;
                continue;
            }

            if ($relationships[$name] instanceof MissingValue) {
                continue;
            }

            if (! isset($relationships[$name]['data'])) {
                if (isset($relationship['data'])) {
                    $relationships[$name]['data'] = $relationship['data'];
                }
                continue;
            }

            $data = &$relationships[$name]['data'];
            $incoming = $relationship['data'] ?? null;

            if ($data instanceof Collection) {
                $data = $data->all();
            }

            $incoming = $incoming instanceof Collection ? $incoming->all() : $incoming;

            if ($incoming === null) {
                continue;
            }

            $isList = array_is_list($data);

            if (! isset($identifiers[$name])) {
                $identifiers[$name] = [];

                foreach ($isList ? $data : [$data] as $identifier) {
                    $identifiers[$name][$identifier['type']][$identifier['id']] = $identifier['meta'] ?? null;
                }
            }

            foreach ($isList ? $incoming : [$incoming] as $identifier) {
                if (! array_key_exists($identifier['id'], $identifiers[$name][$identifier['type']] ?? [])) {
                    if ($isList) {
                        $identifiers[$name][$identifier['type']][$identifier['id']] = $identifier['meta'] ?? null;
                        $data[] = $identifier;
                    }

                    continue;
                }

                $known = $identifiers[$name][$identifier['type']][$identifier['id']];
                $meta = $identifier['meta'] ?? null;

                // Honor the response's encoding policy while ignoring object identity and member order.
                if ($known !== $meta && ! static::jsonValuesEqual(
                    json_decode(json_encode($known, $jsonOptions | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR),
                    json_decode(json_encode($meta, $jsonOptions | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR),
                )) {
                    throw new LogicException(sprintf(
                        'Relationship [%s] contains conflicting metadata for resource [%s:%s]. Expose the associations as separate resources.',
                        $name,
                        $identifier['type'],
                        $identifier['id'],
                    ));
                }
            }
        }
    }

    /**
     * Compare decoded JSON values while preserving scalar types and list order.
     */
    protected static function jsonValuesEqual(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ($left instanceof stdClass && $right instanceof stdClass) {
            $left = get_object_vars($left);
            $right = get_object_vars($right);
        } elseif (! is_array($left) || ! is_array($right)) {
            return false;
        }

        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $key => $value) {
            if (! array_key_exists($key, $right) || ! static::jsonValuesEqual($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve the links for the resource.
     *
     * @return array<string, mixed>
     */
    protected function resolveResourceLinks(JsonApiRequest $request): array
    {
        return $this->toLinks($request);
    }

    /**
     * Resolve the meta information for the resource.
     *
     * @return array<string, mixed>
     */
    protected function resolveResourceMetaInformation(JsonApiRequest $request): array
    {
        return $this->toMeta($request);
    }

    /**
     * Respect the request's sparse fieldsets and includes.
     *
     * @return $this
     */
    public function respectFieldsAndIncludesInQueryString(bool $value = true): static
    {
        $this->usesRequestQueryString = $value;

        return $this;
    }

    /**
     * Ignore the request's sparse fieldsets and includes.
     *
     * @return $this
     */
    public function ignoreFieldsAndIncludesInQueryString(): static
    {
        return $this->respectFieldsAndIncludesInQueryString(false);
    }

    /**
     * Indicate that relationship should include loaded relationships.
     *
     * @return $this
     */
    public function includePreviouslyLoadedRelationships(): static
    {
        $this->includesPreviouslyLoadedRelationships = true;

        return $this;
    }
}
