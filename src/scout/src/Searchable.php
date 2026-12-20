<?php

declare(strict_types=1);

namespace Hypervel\Scout;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Attributes\SearchableAs;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Console\ConcurrentImportRunner;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Events\ModelsFlushed;
use Hypervel\Scout\Events\ModelsImported;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Str;
use LogicException;
use Throwable;

use function array_filter;
use function array_flip;
use function array_merge;
use function array_slice;
use function array_values;
use function call_user_func;
use function explode;
use function get_class;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;
use function str_contains;

/**
 * Provides full-text search capabilities to Eloquent models.
 *
 * @mixin Model
 */
trait Searchable
{
    /**
     * Coroutine-local context key for the concurrent runner used during imports.
     *
     * Coroutine-local rather than a static property so concurrent coroutines in
     * the same process don't share or overwrite each other's runner instances.
     */
    public const string SCOUT_RUNNER_CONTEXT_KEY = '__scout.runner';

    /**
     * Coroutine-local context key for deferred HTTP indexing jobs.
     */
    protected const string SCOUT_JOBS_CONTEXT_KEY = '__scout.jobs';

    /**
     * Additional metadata attributes managed by Scout.
     *
     * @var array<string, mixed>
     */
    protected array $scoutMetadata = [];

    /**
     * Boot the searchable trait.
     */
    public static function bootSearchable(): void
    {
        static::addGlobalScope(new SearchableScope);

        static::whenBooted(function (): void {
            static::observe(ModelObserver::class);

            (new static)->registerSearchableMacros();
        });
    }

    /**
     * Register the searchable macros on collections.
     *
     * These macros persist for the worker lifetime and affect every subsequent request.
     */
    #[BootOnly]
    public function registerSearchableMacros(): void
    {
        BaseCollection::macro('searchable', function () {
            if ($this->isEmpty()) {
                return;
            }
            $this->first()->queueMakeSearchable($this);
        });

        BaseCollection::macro('unsearchable', function () {
            if ($this->isEmpty()) {
                return;
            }
            $this->first()->queueRemoveFromSearch($this);
        });

        BaseCollection::macro('searchableSync', function () {
            if ($this->isEmpty()) {
                return;
            }
            $this->first()->syncMakeSearchable($this);
        });

        BaseCollection::macro('unsearchableSync', function () {
            if ($this->isEmpty()) {
                return;
            }
            $this->first()->syncRemoveFromSearch($this);
        });

        HasManyThrough::macro('searchable', function (?int $chunk = null): void {
            /** @var HasManyThrough $this */
            $chunkSize = $chunk ?? config()->integer('scout.chunk.searchable', Scout::DEFAULT_CHUNK_SIZE);

            $this->chunkById($chunkSize, function (Collection $models): void {
                /** @var Collection<int, Model> $models */
                $searchableModels = $models->filter(function (Model $model): bool {
                    /** @var Model&SearchableInterface $model */
                    return $model->shouldBeSearchable();
                });

                // @phpstan-ignore method.notFound (searchable() macro is registered by the Searchable trait)
                $searchableModels->searchable();

                $events = Container::getInstance()->make(Dispatcher::class);
                if ($events->hasListeners(ModelsImported::class)) {
                    $events->dispatch(new ModelsImported($models));
                }

                Scout::reportImportProgress($models);
            });
        });

        HasManyThrough::macro('unsearchable', function (?int $chunk = null): void {
            /** @var HasManyThrough $this */
            $chunkSize = $chunk ?? config()->integer('scout.chunk.unsearchable', Scout::DEFAULT_CHUNK_SIZE);

            $this->chunkById($chunkSize, function (Collection $models): void {
                /** @var Collection<int, Model> $models */
                // @phpstan-ignore method.notFound (unsearchable() macro is registered by the Searchable trait)
                $models->unsearchable();

                $events = Container::getInstance()->make(Dispatcher::class);
                if ($events->hasListeners(ModelsFlushed::class)) {
                    $events->dispatch(new ModelsFlushed($models));
                }
            });
        });
    }

    /**
     * Dispatch the job to make the given models searchable.
     *
     * @param Collection<int, static> $models
     */
    public function queueMakeSearchable(Collection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        if (! Scout::isImporting() && config()->boolean('scout.queue.enabled', false)) {
            $jobClass = Scout::$makeSearchableJob;
            $pendingDispatch = $jobClass::dispatch($models)
                ->onConnection($models->first()->syncWithSearchUsing())
                ->onQueue($models->first()->syncWithSearchUsingQueue());

            if (config()->boolean('scout.after_commit')) {
                $pendingDispatch->afterCommit();
            }

            return;
        }

        if (Scout::isImporting() && ! CoroutineContext::has(self::SCOUT_RUNNER_CONTEXT_KEY)) {
            $model = $models->first();
            CoroutineContext::set(self::SCOUT_RUNNER_CONTEXT_KEY, new ConcurrentImportRunner(
                $model->searchableUsing()->importConcurrency($model, config()->integer('scout.command_concurrency'))
            ));
        }

        static::dispatchSearchableJob(function () use ($models): void {
            $this->syncMakeSearchable($models);
        });
    }

    /**
     * Synchronously make the given models searchable.
     *
     * @param Collection<int, static> $models
     */
    public function syncMakeSearchable(Collection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $models = $models->first()->makeSearchableUsing($models);

        if ($models->isEmpty()) {
            return;
        }

        $firstModel = $models->first();
        $engine = $firstModel->searchableUsing();

        Scout::guardEngine($firstModel, $engine);

        // @phpstan-ignore argument.type (Eloquent Collection TModel is invariant; Engine::runUpdate() reads models covariantly as Model)
        $engine->runUpdate($models);
    }

    /**
     * Dispatch the job to make the given models unsearchable.
     *
     * @param Collection<int, static> $models
     */
    public function queueRemoveFromSearch(Collection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        if (! Scout::isImporting() && config()->boolean('scout.queue.enabled', false)) {
            $jobClass = Scout::$removeFromSearchJob;
            $pendingDispatch = $jobClass::dispatch($models)
                ->onConnection($models->first()->syncWithSearchUsing())
                ->onQueue($models->first()->syncWithSearchUsingQueue());

            if (config()->boolean('scout.after_commit')) {
                $pendingDispatch->afterCommit();
            }

            return;
        }

        static::dispatchSearchableJob(function () use ($models): void {
            $this->syncRemoveFromSearch($models);
        });
    }

    /**
     * Synchronously make the given models unsearchable.
     *
     * @param Collection<int, static> $models
     */
    public function syncRemoveFromSearch(Collection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $firstModel = $models->first();
        $engine = $firstModel->searchableUsing();

        Scout::guardEngine($firstModel, $engine);

        // @phpstan-ignore argument.type (Eloquent Collection TModel is invariant; Engine::runDelete() reads models covariantly as Model)
        $engine->runDelete($models);
    }

    /**
     * Determine if the model should be searchable.
     */
    public function shouldBeSearchable(): bool
    {
        return true;
    }

    /**
     * When updating a model, this method determines if we should update the search index.
     */
    public function searchIndexShouldBeUpdated(): bool
    {
        return true;
    }

    /**
     * Perform a search against the model's indexed data.
     *
     * Models may define a protected static class-string<Builder> $scoutBuilder to select a custom builder.
     *
     * @return Builder<static>
     */
    public static function search(?string $query = '', ?Closure $callback = null): Builder
    {
        // @phpstan-ignore staticProperty.notFound (models may define the documented custom builder property), property.staticAccess (virtual DB columns or unknown schemas appear as instance properties)
        $builder = static::$scoutBuilder ?? Builder::class;

        return Container::getInstance()->makeWith($builder, [
            'model' => new static,
            'query' => $query,
            'callback' => $callback,
            'softDelete' => static::usesSoftDelete() && config()->boolean('scout.soft_delete'),
        ]);
    }

    /**
     * Make all instances of the model searchable.
     */
    public static function makeAllSearchable(?int $chunk = null): void
    {
        static::makeAllSearchableQuery()->searchable($chunk);
    }

    /**
     * Get a query builder for making all instances of the model searchable.
     *
     * @return EloquentBuilder<static>
     */
    public static function makeAllSearchableQuery(): EloquentBuilder
    {
        $self = new static;
        $softDelete = static::usesSoftDelete() && config()->boolean('scout.soft_delete');

        return $self->newQuery()
            ->when(true, fn ($query) => $self->makeAllSearchableUsing($query))
            // @phpstan-ignore method.notFound (only called when the model uses SoftDeletes)
            ->when($softDelete, fn ($query) => $query->withTrashed())
            ->orderBy($self->qualifyColumn($self->getScoutKeyName()));
    }

    /**
     * Modify the collection of models being made searchable.
     *
     * @param Collection<int, static> $models
     * @return Collection<int, static>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        $relations = $this->searchableRelations();

        if ($relations !== []) {
            $models->loadMissing($relations);
        }

        return $models;
    }

    /**
     * Modify the query used to retrieve models when making all of the models searchable.
     *
     * @param EloquentBuilder<static> $query
     * @return EloquentBuilder<static>
     */
    protected function makeAllSearchableUsing(EloquentBuilder $query): EloquentBuilder
    {
        return $query;
    }

    /**
     * Make the given model instance searchable.
     */
    public function searchable(): void
    {
        // @phpstan-ignore method.notFound (searchable() macro is registered by the Searchable trait)
        $this->newCollection([$this])->searchable();
    }

    /**
     * Synchronously make the given model instance searchable.
     */
    public function searchableSync(): void
    {
        // @phpstan-ignore method.notFound (searchableSync() macro is registered by the Searchable trait)
        $this->newCollection([$this])->searchableSync();
    }

    /**
     * Remove all instances of the model from the search index.
     */
    public static function removeAllFromSearch(bool $force = false): void
    {
        $self = new static;
        $engine = $self->searchableUsing();

        Scout::guardModelFlush($self, $engine, $force);

        $engine->runFlush($self);
    }

    /**
     * Remove the given model instance from the search index.
     */
    public function unsearchable(): void
    {
        // @phpstan-ignore method.notFound (unsearchable() macro is registered by the Searchable trait)
        $this->newCollection([$this])->unsearchable();
    }

    /**
     * Synchronously remove the given model instance from the search index.
     */
    public function unsearchableSync(): void
    {
        // @phpstan-ignore method.notFound (unsearchableSync() macro is registered by the Searchable trait)
        $this->newCollection([$this])->unsearchableSync();
    }

    /**
     * Determine if the model existed in the search index prior to an update.
     */
    public function wasSearchableBeforeUpdate(): bool
    {
        return true;
    }

    /**
     * Determine if the model existed in the search index prior to deletion.
     */
    public function wasSearchableBeforeDelete(): bool
    {
        return true;
    }

    /**
     * Get the requested models from an array of object IDs.
     *
     * @param Builder<*> $builder
     * @param array<int|string> $ids
     * @return Collection<int, static>
     */
    public function getScoutModelsByIds(Builder $builder, array $ids): Collection
    {
        return $this->queryScoutModelsByIds($builder, $ids)->get();
    }

    /**
     * Get a query builder for retrieving the requested models from an array of object IDs.
     *
     * @param Builder<*> $builder
     * @param array<int|string> $ids
     * @return EloquentBuilder<static>
     */
    public function queryScoutModelsByIds(Builder $builder, array $ids): EloquentBuilder
    {
        $query = static::usesSoftDelete()
            // @phpstan-ignore method.notFound (only called when the model uses SoftDeletes)
            ? $this->withTrashed()
            : $this->newQuery();

        if ($builder->queryCallback) {
            call_user_func($builder->queryCallback, $query);
        }

        $whereIn = in_array($this->getScoutKeyType(), ['int', 'integer'], true)
            ? 'whereIntegerInRaw'
            : 'whereIn';

        return $query->{$whereIn}(
            $this->qualifyColumn($this->getScoutKeyName()),
            $ids
        );
    }

    /**
     * Enable search syncing for this model.
     */
    public static function enableSearchSyncing(): void
    {
        ModelObserver::enableSyncingFor(static::class);
    }

    /**
     * Disable search syncing for this model.
     */
    public static function disableSearchSyncing(): void
    {
        ModelObserver::disableSyncingFor(static::class);
    }

    /**
     * Determine if search syncing is enabled for this model.
     */
    public static function isSearchSyncingEnabled(): bool
    {
        return ! ModelObserver::syncingDisabledFor(static::class);
    }

    /**
     * Temporarily disable search syncing for the given callback.
     */
    public static function withoutSyncingToSearch(callable $callback): mixed
    {
        $wasDisabled = ! static::isSearchSyncingEnabled();

        static::disableSearchSyncing();

        try {
            return $callback();
        } finally {
            $wasDisabled ? static::disableSearchSyncing() : static::enableSearchSyncing();
        }
    }

    /**
     * Get the index name for the model when searching.
     */
    public function searchableAs(): string
    {
        return config()->string('scout.prefix') . ($this->resolveSearchableAsFromAttribute() ?? $this->getTable());
    }

    /**
     * Resolve the index name from the SearchableAs attribute.
     */
    public function resolveSearchableAsFromAttribute(): ?string
    {
        // Unlike upstream, a cached presence check skips reflection for models without the attribute.
        if (! ClassMetadataCache::hasClassAttribute(static::class, SearchableAs::class, ascend: true)) {
            return null;
        }

        $reflection = ClassMetadataCache::reflectClass(static::class);

        do {
            $attributes = $reflection->getAttributes(SearchableAs::class);

            if ($attributes !== []) {
                return $attributes[0]->newInstance()->index;
            }
        } while ($reflection = $reflection->getParentClass());

        return null;
    }

    /**
     * Get the index name for the model when indexing.
     */
    public function indexableAs(): string
    {
        return $this->searchableAs();
    }

    /**
     * Get the database column that stores the searchable embedding.
     */
    public function searchableEmbeddingColumn(): string
    {
        return 'embedding';
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        $fields = $this->searchableFields();

        if ($fields === null) {
            return $this->toArray();
        }

        $aliases = array_flip($this->searchableFieldAliases());

        $searchable = [];

        foreach ($fields as $field) {
            $segments = $this->searchableFieldSegments($field);

            $value = $this->resolveSearchableFieldValue($this, $segments);

            if (isset($aliases[$field])) {
                $searchable[$aliases[$field]] = $value;
            } else {
                data_set($searchable, implode('.', $segments), $value);
            }
        }

        return $searchable;
    }

    /**
     * Get the fields named by the SearchUsing attribute, if the model has one.
     *
     * @return null|array<int, string>
     */
    public function searchableFields(): ?array
    {
        $fields = static::resolveSearchAttribute(SearchUsing::class)?->fields;

        return $fields === null ? null : array_values($fields);
    }

    /**
     * Get the fields given an alias by the SearchUsing attribute, keyed by their alias.
     *
     * @return array<string, string>
     */
    public function searchableFieldAliases(): array
    {
        return array_filter(
            static::resolveSearchAttribute(SearchUsing::class)?->fields ?? [],
            fn (int|string $key): bool => is_string($key),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Resolve the given attribute from the model class or its nearest parent that declares it.
     *
     * @template TAttribute of object
     *
     * @param class-string<TAttribute> $attributeClass
     * @return null|TAttribute
     */
    public static function resolveSearchAttribute(string $attributeClass): ?object
    {
        // Reuse the worker-lifetime class metadata cache so no trait-local static cache is needed.
        /** @var null|TAttribute $instance */
        $instance = ClassMetadataCache::getAttribute(static::class, $attributeClass)?->instance;

        return $instance;
    }

    /**
     * Get the relationships the searchable fields read from, such as "author" for "author.name".
     *
     * @return array<int, string>
     */
    public function searchableRelations(): array
    {
        return collect($this->searchableFields() ?? [])
            ->map(fn (string $field): string => Str::before($field, '->'))
            ->filter(fn (string $path): bool => str_contains($path, '.') && $this->isRelation(Str::before($path, '.')))
            ->map(fn (string $path): string => Str::beforeLast($path, '.'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Split a searchable field, such as "author.meta->title", into its relationships, attribute, and JSON keys.
     *
     * @return array<int, string>
     */
    protected function searchableFieldSegments(string $field): array
    {
        return array_merge(
            explode('.', Str::before($field, '->')),
            str_contains($field, '->') ? explode('->', Str::after($field, '->')) : [],
        );
    }

    /**
     * Resolve the value of a searchable field, collecting it from each model of a "many" relationship.
     *
     * @param array<int, string> $segments
     */
    protected function resolveSearchableFieldValue(mixed $target, array $segments): mixed
    {
        foreach ($segments as $index => $segment) {
            if ($target instanceof BaseCollection) {
                return $target->map(fn (mixed $item): mixed => $this->resolveSearchableFieldValue($item, array_slice($segments, $index)))
                    ->flatten()
                    ->all();
            }

            if (is_string($target) && is_array($decoded = json_decode($target, true))) {
                $target = $decoded;
            }

            $target = data_get($target, $segment);
        }

        return $target;
    }

    /**
     * Get the Scout engine for the model.
     */
    public function searchableUsing(): Engine
    {
        return Container::getInstance()->make(EngineManager::class)->engine();
    }

    /**
     * Get the queue connection that should be used when syncing.
     */
    public function syncWithSearchUsing(): ?string
    {
        return config()->nullableString('scout.queue.connection', null);
    }

    /**
     * Get the queue that should be used with syncing.
     */
    public function syncWithSearchUsingQueue(): ?string
    {
        return config()->nullableString('scout.queue.queue', null);
    }

    /**
     * Sync the soft deleted status for this model into the metadata.
     *
     * @return $this
     */
    public function pushSoftDeleteMetadata(): static
    {
        // @phpstan-ignore method.notFound (only called when the model uses SoftDeletes)
        return $this->withScoutMetadata('__soft_deleted', $this->trashed() ? 1 : 0);
    }

    /**
     * Get all Scout related metadata.
     *
     * @return array<string, mixed>
     */
    public function scoutMetadata(): array
    {
        return $this->scoutMetadata;
    }

    /**
     * Set a Scout related metadata.
     *
     * @return $this
     */
    public function withScoutMetadata(string $key, mixed $value): static
    {
        $this->scoutMetadata[$key] = $value;

        return $this;
    }

    /**
     * Get the value used to index the model.
     */
    public function getScoutKey(): mixed
    {
        $key = $this->getKey();

        if ($this->exists && $key === null) {
            throw new LogicException(sprintf(
                'Model [%s] has no Scout key.',
                get_class($this)
            ));
        }

        return $key;
    }

    /**
     * Get the key name used to index the model.
     */
    public function getScoutKeyName(): string
    {
        return $this->getKeyName();
    }

    /**
     * Get the auto-incrementing key type for querying models.
     */
    public function getScoutKeyType(): string
    {
        return $this->getKeyType();
    }

    /**
     * Dispatch the job to scout the given models.
     */
    protected static function dispatchSearchableJob(callable $job): void
    {
        // Command path: run indexing concurrently and preserve child failures.
        if (Scout::isImporting()) {
            $runner = CoroutineContext::get(self::SCOUT_RUNNER_CONTEXT_KEY);

            if (! $runner instanceof ConcurrentImportRunner) {
                $runner = new ConcurrentImportRunner(
                    config()->integer('scout.command_concurrency')
                );
                CoroutineContext::set(self::SCOUT_RUNNER_CONTEXT_KEY, $runner);
            }

            $runner->create($job);
            return;
        }

        if (! RequestContext::has()) {
            $job();
            return;
        }

        $jobs = CoroutineContext::get(self::SCOUT_JOBS_CONTEXT_KEY);

        if (! $jobs instanceof SearchableJobQueue) {
            $jobs = new SearchableJobQueue;
            CoroutineContext::set(self::SCOUT_JOBS_CONTEXT_KEY, $jobs);

            Coroutine::defer(static function () use ($jobs): void {
                try {
                    while (! $jobs->isEmpty()) {
                        try {
                            $jobs->dequeue()();
                        } catch (Throwable $exception) {
                            report($exception);
                        }
                    }
                } finally {
                    CoroutineContext::forget(self::SCOUT_JOBS_CONTEXT_KEY);
                }
            });
        }

        $jobs->enqueue($job);
    }

    /**
     * Wait for all pending searchable jobs to complete.
     *
     * Should be called at the end of Scout commands to ensure all
     * concurrent indexing operations have finished.
     */
    public static function waitForSearchableJobs(): void
    {
        $runner = CoroutineContext::get(self::SCOUT_RUNNER_CONTEXT_KEY);

        if ($runner instanceof ConcurrentImportRunner) {
            try {
                $runner->wait();
            } finally {
                CoroutineContext::forget(self::SCOUT_RUNNER_CONTEXT_KEY);
            }
        }
    }

    /**
     * Determine if the current class should use soft deletes with searching.
     */
    protected static function usesSoftDelete(): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive(static::class), true);
    }
}
