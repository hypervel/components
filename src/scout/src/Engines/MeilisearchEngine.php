<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use BackedEnum;
use DateTimeInterface;
use Hypervel\Ai\Embeddings;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\SupportsSemanticSearch;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Jobs\RemoveableScoutCollection;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Scout\Scout;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Sleep;
use InvalidArgumentException;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Contracts\IndexesQuery;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\TimeOutException;
use Meilisearch\Search\SearchResult;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;

use function addcslashes;
use function array_chunk;
use function array_filter;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_sum;
use function array_values;
use function call_user_func;
use function class_exists;
use function count;
use function filter_var;
use function hrtime;
use function in_array;
use function intdiv;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_string;
use function key;
use function method_exists;
use function min;
use function sprintf;
use function str_starts_with;
use function swoole_clear_error;
use function swoole_last_error;
use function trim;

/**
 * Meilisearch search engine implementation.
 *
 * Provides full-text, semantic, and hybrid search using Meilisearch as the backend.
 */
class MeilisearchEngine extends Engine implements ConfiguresFilterAttributes, DeletesByFilter, IssuesScopedSearchKeys, PreparesPartitionedSearch, SupportsSemanticSearch, UpdatesIndexSettings
{
    protected const int TASK_TIMEOUT_IN_MS = 500_000;

    private const int INITIAL_POLL_DELAY_US = 100_000;

    /**
     * Create a new MeilisearchEngine instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected MeilisearchClient $meilisearch,
        protected bool $softDelete = false,
        #[SensitiveParameter]
        protected array $config = []
    ) {
    }

    /**
     * Update the given models in the search index.
     *
     * @param EloquentCollection<int, Model> $models
     * @throws ApiException
     */
    public function update(EloquentCollection $models): void
    {
        /** @var EloquentCollection<int, Model&SearchableInterface> $models */
        $firstModel = $models->first();

        if ($firstModel === null) {
            return;
        }
        $index = $this->meilisearch->index($firstModel->indexableAs());

        if ($this->usesSoftDelete($firstModel) && $this->softDelete) {
            $models->each->pushSoftDeleteMetadata();
        }

        $records = $models->map(function (Model $model): ?array {
            $searchableData = $model->toSearchableArray();

            if (empty($searchableData)) {
                return null;
            }

            return [
                'model' => $model,
                'object' => array_merge(
                    $searchableData,
                    $model->scoutMetadata(),
                    [$model->getScoutKeyName() => $model->getScoutKey()],
                ),
            ];
        })
            ->filter()
            ->values()
            ->all();

        if (empty($records)) {
            return;
        }

        $embedding = isset($this->modelSettings($firstModel)['embedding'])
            ? $this->embeddingSettings($firstModel)
            : null;

        if ($embedding !== null && ! $this->usesNativeEmbeddings($embedding)) {
            $records = $this->addEmbeddingsToRecords($records, $embedding);
        }

        $objects = array_map(
            fn (array $record): array => Scout::prepareSearchableDocument($record['object'], $record['model'], $this),
            $records,
        );

        $index->addDocuments($objects, $firstModel->getScoutKeyName());
    }

    /**
     * Add embeddings to the given searchable records.
     *
     * @param array<int, array{model: Model, object: array<string, mixed>}> $records
     * @param array<string, mixed> $settings
     * @return array<int, array{model: Model, object: array<string, mixed>}>
     */
    protected function addEmbeddingsToRecords(array $records, array $settings): array
    {
        foreach (array_chunk($records, 100, preserve_keys: true) as $batch) {
            $inputs = [];
            $vectors = [];

            foreach ($batch as $index => $record) {
                if (! method_exists($record['model'], 'toSearchableEmbedding')) {
                    throw new ScoutException('Searchable models using generated embeddings must define a [toSearchableEmbedding] method.');
                }

                $input = $record['model']->toSearchableEmbedding();

                if (is_array($input)) {
                    $vectors[$index] = $input;

                    continue;
                }

                if (! is_string($input) || trim($input) === '') {
                    throw new ScoutException('The [toSearchableEmbedding] method must return a non-empty string or an embedding array.');
                }

                $inputs[$index] = $input;
            }

            if (! empty($inputs)) {
                $generatedVectors = $this->generateEmbeddings(array_values($inputs), $settings);

                foreach (array_keys($inputs) as $position => $index) {
                    $vectors[$index] = $generatedVectors[$position];
                }
            }

            foreach ($batch as $index => $record) {
                if (isset($record['object']['_vectors']) && ! is_array($record['object']['_vectors'])) {
                    throw new ScoutException('The Meilisearch [_vectors] attribute must be an array.');
                }

                $record['object']['_vectors'][$settings['embedder']] = $vectors[$index];

                $records[$index] = $record;
            }
        }

        return $records;
    }

    /**
     * Remove the given models from the search index.
     *
     * @param EloquentCollection<int, Model> $models
     */
    public function delete(EloquentCollection $models): void
    {
        /** @var EloquentCollection<int, Model&SearchableInterface> $models */
        $firstModel = $models->first();

        if ($firstModel === null) {
            return;
        }
        $index = $this->meilisearch->index($firstModel->indexableAs());

        $keys = $models instanceof RemoveableScoutCollection
            ? $models->pluck($firstModel->getScoutKeyName())->values()->all()
            : $models->map(fn (Model $model) => $model->getScoutKey())->values()->all();

        $index->deleteDocuments($keys);
    }

    /**
     * Perform a search against the engine.
     */
    public function search(Builder $builder): mixed
    {
        return $this->performSearch($builder, array_merge(array_filter([
            'hitsPerPage' => $builder->limit,
            'sort' => $this->buildSortFromOrderByClauses($builder),
        ]), $this->semanticSearchParameters($builder)));
    }

    /**
     * Perform a paginated search against the engine.
     */
    public function paginate(Builder $builder, int $perPage, int $page): mixed
    {
        return $this->performSearch($builder, array_merge(array_filter([
            'hitsPerPage' => $perPage,
            'page' => $page,
            'sort' => $this->buildSortFromOrderByClauses($builder),
        ]), $this->semanticSearchParameters($builder)));
    }

    /**
     * Build semantic and hybrid search parameters.
     *
     * @param Builder<*> $builder
     * @return array<string, mixed>
     */
    protected function semanticSearchParameters(Builder $builder): array
    {
        if (! $builder->semanticSearch && $builder->hybridSearch === null) {
            return [];
        }

        if (array_key_exists('hybrid', $builder->options)) {
            throw new ScoutException('Meilisearch semantic and hybrid searches cannot be combined with a custom [hybrid] option.');
        }

        $settings = $this->embeddingSettings($builder->model);

        $vector = $builder->options['vector'] ?? null;

        if (! $this->usesNativeEmbeddings($settings)) {
            $vector ??= $this->generateEmbeddings([$builder->query], $settings)[0];
        }

        $semanticRatio = $builder->hybridSearch === null
            ? 1.0
            : $builder->hybridSearch['semantic_weight'] / array_sum($builder->hybridSearch);

        $parameters = [
            'hybrid' => [
                'embedder' => $settings['embedder'],
                'semanticRatio' => $semanticRatio,
            ],
        ];

        if ($vector !== null) {
            if (! is_array($vector) || $vector === []) {
                throw new ScoutException('The Meilisearch query [vector] must be a non-empty embedding array.');
            }

            $parameters = [
                'vector' => $vector,
            ] + $parameters;
        }

        if ($builder->minimumSimilarity !== null) {
            $parameters['rankingScoreThreshold'] = $builder->minimumSimilarity;
        }

        return $parameters;
    }

    /**
     * Perform the given search on the engine.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $searchParams
     */
    protected function performSearch(Builder $builder, array $searchParams = []): mixed
    {
        $meilisearch = $this->meilisearch->index($builder->index ?? $builder->model->searchableAs());

        $searchParams = array_merge($builder->options, $searchParams);
        $filter = $this->combineFilters($searchParams['filter'] ?? null, $this->filters($builder));

        if ($filter === '') {
            unset($searchParams['filter']);
        } else {
            $searchParams['filter'] = $filter;
        }

        if (array_key_exists('attributesToRetrieve', $searchParams)) {
            $searchParams['attributesToRetrieve'] = array_merge(
                [$builder->model->getScoutKeyName()],
                $searchParams['attributesToRetrieve'],
            );
        }

        if ($builder->callback !== null) {
            $result = call_user_func(
                $builder->callback,
                $meilisearch,
                $builder->query,
                $searchParams
            );

            return $result instanceof SearchResult ? $result->getRaw() : $result;
        }

        return $meilisearch->rawSearch($builder->query, $searchParams);
    }

    /**
     * Get the filter string for the query.
     *
     * @param Builder<*> $builder
     */
    protected function filters(Builder $builder): string
    {
        $filters = collect($builder->wheres)
            ->map(function (array $where): string {
                $field = $where['field'];
                $operator = $where['operator'];
                $value = $where['value'];

                if ($value instanceof BackedEnum) {
                    $value = $value->value;
                }

                if (is_bool($value)) {
                    return sprintf('%s%s%s', $field, $operator, $value ? 'true' : 'false');
                }

                if ($value === null) {
                    return sprintf('%s %s', $field, $operator === '!=' ? 'IS NOT NULL' : 'IS NULL');
                }

                return is_numeric($value)
                    ? sprintf('%s%s%s', $field, $operator, $value)
                    : sprintf('%s%s"%s"', $field, $operator, addcslashes((string) $value, '"\\'));
            });

        $whereInOperators = [
            'whereIns' => 'IN',
            'whereNotIns' => 'NOT IN',
        ];

        foreach ($whereInOperators as $property => $operator) {
            foreach ($builder->{$property} as $key => $values) {
                $filters->push(sprintf(
                    '%s %s [%s]',
                    $key,
                    $operator,
                    collect($values)->map(function (mixed $value): string {
                        if ($value instanceof BackedEnum) {
                            $value = $value->value;
                        }

                        if (is_bool($value)) {
                            return $value ? 'true' : 'false';
                        }

                        return filter_var($value, FILTER_VALIDATE_INT) !== false
                            ? (string) $value
                            : sprintf('"%s"', addcslashes((string) $value, '"\\'));
                    })->implode(', ')
                ));
            }
        }

        return $filters->values()->implode(' AND ');
    }

    /**
     * Combine application and Builder filters without changing their precedence.
     *
     * @param null|array<mixed>|string $applicationFilters
     *
     * @return array<mixed>|string
     */
    protected function combineFilters(array|string|null $applicationFilters, string $builderFilters): string|array
    {
        if ($applicationFilters === null
            || $applicationFilters === []
            || (is_string($applicationFilters) && trim($applicationFilters) === '')) {
            return $builderFilters;
        }

        if ($builderFilters === '') {
            return $applicationFilters;
        }

        return is_array($applicationFilters)
            ? [...$applicationFilters, $builderFilters]
            : "({$applicationFilters}) AND ({$builderFilters})";
    }

    /**
     * Get the sort array for the query.
     *
     * @param Builder<*> $builder
     * @return array<string>
     */
    protected function buildSortFromOrderByClauses(Builder $builder): array
    {
        return collect($builder->orders)
            ->map(fn (array $order) => $order['column'] . ':' . $order['direction'])
            ->all();
    }

    /**
     * Pluck and return the primary keys of the given results.
     */
    public function mapIds(mixed $results): Collection
    {
        if (count($results['hits']) === 0) {
            return collect();
        }

        $hits = collect($results['hits']);
        $key = key($hits->first());

        return $hits->pluck($key)->values();
    }

    /**
     * Pluck the given results with the given primary key name.
     */
    public function mapIdsFrom(mixed $results, string $key): Collection
    {
        return count($results['hits']) === 0
            ? collect()
            : collect($results['hits'])->pluck($key)->values();
    }

    /**
     * Get the results of the query as a Collection of primary keys.
     */
    public function keys(Builder $builder): Collection
    {
        $scoutKey = $builder->model->getScoutKeyName();

        return $this->mapIdsFrom($this->runSearch($builder), $scoutKey);
    }

    /**
     * Map the given results to instances of the given model.
     */
    public function map(Builder $builder, mixed $results, Model $model): EloquentCollection
    {
        if ($results === null || count($results['hits']) === 0) {
            return $model->newCollection();
        }

        /** @var Model&SearchableInterface $model */
        $objectIds = collect($results['hits'])
            ->pluck($model->getScoutKeyName())
            ->values()
            ->all();

        /** @var array<int|string> $objectIds */
        $objectIdPositions = array_flip($objectIds);

        $scoutModels = $model->getScoutModelsByIds($builder, $objectIds);

        // Search engines serialize numeric Scout keys as strings.
        // @phpstan-ignore return.type (SearchableInterface hides the original model type from PHPStan.)
        return $scoutModels
            ->filter(fn ($m) => isset($objectIdPositions[$m->getScoutKey()]))
            ->each(function ($m) use ($results, $objectIdPositions): void {
                $result = $results['hits'][$objectIdPositions[$m->getScoutKey()]] ?? [];

                foreach ($result as $key => $value) {
                    if (str_starts_with($key, '_')) {
                        $m->withScoutMetadata($key, $value);
                    }
                }
            })
            ->sortBy(fn ($m) => $objectIdPositions[$m->getScoutKey()])
            ->values();
    }

    /**
     * Map the given results to instances of the given model via a lazy collection.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param TModel $model
     * @return LazyCollection<int, TModel>
     */
    public function lazyMap(Builder $builder, mixed $results, Model $model): LazyCollection
    {
        /** @var SearchableInterface&TModel $model */
        if (count($results['hits']) === 0) {
            return LazyCollection::empty();
        }

        $objectIds = collect($results['hits'])
            ->pluck($model->getScoutKeyName())
            ->values()
            ->all();

        /** @var array<int|string> $objectIds */
        $objectIdPositions = array_flip($objectIds);

        $cursor = $model->queryScoutModelsByIds($builder, $objectIds)->cursor();

        return $cursor
            ->filter(fn ($m) => isset($objectIdPositions[$m->getScoutKey()]))
            ->map(function ($m) use ($results, $objectIdPositions) {
                $result = $results['hits'][$objectIdPositions[$m->getScoutKey()]] ?? [];

                foreach ($result as $key => $value) {
                    if (str_starts_with($key, '_')) {
                        $m->withScoutMetadata($key, $value);
                    }
                }

                return $m;
            })
            ->sortBy(fn ($m) => $objectIdPositions[$m->getScoutKey()])
            ->values();
    }

    /**
     * Get the total count from a raw result returned by the engine.
     */
    public function getTotalCount(mixed $results): int
    {
        return $results['totalHits'] ?? $results['estimatedTotalHits'] ?? 0;
    }

    /**
     * Only imports wait for the clear. Importing after a failed clear would leave stale documents.
     */
    public function flush(Model $model): void
    {
        /** @var Model&SearchableInterface $model */
        $index = $this->meilisearch->index($model->indexableAs());

        $task = $index->deleteAllDocuments();

        if (Scout::isImporting()) {
            $this->waitForDeletion($task['taskUid'], 'index clear');
        }
    }

    /**
     * Delete every document matching the prepared Builder filters.
     */
    public function deleteByFilter(Builder $builder): void
    {
        Scout::prepareBuilder($builder, $this);

        $filter = $this->combineFilters($builder->options['filter'] ?? null, $this->filters($builder));

        if ($filter === '') {
            throw new InvalidArgumentException('Meilisearch filter deletion requires a non-empty filter.');
        }

        $indexName = $builder->index ?? $builder->model->indexableAs();

        $this->runOperation(
            'delete_by_filter',
            $builder,
            function () use ($filter, $indexName): void {
                $index = $this->meilisearch->index($indexName);
                $task = $index->deleteDocuments(['filter' => $filter]);

                $this->waitForDeletion($task['taskUid'], 'filter deletion');
            },
            index: $indexName,
        );
    }

    protected function waitForDeletion(int $taskId, string $operation): void
    {
        $deadline = hrtime(true) + static::TASK_TIMEOUT_IN_MS * 1_000_000;
        $delay = self::INITIAL_POLL_DELAY_US;

        while (hrtime(true) < $deadline) {
            $task = $this->meilisearch->getTask($taskId);
            $status = $task['status'] ?? 'unknown';
            $error = $task['error']['code'] ?? null;

            if ($status === 'succeeded' || ($status === 'failed' && $error === 'index_not_found')) {
                return;
            }

            if ($status !== 'enqueued' && $status !== 'processing') {
                $detail = $error === null ? '' : " and error [{$error}]";
                throw new ScoutException("Meilisearch {$operation} task [{$taskId}] ended with status [{$status}]{$detail}.");
            }

            // Leave one initial interval for the last poll instead of sleeping until timeout.
            $remaining = intdiv($deadline - hrtime(true), 1_000) - self::INITIAL_POLL_DELAY_US;
            if ($remaining <= 0) {
                break;
            }

            swoole_clear_error();
            Sleep::usleep(min($delay, $remaining));
            if (EngineCoroutine::isCanceled() && swoole_last_error() === SWOOLE_ERROR_CO_CANCELED) {
                throw new CanceledException('The Meilisearch task wait was canceled.');
            }

            $delay = min(5_000_000, $delay * 2);
        }

        throw new TimeOutException("Timed out waiting for Meilisearch {$operation} task [{$taskId}].");
    }

    /**
     * Create a search index.
     *
     * @throws ApiException
     */
    public function createIndex(string $name, array $options = []): mixed
    {
        try {
            $index = $this->meilisearch->getIndex($name);
        } catch (ApiException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }

            $index = null;
        }

        if ($index?->getUid() !== null) {
            return $index;
        }

        try {
            return $this->meilisearch->createIndex($name, $options);
        } catch (ApiException $exception) {
            if ($exception->errorCode !== 'index_already_exists') {
                throw $exception;
            }

            return $this->meilisearch->index($name);
        }
    }

    /**
     * Update the index settings for the given index.
     */
    public function updateIndexSettings(string $name, array $settings = []): void
    {
        $index = $this->meilisearch->index($name);

        $index->updateSettings(Arr::except($settings, 'embedders'));

        if (! empty($settings['embedders'])) {
            $index->updateEmbedders($settings['embedders']);
        }
    }

    /**
     * Configure the soft delete filter within the given settings.
     */
    public function configureSoftDeleteFilter(array $settings = []): array
    {
        $attributes = $settings['filterableAttributes'] ?? [];

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw new ScoutException(
                'Scout [meilisearch] setting [filterableAttributes] must be a list so [__soft_deleted] can be configured as filterable.',
            );
        }

        // Prepend so a wildcard filterableAttributes rule cannot disable equality on __soft_deleted.
        $settings['filterableAttributes'] = [
            '__soft_deleted',
            ...array_values(array_filter(
                $attributes,
                static fn (mixed $entry): bool => $entry !== '__soft_deleted',
            )),
        ];

        return $settings;
    }

    /**
     * Configure the given attribute as filter-only within the engine's index settings.
     */
    public function configureFilterAttribute(array $settings, string $attribute): array
    {
        $attributes = $settings['filterableAttributes'] ?? [];

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw new ScoutException(
                "Scout [meilisearch] setting [filterableAttributes] must be a list so [{$attribute}] can be configured as filter-only.",
            );
        }

        $normalized = [];

        foreach ($attributes as $entry) {
            if ($entry === $attribute) {
                continue;
            }

            if (
                ! is_array($entry)
                || ! isset($entry['attributePatterns'])
                || ! is_array($entry['attributePatterns'])
                || ! array_is_list($entry['attributePatterns'])
            ) {
                $normalized[] = $entry;

                continue;
            }

            $patterns = array_values(array_filter(
                $entry['attributePatterns'],
                static fn (mixed $pattern): bool => $pattern !== $attribute,
            ));

            if ($patterns === []) {
                continue;
            }

            $entry['attributePatterns'] = $patterns;
            $normalized[] = $entry;
        }

        // Prepend so Meilisearch matches the exact filter-only rule before any wildcard pattern.
        $settings['filterableAttributes'] = [
            [
                'attributePatterns' => [$attribute],
                'features' => [
                    'facetSearch' => false,
                    'filter' => [
                        'equality' => true,
                        'comparison' => false,
                    ],
                ],
            ],
            ...$normalized,
        ];

        return $settings;
    }

    /**
     * Delete a search index.
     *
     * @throws ApiException
     */
    public function deleteIndex(string $name): mixed
    {
        return $this->meilisearch->deleteIndex($name);
    }

    /**
     * Delete all search indexes, optionally scoped by uid prefix.
     *
     * When $prefix is non-empty, only indexes whose uid starts with $prefix
     * are deleted. When $prefix is null (or empty string, which str_starts_with
     * matches against every string), every index on the Meilisearch server
     * is deleted.
     *
     * @return array<mixed>
     */
    public function deleteAllIndexes(?string $prefix = null): array
    {
        $tasks = [];
        $limit = 1000000;

        $query = new IndexesQuery;
        $query->setLimit($limit);

        $indexes = $this->meilisearch->getIndexes($query);

        foreach ($indexes->getResults() as $index) {
            $uid = $index->getUid();

            if ($uid === null) {
                continue;
            }

            if ($prefix === null || str_starts_with($uid, $prefix)) {
                $tasks[] = $index->delete();
            }
        }

        return $tasks;
    }

    /**
     * Generate a tenant token for frontend direct search.
     *
     * Tenant tokens allow secure, scoped searches directly from the frontend
     * without exposing the admin API key. All tenants share a single index,
     * with data isolation enforced at query time via embedded filters.
     *
     * @param array<string, array{filter?: array<mixed>|string}> $searchRules Rules per index
     *
     * @see https://www.meilisearch.com/blog/multi-tenancy-guide
     */
    public function generateTenantToken(
        array $searchRules,
        string $apiKeyUid,
        #[SensitiveParameter]
        string $apiKey,
        ?DateTimeInterface $expiresAt = null
    ): string {
        if ($apiKeyUid === '') {
            throw new InvalidArgumentException('Meilisearch tenant tokens require a non-empty API key UID.');
        }

        // The SDK substitutes its client key for an empty option, which could sign for the wrong parent key.
        if ($apiKey === '') {
            throw new InvalidArgumentException('Meilisearch tenant tokens require a non-empty API key.');
        }

        return $this->meilisearch->generateTenantToken(
            $apiKeyUid,
            $searchRules,
            [
                'apiKey' => $apiKey,
                'expiresAt' => $expiresAt,
            ]
        );
    }

    /**
     * Issue a short-lived Meilisearch tenant token restricted to one filter value and index set.
     */
    public function scopedSearchKey(
        string $filterField,
        string $filterValue,
        array $indexes,
        DateTimeInterface $expiresAt,
    ): ScopedSearchKey {
        $searchKey = $this->config['search_key'] ?? null;

        if (! is_string($searchKey) || $searchKey === '') {
            throw new ScoutException(
                '[scout.meilisearch.search_key] must contain a search-only parent key.',
            );
        }

        $writeKey = $this->config['key'] ?? null;

        if (is_string($writeKey) && $writeKey === $searchKey) {
            throw new ScoutException(
                '[scout.meilisearch.search_key] must be a search-only parent key and must differ from [scout.meilisearch.key].',
            );
        }

        $uid = $this->config['search_key_uid'] ?? null;

        if (! is_string($uid) || $uid === '') {
            throw new ScoutException(
                '[scout.meilisearch.search_key_uid] must contain the matching search-only parent key UID.',
            );
        }

        $filter = sprintf('%s = "%s"', $filterField, addcslashes($filterValue, '"\\'));
        $rules = [];

        foreach ($indexes as $index) {
            $rules[$index] = ['filter' => $filter];
        }

        $credential = $this->generateTenantToken(
            searchRules: $rules,
            apiKeyUid: $uid,
            apiKey: $searchKey,
            expiresAt: $expiresAt,
        );

        return new ScopedSearchKey(
            driver: 'meilisearch',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'host' => is_string($this->config['host'] ?? null) ? $this->config['host'] : '',
            ],
        );
    }

    /**
     * Get the configured settings for a model.
     *
     * @return array<string, mixed>
     */
    protected function modelSettings(Model $model): array
    {
        return $this->config['model-settings'][$model::class] ?? [];
    }

    /**
     * Get the validated embedding settings for a model.
     *
     * @return array<string, mixed>
     */
    protected function embeddingSettings(Model $model): array
    {
        $settings = $this->modelSettings($model)['embedding'] ?? null;

        if (! is_array($settings)) {
            throw new ScoutException('No Meilisearch embedding settings have been configured for [' . $model::class . '].');
        }

        if (! isset($settings['embedder']) || ! is_string($settings['embedder']) || trim($settings['embedder']) === '') {
            throw new ScoutException('Meilisearch embedding settings must contain an [embedder].');
        }

        $driver = $settings['driver'] ?? 'hypervel-ai';

        if (! in_array($driver, ['hypervel-ai', 'meilisearch'], true)) {
            throw new ScoutException("The [{$driver}] Meilisearch embedding driver is not supported.");
        }

        $settings['driver'] = $driver;

        if ($this->usesNativeEmbeddings($settings)) {
            return $settings;
        }

        if (! isset($settings['dimensions'])
            || filter_var($settings['dimensions'], FILTER_VALIDATE_INT) === false
            || $settings['dimensions'] < 1) {
            throw new ScoutException('Meilisearch embedding settings must contain positive [dimensions].');
        }

        $settings['dimensions'] = (int) $settings['dimensions'];

        return $settings;
    }

    /**
     * Determine if Meilisearch should generate embeddings natively.
     *
     * @param array<string, mixed> $settings
     */
    protected function usesNativeEmbeddings(array $settings): bool
    {
        return ($settings['driver'] ?? null) === 'meilisearch';
    }

    /**
     * Generate and validate embeddings using the optional Hypervel AI SDK.
     *
     * @param array<int, string> $inputs
     * @param array<string, mixed> $settings
     * @return array<int, array<int, float|int>>
     */
    protected function generateEmbeddings(array $inputs, array $settings): array
    {
        if (! class_exists(Embeddings::class)) {
            throw new ScoutException('Semantic search requires the Hypervel AI SDK. Please install the [hypervel/ai] package.');
        }

        $response = Embeddings::for(array_values($inputs))
            ->dimensions($settings['dimensions'])
            ->cache()
            ->generate($settings['provider'] ?? null, $settings['model'] ?? null);

        $embeddings = $response->embeddings;

        if (count($embeddings) !== count($inputs)) {
            throw new ScoutException('Hypervel AI returned an unexpected number of embeddings.');
        }

        return $embeddings;
    }

    /**
     * Determine if the given model uses soft deletes.
     */
    protected function usesSoftDelete(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    /**
     * Get the underlying Meilisearch client.
     */
    public function getMeilisearchClient(): MeilisearchClient
    {
        return $this->meilisearch;
    }

    /**
     * Dynamically call the Meilisearch client instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->meilisearch->{$method}(...$parameters);
    }
}
