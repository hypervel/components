<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Closure;
use Hypervel\Database\ClassMorphViolationException;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\PendingHasThroughRelationship;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\HasOneOrMany;
use Hypervel\Database\Eloquent\Relations\HasOneThrough;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphOne;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\StrCache;

use function array_key_exists;
use function array_merge;
use function array_pop;
use function array_replace_recursive;
use function array_search;
use function call_user_func;
use function debug_backtrace;
use function explode;
use function get_parent_class;
use function implode;
use function in_array;
use function is_iterable;
use function is_null;
use function is_string;
use function serialize;
use function sort;
use function spl_object_id;
use function strtolower;

trait HasRelationships
{
    /**
     * The loaded relationships for the model.
     *
     * @var array<array-key, mixed>
     */
    protected array $relations = [];

    /**
     * The relationships that should be touched on save.
     *
     * @var array<string>
     */
    protected array $touches = [];

    /**
     * The relationship autoloader callback.
     */
    protected ?Closure $relationAutoloadCallback = null;

    /**
     * The relationship autoloader callback context.
     */
    protected mixed $relationAutoloadContext = null;

    /**
     * The many to many relationship methods.
     *
     * @var string[]
     */
    public static array $manyMethods = [
        'belongsToMany', 'morphToMany', 'morphedByMany',
    ];

    /**
     * The relation resolver callbacks.
     *
     * @var array<class-string<Model>, array<string, Closure>>
     */
    protected static array $relationResolvers = [];

    /**
     * Whether each model class uses the framework's relation resolver.
     *
     * @var array<class-string, bool>
     */
    protected static array $defaultRelationResolvers = [];

    /**
     * Get the dynamic relation resolver if defined or inherited, or return null.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $class
     */
    public function relationResolver(string $class, string $key): ?Closure
    {
        if ($resolver = static::$relationResolvers[$class][$key] ?? null) {
            return $resolver;
        }

        // Check once, before walking the parents. A custom resolver can supply an inherited
        // relation even when there are no registrations.
        if ($class === static::class && static::$relationResolvers === []
            && (static::$defaultRelationResolvers[static::class] ??= static::inheritsModelMethods(['relationResolver']))) {
            return null;
        }

        if ($parent = get_parent_class($class)) {
            // @phpstan-ignore argument.type (The model hierarchy ends at Model, which has no parent.)
            return $this->relationResolver($parent, $key);
        }

        return null;
    }

    /**
     * Define a dynamic relation resolver.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every relation resolution for this model class across
     * all coroutines.
     */
    #[BootOnly]
    public static function resolveRelationUsing(string $name, Closure $callback): void
    {
        static::$relationResolvers = array_replace_recursive(
            static::$relationResolvers,
            [static::class => [$name => $callback]]
        );
    }

    /**
     * Determine if a relationship autoloader callback has been defined.
     */
    public function hasRelationAutoloadCallback(): bool
    {
        return ! is_null($this->relationAutoloadCallback);
    }

    /**
     * Define an automatic relationship autoloader callback for this model and its relations.
     *
     * @return $this
     */
    public function autoloadRelationsUsing(Closure $callback, mixed $context = null): static
    {
        // Prevent circular relation autoloading...
        if ($context && $this->relationAutoloadContext === $context) {
            return $this;
        }

        $this->relationAutoloadCallback = $callback;
        $this->relationAutoloadContext = $context;

        foreach ($this->relations as $key => $value) {
            $this->propagateRelationAutoloadCallbackToRelation((string) $key, $value);
        }

        return $this;
    }

    /**
     * Attempt to autoload the given relationship using the autoload callback.
     */
    protected function attemptToAutoloadRelation(string $key): bool
    {
        if (! $this->hasRelationAutoloadCallback()) {
            return false;
        }

        $this->invokeRelationAutoloadCallbackFor($key, []);

        return $this->relationLoaded($key);
    }

    /**
     * Invoke the relationship autoloader callback for the given relationships.
     *
     * @param array<int, array{string, class-string}> $tuples
     */
    protected function invokeRelationAutoloadCallbackFor(string $key, array $tuples): void
    {
        $tuples = array_merge([[$key, $this::class]], $tuples);

        // @phpstan-ignore argument.type (callers check that a callback is set)
        call_user_func($this->relationAutoloadCallback, $tuples);
    }

    /**
     * Propagate the relationship autoloader callback to the given related models.
     */
    protected function propagateRelationAutoloadCallbackToRelation(string $key, mixed $models): void
    {
        if (! $this->hasRelationAutoloadCallback() || ! $models) {
            return;
        }

        if ($models instanceof Model) {
            $models = [$models];
        }

        if (! is_iterable($models)) {
            return;
        }

        $callback = fn (array $tuples) => $this->invokeRelationAutoloadCallbackFor($key, $tuples);

        foreach ($models as $model) {
            $model->autoloadRelationsUsing($callback, $this->relationAutoloadContext);
        }
    }

    /**
     * Define a one-to-one relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return HasOne<TRelatedModel, $this>
     */
    public function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        $instance = $this->newRelatedInstance($related);

        if ($foreignKey === null || $foreignKey === '') {
            $foreignKey = $this->getForeignKey();
        }

        if ($localKey === null || $localKey === '') {
            $localKey = $this->getKeyName();
        }

        return $this->newHasOne($instance->newQuery(), $this, $instance->qualifyColumn($foreignKey), $localKey);
    }

    /**
     * Instantiate a new HasOne relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return HasOne<TRelatedModel, TDeclaringModel>
     */
    protected function newHasOne(Builder $query, Model $parent, string $foreignKey, string $localKey): HasOne
    {
        return new HasOne($query, $parent, $foreignKey, $localKey);
    }

    /**
     * Define a has-one-through relationship.
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param class-string<TIntermediateModel> $through
     * @return HasOneThrough<TRelatedModel, TIntermediateModel, $this>
     */
    public function hasOneThrough(string $related, string $through, ?string $firstKey = null, ?string $secondKey = null, ?string $localKey = null, ?string $secondLocalKey = null): HasOneThrough
    {
        $through = $this->newRelatedThroughInstance($through);

        if ($firstKey === null || $firstKey === '') {
            $firstKey = $this->getForeignKey();
        }

        if ($secondKey === null || $secondKey === '') {
            $secondKey = $through->getForeignKey();
        }

        return $this->newHasOneThrough(
            $this->newRelatedInstance($related)->newQuery(),
            $this,
            $through,
            $firstKey,
            $secondKey,
            $localKey === null || $localKey === '' ? $this->getKeyName() : $localKey,
            $secondLocalKey === null || $secondLocalKey === '' ? $through->getKeyName() : $secondLocalKey,
        );
    }

    /**
     * Instantiate a new HasOneThrough relationship.
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $farParent
     * @param TIntermediateModel $throughParent
     * @return HasOneThrough<TRelatedModel, TIntermediateModel, TDeclaringModel>
     */
    protected function newHasOneThrough(Builder $query, Model $farParent, Model $throughParent, string $firstKey, string $secondKey, string $localKey, string $secondLocalKey): HasOneThrough
    {
        return new HasOneThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey);
    }

    /**
     * Define a polymorphic one-to-one relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return MorphOne<TRelatedModel, $this>
     */
    public function morphOne(string $related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): MorphOne
    {
        $instance = $this->newRelatedInstance($related);

        [$type, $id] = $this->getMorphs($name, $type, $id);

        if ($localKey === null || $localKey === '') {
            $localKey = $this->getKeyName();
        }

        return $this->newMorphOne($instance->newQuery(), $this, $instance->qualifyColumn($type), $instance->qualifyColumn($id), $localKey);
    }

    /**
     * Instantiate a new MorphOne relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return MorphOne<TRelatedModel, TDeclaringModel>
     */
    protected function newMorphOne(Builder $query, Model $parent, string $type, string $id, string $localKey): MorphOne
    {
        return new MorphOne($query, $parent, $type, $id, $localKey);
    }

    /**
     * Define an inverse one-to-one or many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return BelongsTo<TRelatedModel, $this>
     */
    public function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null, ?string $relation = null): BelongsTo
    {
        // If no relation name was given, we will use this debug backtrace to extract
        // the calling method's name and use that as the relationship name as most
        // of the time this will be what we desire to use for the relationships.
        $relation ??= $this->guessBelongsToRelation();

        $instance = $this->newRelatedInstance($related);

        // If no foreign key was supplied, we can use a backtrace to guess the proper
        // foreign key name by using the name of the relationship function, which
        // when combined with an "_id" should conventionally match the columns.
        $foreignKey ??= StrCache::snake($relation) . '_' . $instance->getKeyName();

        // Once we have the foreign key names we'll just create a new Eloquent query
        // for the related models and return the relationship instance which will
        // actually be responsible for retrieving and hydrating every relation.
        if ($ownerKey === null || $ownerKey === '') {
            $ownerKey = $instance->getKeyName();
        }

        return $this->newBelongsTo(
            $instance->newQuery(),
            $this,
            $foreignKey,
            $ownerKey,
            $relation
        );
    }

    /**
     * Instantiate a new BelongsTo relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $child
     * @return BelongsTo<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsTo(Builder $query, Model $child, string $foreignKey, string $ownerKey, string $relation): BelongsTo
    {
        return new BelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Define a polymorphic, inverse one-to-one or many relationship.
     *
     * @return MorphTo<Model, $this>
     */
    public function morphTo(?string $name = null, ?string $type = null, ?string $id = null, ?string $ownerKey = null): MorphTo
    {
        // If no name is provided, we will use the backtrace to get the function name
        // since that is most likely the name of the polymorphic interface. We can
        // use that to get both the class and foreign key that will be utilized.
        $name = $name ?: $this->guessBelongsToRelation();

        [$type, $id] = $this->getMorphs(
            StrCache::snake($name),
            $type,
            $id
        );

        // If the type value is null it is probably safe to assume we're eager loading
        // the relationship. In this case we'll just pass in a dummy query where we
        // need to remove any eager loads that may already be defined on a model.
        return is_null($class = $this->getAttributeFromArray($type)) || $class === ''
            ? $this->morphEagerTo($name, $type, $id, $ownerKey)
            : $this->morphInstanceTo($class, $name, $type, $id, $ownerKey);
    }

    /**
     * Report a missing morph type unless a known null foreign key already rules out a target.
     *
     * @internal
     */
    public function ensureMorphTypeIsLoaded(string $type, string $foreignKey): void
    {
        if (! array_key_exists($type, $this->attributes)
            && (! array_key_exists($foreignKey, $this->attributes) || $this->attributes[$foreignKey] !== null)) {
            $this->throwMissingAttributeExceptionIfApplicable($type);
        }
    }

    /**
     * Define a polymorphic, inverse one-to-one or many relationship.
     *
     * @return MorphTo<Model, $this>
     */
    protected function morphEagerTo(string $name, string $type, string $id, ?string $ownerKey): MorphTo
    {
        $query = $this->newQuery()->setEagerLoads([]);
        $make = fn () => $this->newMorphTo($query, $this, $id, $ownerKey, $type, $name);

        if (Relation::shouldAddConstraints()) {
            // The query is on this model's table until eager loading supplies a target type.
            $query->whereRaw('0 = 1');
            $relation = Relation::noConstraintsForRelation($make);
        } else {
            $relation = $make();
        }

        // @phpstan-ignore return.type (MorphTo<Model, $this> vs MorphTo<static, $this> - template covariance)
        return $relation->asEagerLoadingPlaceholder();
    }

    /**
     * Define a polymorphic, inverse one-to-one or many relationship.
     *
     * @return MorphTo<Model, $this>
     */
    protected function morphInstanceTo(string|int $target, string $name, string $type, string $id, ?string $ownerKey): MorphTo
    {
        $instance = $this->newRelatedInstance(
            static::getActualClassNameForMorph($target)
        );

        $relation = $this->newMorphTo(
            $instance->newQuery(),
            $this,
            $id,
            $ownerKey ?? $instance->getKeyName(),
            $type,
            $name
        );

        // The loaded type's key serves this relation, but other target types may use a different one.
        return $ownerKey === null ? $relation->withInferredOwnerKey() : $relation;
    }

    /**
     * Instantiate a new MorphTo relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return MorphTo<TRelatedModel, TDeclaringModel>
     */
    protected function newMorphTo(Builder $query, Model $parent, string $foreignKey, ?string $ownerKey, string $type, string $relation): MorphTo
    {
        return new MorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }

    /**
     * Retrieve the actual class name for a given morph class.
     *
     * @return class-string<Model>
     *
     * @throws ClassMorphViolationException
     */
    public static function getActualClassNameForMorph(string|int $class): string
    {
        if (isset(Relation::$morphMap[$class])) {
            return Relation::$morphMap[$class];
        }

        if (Relation::requiresMorphMap()) {
            throw new ClassMorphViolationException((string) $class);
        }

        /** @var class-string<Model> $resolved */
        $resolved = (string) $class;

        return $resolved;
    }

    /**
     * Guess the "belongs to" relationship name.
     */
    protected function guessBelongsToRelation(): string
    {
        [, , $caller] = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        return $caller['function'];
    }

    /**
     * Create a pending has-many-through or has-one-through relationship.
     *
     * @template TIntermediateModel of Model
     * @template TLocalRelationship of HasOneOrMany<TIntermediateModel, $this, *>
     *
     * @param string|TLocalRelationship $relationship
     * @return (
     *     $relationship is string
     *     ? PendingHasThroughRelationship<Model, $this, HasOneOrMany<Model, $this, *>>
     *     : PendingHasThroughRelationship<TIntermediateModel, $this, TLocalRelationship>
     * )
     */
    public function through(string|HasOneOrMany $relationship): PendingHasThroughRelationship
    {
        if (is_string($relationship)) {
            $relationship = $this->{$relationship}();
        }

        // @phpstan-ignore return.type (template covariance with $this vs static in PendingHasThroughRelationship)
        return new PendingHasThroughRelationship($this, $relationship);
    }

    /**
     * Define a one-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return HasMany<TRelatedModel, $this>
     */
    public function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        $instance = $this->newRelatedInstance($related);

        if ($foreignKey === null || $foreignKey === '') {
            $foreignKey = $this->getForeignKey();
        }

        if ($localKey === null || $localKey === '') {
            $localKey = $this->getKeyName();
        }

        return $this->newHasMany(
            $instance->newQuery(),
            $this,
            $instance->qualifyColumn($foreignKey),
            $localKey
        );
    }

    /**
     * Instantiate a new HasMany relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return HasMany<TRelatedModel, TDeclaringModel>
     */
    protected function newHasMany(Builder $query, Model $parent, string $foreignKey, string $localKey): HasMany
    {
        return new HasMany($query, $parent, $foreignKey, $localKey);
    }

    /**
     * Define a has-many-through relationship.
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @param class-string<TIntermediateModel> $through
     * @return HasManyThrough<TRelatedModel, TIntermediateModel, $this>
     */
    public function hasManyThrough(string $related, string $through, ?string $firstKey = null, ?string $secondKey = null, ?string $localKey = null, ?string $secondLocalKey = null): HasManyThrough
    {
        $through = $this->newRelatedThroughInstance($through);

        if ($firstKey === null || $firstKey === '') {
            $firstKey = $this->getForeignKey();
        }

        if ($secondKey === null || $secondKey === '') {
            $secondKey = $through->getForeignKey();
        }

        return $this->newHasManyThrough(
            $this->newRelatedInstance($related)->newQuery(),
            $this,
            $through,
            $firstKey,
            $secondKey,
            $localKey === null || $localKey === '' ? $this->getKeyName() : $localKey,
            $secondLocalKey === null || $secondLocalKey === '' ? $through->getKeyName() : $secondLocalKey
        );
    }

    /**
     * Instantiate a new HasManyThrough relationship.
     *
     * @template TRelatedModel of Model
     * @template TIntermediateModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $farParent
     * @param TIntermediateModel $throughParent
     * @return HasManyThrough<TRelatedModel, TIntermediateModel, TDeclaringModel>
     */
    protected function newHasManyThrough(Builder $query, Model $farParent, Model $throughParent, string $firstKey, string $secondKey, string $localKey, string $secondLocalKey): HasManyThrough
    {
        return new HasManyThrough($query, $farParent, $throughParent, $firstKey, $secondKey, $localKey, $secondLocalKey);
    }

    /**
     * Define a polymorphic one-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return MorphMany<TRelatedModel, $this>
     */
    public function morphMany(string $related, string $name, ?string $type = null, ?string $id = null, ?string $localKey = null): MorphMany
    {
        $instance = $this->newRelatedInstance($related);

        // Here we will gather up the morph type and ID for the relationship so that we
        // can properly query the intermediate table of a relation. Finally, we will
        // get the table and create the relationship instances for the developers.
        [$type, $id] = $this->getMorphs($name, $type, $id);

        if ($localKey === null || $localKey === '') {
            $localKey = $this->getKeyName();
        }

        return $this->newMorphMany($instance->newQuery(), $this, $instance->qualifyColumn($type), $instance->qualifyColumn($id), $localKey);
    }

    /**
     * Instantiate a new MorphMany relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return MorphMany<TRelatedModel, TDeclaringModel>
     */
    protected function newMorphMany(Builder $query, Model $parent, string $type, string $id, string $localKey): MorphMany
    {
        return new MorphMany($query, $parent, $type, $id, $localKey);
    }

    /**
     * Define a many-to-many relationship.
     *
     * @template TRelatedModel of Model
     * @template TPivotTable of string|null
     * @template TPivotModel of Pivot = Pivot
     *
     * @param class-string<TRelatedModel> $related
     * @param class-string<TPivotModel>|TPivotTable $table
     * @return BelongsToMany<TRelatedModel, $this, TPivotModel>
     */
    public function belongsToMany(
        string $related,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): BelongsToMany {
        // If no relationship name was passed, we will pull backtraces to get the
        // name of the calling function. We will use that function name as the
        // title of this relation since that is a great convention to apply.
        $relation ??= $this->guessBelongsToManyRelation();

        // First, we'll need to determine the foreign key and "other key" for the
        // relationship. Once we have determined the keys we'll make the query
        // instances as well as the relationship instances we need for this.
        $instance = $this->newRelatedInstance($related);

        if ($foreignPivotKey === null || $foreignPivotKey === '') {
            $foreignPivotKey = $this->getForeignKey();
        }

        if ($relatedPivotKey === null || $relatedPivotKey === '') {
            $relatedPivotKey = $instance->getForeignKey();
        }

        // If no table name was provided, we can guess it by concatenating the two
        // models using underscores in alphabetical order. The two model names
        // are transformed to snake case from their default CamelCase also.
        $table ??= $this->joiningTable($related, $instance);

        // The constructor applies a pivot class supplied as the table through using().
        /** @var BelongsToMany<TRelatedModel, $this, TPivotModel> $belongsToMany */
        $belongsToMany = $this->newBelongsToMany(
            $instance->newQuery(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey === null || $parentKey === '' ? $this->getKeyName() : $parentKey,
            $relatedKey === null || $relatedKey === '' ? $instance->getKeyName() : $relatedKey,
            $relation,
        );

        return $belongsToMany;
    }

    /**
     * Instantiate a new BelongsToMany relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @param class-string<Model>|string $table
     * @return BelongsToMany<TRelatedModel, TDeclaringModel, Pivot>
     */
    protected function newBelongsToMany(
        Builder $query,
        Model $parent,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName = null,
    ): BelongsToMany {
        return new BelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }

    /**
     * Define a polymorphic many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return MorphToMany<TRelatedModel, $this>
     */
    public function morphToMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
        bool $inverse = false,
    ): MorphToMany {
        $relation = $relation ?: $this->guessBelongsToManyRelation();

        // First, we will need to determine the foreign key and "other key" for the
        // relationship. Once we have determined the keys we will make the query
        // instances, as well as the relationship instances we need for these.
        $instance = $this->newRelatedInstance($related);

        if ($foreignPivotKey === null || $foreignPivotKey === '') {
            $foreignPivotKey = $name . '_id';
        }

        if ($relatedPivotKey === null || $relatedPivotKey === '') {
            $relatedPivotKey = $instance->getForeignKey();
        }

        // Now we're ready to create a new query builder for the related model and
        // the relationship instances for this relation. This relation will set
        // appropriate query constraints then entirely manage the hydrations.
        if ($table === null || $table === '') {
            $words = explode('_', $name);
            $words[] = StrCache::plural(array_pop($words));

            $table = implode('_', $words);
        }

        return $this->newMorphToMany(
            $instance->newQuery(),
            $this,
            $name,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey === null || $parentKey === '' ? $this->getKeyName() : $parentKey,
            $relatedKey === null || $relatedKey === '' ? $instance->getKeyName() : $relatedKey,
            $relation,
            $inverse,
        );
    }

    /**
     * Instantiate a new MorphToMany relationship.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param Builder<TRelatedModel> $query
     * @param TDeclaringModel $parent
     * @return MorphToMany<TRelatedModel, TDeclaringModel>
     */
    protected function newMorphToMany(
        Builder $query,
        Model $parent,
        string $name,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName = null,
        bool $inverse = false,
    ): MorphToMany {
        return new MorphToMany(
            $query,
            $parent,
            $name,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $relationName,
            $inverse,
        );
    }

    /**
     * Define a polymorphic, inverse many-to-many relationship.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $related
     * @return MorphToMany<TRelatedModel, $this>
     */
    public function morphedByMany(
        string $related,
        string $name,
        ?string $table = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null,
        ?string $relation = null,
    ): MorphToMany {
        if ($foreignPivotKey === null || $foreignPivotKey === '') {
            $foreignPivotKey = $this->getForeignKey();
        }

        // For the inverse of the polymorphic many-to-many relations, we will change
        // the way we determine the foreign and other keys, as it is the opposite
        // of the morph-to-many method since we're figuring out these inverses.
        if ($relatedPivotKey === null || $relatedPivotKey === '') {
            $relatedPivotKey = $name . '_id';
        }

        return $this->morphToMany(
            $related,
            $name,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey,
            $relation,
            true,
        );
    }

    /**
     * Get the relationship name of the belongsToMany relationship.
     */
    protected function guessBelongsToManyRelation(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $trace) {
            $method = $trace['function'];

            if ($method !== __FUNCTION__ && ! in_array($method, static::$manyMethods, true)) {
                return $method;
            }
        }

        return null;
    }

    /**
     * Get the joining table name for a many-to-many relation.
     */
    public function joiningTable(string $related, ?Model $instance = null): string
    {
        // The joining table name, by convention, is simply the snake cased models
        // sorted alphabetically and concatenated with an underscore, so we can
        // just sort the models and join them together to get the table name.
        $segments = [
            $instance
                ? $instance->joiningTableSegment()
                : StrCache::snake(class_basename($related)),
            $this->joiningTableSegment(),
        ];

        // Now that we have the model names in an array we can just sort them and
        // use the implode function to join them together with an underscores,
        // which is typically used by convention within the database system.
        sort($segments);

        return strtolower(implode('_', $segments));
    }

    /**
     * Get this model's half of the intermediate table name for belongsToMany relationships.
     */
    public function joiningTableSegment(): string
    {
        return self::snakeModelName();
    }

    /**
     * Determine if the model touches a given relation.
     */
    public function touches(string $relation): bool
    {
        return in_array($relation, $this->getTouchedRelations());
    }

    private function hasOwnerTouches(): bool
    {
        // A custom getter may need attributes the relation prototype does not have.
        return $this->touches !== []
            || ! (static::$defaultOwnerTouching[static::class] ??= static::inheritsModelMethods(['touchOwners', 'getTouchedRelations']));
    }

    /**
     * Touch the owning relations of the model.
     */
    public function touchOwners(): void
    {
        $relations = $this->getTouchedRelations();

        if ($relations === []) {
            return;
        }

        // Reloading the current owners can revisit a row through a different model object.
        $state = static::getRecursionState();
        $key = $this->hasPrimaryKey() ? $this->attributes[$this->getKeyName()] ?? null : null;
        $row = serialize([
            static::class,
            $this->getConnection()->getName(),
            $this->getTable(),
            $key === null ? spl_object_id($this) : (string) $key,
        ]);
        if (isset($state->touchingRows[$row])) {
            return;
        }

        $state->touchingRows[$row] = true;
        try {
            foreach ($relations as $name) {
                $relation = $this->{$name}();
                $owner = $relation->getRelated();
                if (! $owner->hasOwnerTouches() && ($relation instanceof HasMany
                    || $relation instanceof MorphMany
                    || $relation instanceof HasManyThrough
                    || $relation instanceof BelongsToMany
                    || $owner->ignoresModelEvent('saved'))) {
                    $relation->touch();
                    continue;
                }

                // touch() can remove scopes. Keep them on the read, even for an already loaded owner.
                $relation->clone()->touch();
                $relation->getBaseQuery()->requireWriter();
                $related = $relation->getResults();
                if ($related instanceof self && $related->exists) {
                    $related->fireModelEvent('saved', false);
                    $related->touchOwners();
                } elseif ($related instanceof EloquentCollection) {
                    $related->each->touchOwners();
                }
            }
        } finally {
            unset($state->touchingRows[$row]);
        }
    }

    /**
     * Get the polymorphic relationship columns.
     *
     * @return array{0: string, 1: string}
     */
    protected function getMorphs(string $name, ?string $type, ?string $id): array
    {
        return [
            $type === null || $type === '' ? $name . '_type' : $type,
            $id === null || $id === '' ? $name . '_id' : $id,
        ];
    }

    /**
     * Get the class name for polymorphic relations.
     *
     * @throws ClassMorphViolationException
     */
    public function getMorphClass(): string
    {
        $alias = array_search(static::class, Relation::$morphMap, true);

        if ($alias !== false) {
            return (string) $alias;
        }

        if (static::class === Pivot::class) {
            return static::class;
        }

        if (Relation::requiresMorphMap()) {
            throw new ClassMorphViolationException($this);
        }

        return static::class;
    }

    /**
     * Create a new model instance for a related model.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $class
     * @return TRelatedModel
     */
    protected function newRelatedInstance(string $class): Model
    {
        return tap(new $class, function ($instance) {
            if (in_array($instance->getConnectionName(), [null, ''], true)) {
                $instance->setConnection($this->getConnectionName());
            }
        });
    }

    /**
     * Create a new model instance for a related "through" model.
     *
     * @template TRelatedModel of Model
     *
     * @param class-string<TRelatedModel> $class
     * @return TRelatedModel
     */
    protected function newRelatedThroughInstance(string $class): Model
    {
        return new $class;
    }

    /**
     * Get all the loaded relations for the instance.
     *
     * @return array<array-key, mixed>
     */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /**
     * Get a specified relationship.
     */
    public function getRelation(string $relation): mixed
    {
        return $this->relations[$relation];
    }

    /**
     * Determine if the given relation is loaded.
     */
    public function relationLoaded(string $key): bool
    {
        return array_key_exists($key, $this->relations);
    }

    /**
     * Set the given relationship on the model.
     *
     * @return $this
     */
    public function setRelation(string $relation, mixed $value): static
    {
        $this->relations[$relation] = $value;

        if ($this->relationAutoloadCallback !== null) {
            $this->propagateRelationAutoloadCallbackToRelation($relation, $value);
        }

        return $this;
    }

    /**
     * Unset a loaded relationship.
     *
     * @return $this
     */
    public function unsetRelation(string $relation): static
    {
        unset($this->relations[$relation]);

        return $this;
    }

    /**
     * Set the entire relations array on the model.
     *
     * @param array<array-key, mixed> $relations
     * @return $this
     */
    public function setRelations(array $relations): static
    {
        $this->relations = $relations;

        return $this;
    }

    /**
     * Enable relationship autoloading for this model.
     *
     * @return $this
     */
    public function withRelationshipAutoloading(): static
    {
        $this->newCollection([$this])->withRelationshipAutoloading();

        return $this;
    }

    /**
     * Duplicate the instance and unset all the loaded relations.
     */
    public function withoutRelations(): static
    {
        $model = clone $this;

        return $model->unsetRelations();
    }

    /**
     * Duplicate the instance and unset the given loaded relations.
     *
     * @param array<int, string>|string $relations
     */
    public function withoutRelation(array|string $relations): static
    {
        $model = clone $this;

        foreach ((array) $relations as $relation) {
            $model->unsetRelation($relation);
        }

        return $model;
    }

    /**
     * Unset all the loaded relations for the instance.
     *
     * @return $this
     */
    public function unsetRelations(): static
    {
        $this->relations = [];

        return $this;
    }

    /**
     * Get the relationships that are touched on save.
     *
     * @return array<string>
     */
    public function getTouchedRelations(): array
    {
        return $this->touches;
    }

    /**
     * Set the relationships that are touched on save.
     *
     * @param array<string> $touches
     * @return $this
     */
    public function setTouchedRelations(array $touches): static
    {
        $this->touches = $touches;

        return $this;
    }
}
