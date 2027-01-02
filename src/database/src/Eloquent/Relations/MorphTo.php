<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Relations;

use BadMethodCallException;
use DateTimeInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Concerns\InteractsWithDictionary;
use Hypervel\Support\Arr;
use InvalidArgumentException;
use Override;

use function array_keys;
use function array_map;
use function array_merge;
use function in_array;
use function is_int;
use function is_null;
use function is_string;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
class MorphTo extends BelongsTo
{
    use InteractsWithDictionary;

    /**
     * The type of the polymorphic relation.
     */
    protected string $morphType;

    /**
     * The associated key on the parent model.
     */
    protected ?string $ownerKey;

    /**
     * Indicates if the owner key was taken from the loaded target's type instead of being declared.
     */
    protected bool $ownerKeyInferred = false;

    private bool $inheritConnection = true;

    /** @internal */
    public private(set) bool $eagerLoadingPlaceholder = false;

    /**
     * The models whose relations are being eager loaded.
     *
     * @var EloquentCollection<array-key, TDeclaringModel>
     */
    protected EloquentCollection $models;

    /**
     * All of the models keyed by ID.
     *
     * @var array<int|string, array<int|string, array<array-key, TDeclaringModel>>>
     */
    protected array $dictionary = [];

    /**
     * The date keys to query for, by type and dictionary key.
     *
     * @var array<int|string, array<int|string, DateTimeInterface>>
     */
    private array $dateKeys = [];

    /**
     * A buffer of dynamic calls to query macros.
     *
     * @var list<array{method: string, parameters: array<array-key, mixed>}>
     */
    protected array $macroBuffer = [];

    /**
     * A map of relations to load for each individual morph type.
     *
     * @var array<int|string, array<array-key, mixed>|string>
     */
    protected array $morphableEagerLoads = [];

    /**
     * A map of relationship counts to load for each individual morph type.
     *
     * @var array<int|string, array<array-key, mixed>|string>
     */
    protected array $morphableEagerLoadCounts = [];

    /**
     * A map of constraints to apply for each individual morph type.
     *
     * @var array<int|string, callable(Builder<*>): mixed>
     */
    protected array $morphableConstraints = [];

    /**
     * Create a new morph to relationship instance.
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     */
    public function __construct(Builder $query, Model $parent, string $foreignKey, ?string $ownerKey, string $type, string $relation)
    {
        $this->morphType = $type;

        parent::__construct($query, $parent, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Mark the source-model query built before a morph target is known.
     *
     * @internal
     * @return $this
     */
    public function asEagerLoadingPlaceholder(): static
    {
        $this->eagerLoadingPlaceholder = true;

        return $this;
    }

    #[Override]
    public function getResults()
    {
        if (! $this->eagerLoadingPlaceholder) {
            return parent::getResults();
        }

        $this->parent->ensureMorphTypeIsLoaded($this->morphType, $this->foreignKey);

        return $this->getDefaultFor($this->parent);
    }

    #[Override]
    public function addEagerConstraints(array $models): void
    {
        $this->buildDictionary($this->models = new EloquentCollection($models));
    }

    /**
     * Build a dictionary with the models.
     *
     * @param EloquentCollection<array-key, TDeclaringModel> $models
     */
    protected function buildDictionary(EloquentCollection $models): void
    {
        $isAssociative = Arr::isAssoc($models->all());

        foreach ($models as $key => $model) {
            $morphType = $model->{$this->morphType};

            if ($morphType === '') {
                continue;
            }

            $morphTypeKey = $this->getDictionaryKey($morphType);

            if ($morphTypeKey === null) {
                continue;
            }

            $foreignKey = $model->{$this->foreignKey};
            $foreignKeyKey = $this->getDictionaryKey($foreignKey);

            if ($foreignKeyKey === null) {
                continue;
            }

            // Each type's connection binds dates in its own format. A fraction stays text, since binding can drop it.
            if ($foreignKey instanceof DateTimeInterface && $foreignKey->getMicrosecond() === 0) {
                $this->dateKeys[$morphTypeKey][$foreignKeyKey] = $foreignKey;
            }

            if ($isAssociative) {
                $this->dictionary[$morphTypeKey][$foreignKeyKey][$key] = $model;
            } else {
                $this->dictionary[$morphTypeKey][$foreignKeyKey][] = $model;
            }
        }
    }

    /**
     * Get the results of the relationship.
     *
     * Called via eager load method of Eloquent query builder.
     *
     * @return EloquentCollection<array-key, TDeclaringModel>
     */
    public function getEager(): EloquentCollection
    {
        foreach (array_keys($this->dictionary) as $type) {
            $this->matchToMorphParents($type, $this->getResultsByType($type));
        }

        return $this->models;
    }

    /**
     * Get all of the relation results for a type.
     *
     * @return EloquentCollection<int, TRelatedModel>
     */
    protected function getResultsByType(int|string $type): EloquentCollection
    {
        $instance = $this->createModelByType($type);

        $ownerKey = $this->getDeclaredOwnerKeyName() ?? $instance->getKeyName();

        $query = $this->replayMacros($instance->newQuery())
            ->mergeConstraintsFrom($this->getQuery())
            ->with($this->eagerLoadsForType($instance::class))
            ->withCount(
                (array) ($this->morphableEagerLoadCounts[$instance::class] ?? [])
            );

        if ($callback = ($this->morphableConstraints[$instance::class] ?? null)) {
            $callback($query);
        }

        $whereIn = $this->whereInMethod($instance, $ownerKey);
        $keys = $this->gatherKeysByType($type, $instance->shouldBindKeyAsString($ownerKey) ? 'string' : 'int');

        if (isset($this->dateKeys[$type])) {
            $keys = array_map(fn (int|string $key): DateTimeInterface|int|string => $this->dateKeys[$type][$key] ?? $key, $keys);
        }

        return $query->{$whereIn}($query->qualifyColumn($ownerKey), $keys)->get();
    }

    /**
     * Combine loads in one pass through the builder so repeated names keep their constraints.
     *
     * @param class-string<Model> $type
     * @return array<array-key, mixed>
     */
    private function eagerLoadsForType(string $type): array
    {
        $loads = $this->getQuery()->getEagerLoads();
        $specific = (array) ($this->morphableEagerLoads[$type] ?? []);
        $position = 0;

        foreach ($specific as $key => $value) {
            // Only a positional name may move. Reserve numeric keys for constraints in either map.
            if (is_int($key) && is_string($value) && isset($loads[$key])) {
                while (isset($loads[$position]) || isset($specific[$position])) {
                    ++$position;
                }

                $key = $position;
            }

            $loads[$key] = $value;
        }

        return $loads;
    }

    /**
     * Gather all of the foreign keys for a given type.
     *
     * @return list<int|string>
     */
    protected function gatherKeysByType(int|string $type, string $keyType): array
    {
        return $keyType !== 'string'
            ? array_keys($this->dictionary[$type])
            : array_map(function ($modelId) {
                return (string) $modelId;
            }, array_keys($this->dictionary[$type]));
    }

    /**
     * Create a new model instance by type.
     *
     * @return TRelatedModel
     */
    public function createModelByType(int|string $type): Model
    {
        $class = Model::getActualClassNameForMorph($type);

        $instance = new $class;
        if ($this->inheritConnection && in_array($instance->getConnectionName(), [null, ''], true)) {
            $instance->setConnection($this->getConnection()->getWritableName());
        }

        // @phpstan-ignore return.type (the morph map resolves the related model at runtime)
        return $instance;
    }

    /** @internal */
    public function withoutConnectionInheritance(): static
    {
        $this->inheritConnection = false;

        return $this;
    }

    #[Override]
    public function match(array $models, EloquentCollection $results, string $relation): array
    {
        return $models;
    }

    /**
     * Match the results for a given type to their parents.
     *
     * @param EloquentCollection<int, TRelatedModel> $results
     */
    protected function matchToMorphParents(int|string $type, EloquentCollection $results): void
    {
        $declaredOwnerKey = $this->getDeclaredOwnerKeyName();

        foreach ($results as $result) {
            $ownerKey = $this->getDictionaryKey(! is_null($declaredOwnerKey) ? $result->{$declaredOwnerKey} : $result->getKey());

            if ($ownerKey !== null && isset($this->dictionary[$type][$ownerKey])) {
                foreach ($this->dictionary[$type][$ownerKey] as $model) {
                    $model->setRelation($this->relationName, $result);
                }
            }
        }
    }

    /**
     * Associate the model instance to the given parent.
     *
     * @param null|TRelatedModel $model
     * @return TDeclaringModel
     *
     * @throws InvalidArgumentException
     */
    #[Override]
    public function associate(Model|string|int|null $model): Model
    {
        if ($model !== null && ! $model instanceof Model) {
            throw new InvalidArgumentException('MorphTo relationships may only be associated with a model instance or null.');
        }

        $foreignKeyValue = null;
        $morphClass = null;

        if ($model instanceof Model) {
            $foreignKeyValue = $model->{$this->getDeclaredOwnerKeyName() ?? $model->getKeyName()};
            $morphClass = $model->getMorphClass();

            if ($foreignKeyValue instanceof DateTimeInterface) {
                $model->ensureDateKeyIsExact($foreignKeyValue);
            }
        }

        $this->parent->setAttribute($this->foreignKey, $foreignKeyValue);

        $this->parent->setAttribute($this->morphType, $morphClass);

        return $this->parent->setRelation($this->relationName, $model);
    }

    /**
     * Dissociate previously associated model from the given parent.
     *
     * @return TDeclaringModel
     */
    #[Override]
    public function dissociate(): Model
    {
        $this->parent->setAttribute($this->foreignKey, null);

        $this->parent->setAttribute($this->morphType, null);

        return $this->parent->setRelation($this->relationName, null);
    }

    #[Override]
    public function is(?Model $model): bool
    {
        if (! $this->eagerLoadingPlaceholder) {
            return parent::is($model);
        }

        if ($model !== null) {
            $this->parent->ensureMorphTypeIsLoaded($this->morphType, $this->foreignKey);
        }

        return false;
    }

    #[Override]
    public function touch(): void
    {
        if (! $this->eagerLoadingPlaceholder && ! is_null($this->getParentKey())) {
            parent::touch();
        }
    }

    #[Override]
    protected function newRelatedInstanceFor(Model $parent): Model
    {
        return $parent->{$this->getRelationName()}()->getRelated()->newInstance();
    }

    /**
     * Get the foreign key "type" name.
     */
    public function getMorphType(): string
    {
        return $this->morphType;
    }

    /**
     * Get the dictionary used by the relationship.
     *
     * @return array<int|string, array<int|string, array<array-key, TDeclaringModel>>>
     */
    public function getDictionary(): array
    {
        return $this->dictionary;
    }

    /**
     * Get the declared owner key, or null when each target uses its own primary key.
     */
    public function getDeclaredOwnerKeyName(): ?string
    {
        return $this->ownerKeyInferred ? null : $this->ownerKey;
    }

    /**
     * Indicate that the owner key was taken from the loaded target's type.
     *
     * Other target types may use a different primary key, so they keep using their own.
     *
     * @return $this
     */
    public function withInferredOwnerKey(): static
    {
        $this->ownerKeyInferred = true;

        return $this;
    }

    /**
     * Specify which relations to load for a given morph type.
     *
     * @param array<int|string, array<array-key, mixed>|string> $with
     * @return $this
     */
    public function morphWith(array $with): static
    {
        $this->morphableEagerLoads = array_merge(
            $this->morphableEagerLoads,
            $this->resolveMorphTypes($with)
        );

        return $this;
    }

    /**
     * Specify which relationship counts to load for a given morph type.
     *
     * @param array<int|string, array<array-key, mixed>|string> $withCount
     * @return $this
     */
    public function morphWithCount(array $withCount): static
    {
        $this->morphableEagerLoadCounts = array_merge(
            $this->morphableEagerLoadCounts,
            $this->resolveMorphTypes($withCount)
        );

        return $this;
    }

    /**
     * Specify constraints on the query for a given morph type.
     *
     * @param array<int|string, callable(Builder<*>): mixed> $callbacks
     * @return $this
     */
    public function constrain(array $callbacks): static
    {
        $this->morphableConstraints = array_merge(
            $this->morphableConstraints,
            $this->resolveMorphTypes($callbacks)
        );

        return $this;
    }

    /**
     * Resolve morph map aliases used as keys to their class names.
     *
     * @template TValue
     *
     * @param array<int|string, TValue> $values
     * @return array<int|string, TValue>
     */
    protected function resolveMorphTypes(array $values): array
    {
        $resolved = [];

        foreach ($values as $type => $value) {
            $resolved[static::getMorphedModel($type) ?? $type] = $value;
        }

        return $resolved;
    }

    /**
     * Indicate that soft deleted models should be included in the results.
     *
     * @return $this
     */
    public function withTrashed(): static
    {
        $callback = static fn (Builder $query): mixed => $query->hasMacro('withTrashed') ? $query->withTrashed() : $query;

        $this->macroBuffer[] = [
            'method' => 'when',
            'parameters' => [true, $callback],
        ];

        return $this->when(true, $callback);
    }

    /**
     * Indicate that soft deleted models should not be included in the results.
     *
     * @return $this
     */
    public function withoutTrashed(): static
    {
        $callback = static fn (Builder $query): mixed => $query->hasMacro('withoutTrashed') ? $query->withoutTrashed() : $query;

        $this->macroBuffer[] = [
            'method' => 'when',
            'parameters' => [true, $callback],
        ];

        return $this->when(true, $callback);
    }

    /**
     * Indicate that only soft deleted models should be included in the results.
     *
     * @return $this
     */
    public function onlyTrashed(): static
    {
        $callback = static fn (Builder $query): mixed => $query->hasMacro('onlyTrashed') ? $query->onlyTrashed() : $query;

        $this->macroBuffer[] = [
            'method' => 'when',
            'parameters' => [true, $callback],
        ];

        return $this->when(true, $callback);
    }

    /**
     * Replay stored macro calls on the actual related instance.
     *
     * @param Builder<TRelatedModel> $query
     * @return Builder<TRelatedModel>
     */
    public function replayMacros(Builder $query): Builder
    {
        foreach ($this->macroBuffer as $macro) {
            $query->{$macro['method']}(...$macro['parameters']);
        }

        return $query;
    }

    #[Override]
    public function getQualifiedOwnerKeyName(): string
    {
        if (is_null($this->ownerKey)) {
            return '';
        }

        return parent::getQualifiedOwnerKeyName();
    }

    /**
     * Handle dynamic method calls to the relationship.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        try {
            $result = parent::__call($method, $parameters);

            if (in_array($method, ['select', 'selectRaw', 'selectSub', 'addSelect', 'withoutGlobalScopes'])) {
                $this->macroBuffer[] = ['method' => $method, 'parameters' => $parameters];
            }

            return $result;
        }

        // If we tried to call a method that does not exist on the parent Builder instance,
        // we'll assume that we want to call a query macro (e.g. withTrashed) that only
        // exists on related models. We will just store the call and replay it later.
        catch (BadMethodCallException) {
            $this->macroBuffer[] = ['method' => $method, 'parameters' => $parameters];

            return $this;
        }
    }
}
