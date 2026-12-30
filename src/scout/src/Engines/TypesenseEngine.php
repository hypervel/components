<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use BackedEnum;
use DateTimeInterface;
use Hypervel\Ai\Embeddings;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\SupportsSemanticSearch;
use Hypervel\Scout\Engines\Concerns\CompilesSearchFilters;
use Hypervel\Scout\Exceptions\NotSupportedException;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Jobs\RemoveableScoutCollection;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Scout\Scout;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use InvalidArgumentException;
use SensitiveParameter;
use Stringable;
use Typesense\Client as Typesense;
use Typesense\Collection as TypesenseCollection;
use Typesense\Documents;
use Typesense\Exceptions\ObjectAlreadyExists;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\ObjectUnprocessable;
use Typesense\Exceptions\RequestMalformed;
use Typesense\Exceptions\RequestUnauthorized;
use Typesense\Exceptions\ServiceUnavailable;
use Typesense\Exceptions\TypesenseClientError;

use function array_chunk;
use function array_diff;
use function array_fill;
use function array_filter;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_search;
use function array_slice;
use function array_sum;
use function array_values;
use function call_user_func;
use function class_exists;
use function count;
use function explode;
use function filter_var;
use function get_class;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function method_exists;
use function min;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function trim;

/**
 * Typesense search engine implementation.
 *
 * Provides full-text, semantic, and hybrid search using Typesense as the backend.
 */
class TypesenseEngine extends Engine implements ConfiguresFilterAttributes, DeletesByFilter, IssuesScopedSearchKeys, PreparesPartitionedSearch, SupportsSemanticSearch
{
    use CompilesSearchFilters;

    private const int MAX_DELETE_FILTER_BYTES = 4096;

    /**
     * The maximum number of results that can be fetched per page.
     */
    private int $maxPerPage = 250;

    /**
     * Create a new TypesenseEngine instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected Typesense $typesense,
        protected int $maxTotalResults,
        #[SensitiveParameter]
        protected array $config = []
    ) {
    }

    /**
     * Update the given models in the search index.
     *
     * @param EloquentCollection<int, Model> $models
     * @throws TypesenseClientError
     */
    public function update(EloquentCollection $models): void
    {
        /** @var EloquentCollection<int, Model&SearchableInterface> $models */
        $firstModel = $models->first();

        if ($firstModel === null) {
            return;
        }

        if ($this->usesSoftDelete($firstModel) && config()->boolean('scout.soft_delete')) {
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

        $collectionName = $firstModel->indexableAs();
        $collection = $this->collection($collectionName);

        try {
            $this->importDocuments($collection, $objects);
        } catch (ObjectNotFound) {
            $this->createCollectionFromModel($firstModel, $collectionName);
            $this->importDocuments($collection, $objects);
        }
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
                $record['object'][$settings['attribute']] = $vectors[$index];

                $records[$index] = $record;
            }
        }

        return $records;
    }

    /**
     * @param array<int, array<string, mixed>> $documents
     * @throws TypesenseClientError
     */
    private function importDocuments(TypesenseCollection $collection, array $documents): void
    {
        $action = $this->getConfig('typesense.import_action', 'upsert');

        /** @var list<array{success: false, error: string}|array{success: true}> $results */
        $results = $collection->getDocuments()->import($documents, ['action' => $action]);
        $failures = 0;
        $firstFailure = null;

        foreach ($results as $offset => $result) {
            if ($result['success'] === true) {
                continue;
            }

            ++$failures;
            $firstFailure ??= sprintf('First failure at document %d: %s', $offset + 1, $result['error']);
        }

        if ($firstFailure !== null) {
            throw new TypesenseClientError("Typesense import failures: {$failures}. {$firstFailure}");
        }
    }

    /**
     * Remove the given models from the search index.
     *
     * @param EloquentCollection<int, Model> $models
     * @throws TypesenseClientError
     */
    public function delete(EloquentCollection $models): void
    {
        $storedKeys = $models instanceof RemoveableScoutCollection;
        $ids = [];
        $index = '';
        $filterBytes = 0;

        /** @var Model&SearchableInterface $model */
        foreach ($models as $model) {
            $id = (string) ($storedKeys
                ? $model->getAttribute($model->getScoutKeyName())
                : $model->getScoutKey());
            $target = $model->indexableAs();
            $canBatch = preg_match('/\A[A-Za-z0-9._-]+\z/', $id) === 1;

            // The SDK URL-encodes id:=[] and each comma (%2C). Simple IDs pass through unchanged.
            $nextBytes = $filterBytes + 3 + strlen($id);
            if ($ids !== [] && (! $canBatch || $target !== $index || $nextBytes > self::MAX_DELETE_FILTER_BYTES)) {
                $this->deleteDocuments($index, $ids);
                $ids = [];
            }

            if (! $canBatch) {
                $this->deleteDocuments($target, [$id]);
                continue;
            }

            $index = $target;
            $filterBytes = $ids === [] ? strlen('id%3A%3D%5B%5D') + strlen($id) : $nextBytes;
            $ids[] = $id;
        }

        if ($ids !== []) {
            $this->deleteDocuments($index, $ids);
        }
    }

    /**
     * @param non-empty-list<string> $ids
     */
    private function deleteDocuments(string $index, array $ids): void
    {
        $documents = $this->collection($index)->getDocuments();

        try {
            if (count($ids) === 1) {
                $documents[$ids[0]]->delete();

                return;
            }

            $documents->delete(['filter_by' => 'id:=[' . implode(',', $ids) . ']']);
        } catch (ObjectNotFound) {
            // The document or collection is already absent.
        }
    }

    /**
     * Perform a search against the engine.
     *
     * @throws TypesenseClientError
     */
    public function search(Builder $builder): mixed
    {
        // If the limit exceeds Typesense's capabilities, perform a paginated search
        if ($builder->limit !== null && $builder->limit >= $this->maxPerPage) {
            return $this->performPaginatedSearch($builder);
        }

        // Cap per_page by both maxPerPage (Typesense limit) and maxTotalResults (config limit)
        $perPage = min($builder->limit ?? $this->maxPerPage, $this->maxPerPage, $this->maxTotalResults);

        return $this->performSearch(
            $builder,
            $this->buildSearchParameters($builder, 1, $perPage)
        );
    }

    /**
     * Perform a paginated search against the engine.
     *
     * @throws TypesenseClientError
     */
    public function paginate(Builder $builder, int $perPage, int $page): mixed
    {
        $page = max(1, $page);

        if ($perPage < 1 || $perPage > $this->maxPerPage) {
            throw new InvalidArgumentException(
                "Typesense pagination requires perPage to be between 1 and {$this->maxPerPage}."
            );
        }

        return $this->performSearch(
            $builder,
            $this->buildSearchParameters($builder, $page, $perPage)
        );
    }

    /**
     * Perform the given search on the engine.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $options
     * @throws TypesenseClientError
     */
    protected function performSearch(Builder $builder, array $options = []): mixed
    {
        $collectionName = $builder->index ?? $builder->model->searchableAs();
        $documents = $this->collection($collectionName)->getDocuments();

        if ($builder->callback !== null) {
            return call_user_func($builder->callback, $documents, $builder->query, $options);
        }

        try {
            return $this->executeSearch($builder, $documents, $options);
        } catch (ObjectNotFound) {
            $this->createCollectionFromModel($builder->model, $collectionName);

            return $this->executeSearch($builder, $documents, $options);
        }
    }

    /**
     * Execute the given search using the appropriate Typesense endpoint.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $options
     * @throws TypesenseClientError
     */
    protected function executeSearch(Builder $builder, Documents $documents, array $options): mixed
    {
        if (! isset($options['vector_query'])) {
            return $documents->search($options);
        }

        // Serialized embeddings may exceed Typesense's query string length, so send them in a multi-search body.
        $results = $this->typesense->getMultiSearch()->perform([
            'searches' => [
                array_merge($options, [
                    'collection' => $builder->index ?? $builder->model->searchableAs(),
                ]),
            ],
        ]);

        $result = $results['results'][0] ?? [];

        if (isset($result['error'])) {
            throw $this->marshalMultiSearchException($result);
        }

        return $result;
    }

    /**
     * Convert a multi-search error result into a Typesense exception.
     *
     * @param array{code?: int, error: string} $result
     */
    protected function marshalMultiSearchException(array $result): TypesenseClientError
    {
        $exception = match ((int) ($result['code'] ?? 500)) {
            400 => new RequestMalformed,
            401 => new RequestUnauthorized,
            404 => new ObjectNotFound,
            409 => new ObjectAlreadyExists,
            422 => new ObjectUnprocessable,
            503 => new ServiceUnavailable,
            default => new TypesenseClientError,
        };

        return $exception->setMessage($result['error']);
    }

    /**
     * Perform a paginated search on the engine.
     *
     * @param Builder<*> $builder
     * @return array{hits?: list<mixed>, grouped_hits?: list<mixed>, found: int, out_of: int, page: int, request_params: array<string, mixed>}
     * @throws TypesenseClientError
     */
    protected function performPaginatedSearch(Builder $builder): array
    {
        /** @var int $builderLimit */
        $builderLimit = $builder->limit;
        $target = min($builderLimit, $this->maxTotalResults);
        $perPage = min($target, $this->maxPerPage);
        $page = 1;
        $results = [];
        $key = 'hits';
        $totalFound = 0;
        $totalOutOf = 0;
        $firstPageParameters = $this->buildSearchParameters($builder, $page, $perPage);
        $requestParameters = $firstPageParameters;

        while (count($results) < $target) {
            /** @var array{hits?: list<mixed>, grouped_hits?: list<mixed>, found?: int, out_of?: int, ...} $searchResults */
            $searchResults = $this->performSearch($builder, $requestParameters);

            if ($page === 1) {
                $key = isset($searchResults['grouped_hits']) ? 'grouped_hits' : 'hits';
                $totalFound = $searchResults['found'] ?? 0;
                $totalOutOf = $searchResults['out_of'] ?? 0;
            }

            $hits = $searchResults[$key] ?? [];
            array_push($results, ...array_slice($hits, 0, $target - count($results)));

            // Typesense estimates the number of groups, so a full page can have more groups after it.
            if (count($hits) < $perPage || ($key === 'hits' && count($results) >= $totalFound)) {
                break;
            }

            $requestParameters['page'] = ++$page;
        }

        return [
            $key => $results,
            'found' => $totalFound,
            'out_of' => $totalOutOf,
            'page' => 1,
            'request_params' => $firstPageParameters,
        ];
    }

    /**
     * Build the search parameters for a given Scout query builder.
     *
     * @param Builder<*> $builder
     * @return array<string, mixed>
     */
    public function buildSearchParameters(Builder $builder, int $page, ?int $perPage): array
    {
        $modelClass = get_class($builder->model);
        $modelSettings = $this->getConfig("typesense.model-settings.{$modelClass}.search-parameters", []);

        $parameters = $this->applyApplicationOptions($builder, [
            'q' => $builder->query,
            'query_by' => $modelSettings['query_by'] ?? '',
            'highlight_start_tag' => '<mark>',
            'highlight_end_tag' => '</mark>',
            'snippet_threshold' => 30,
            'exhaustive_search' => false,
            'use_cache' => false,
            'cache_ttl' => 60,
            'prioritize_exact_match' => true,
            'enable_overrides' => true,
            'highlight_affix_num_tokens' => 4,
            'prefix' => $modelSettings['prefix'] ?? true,
        ]);

        $parameters['filter_by'] = $this->combineFilters(
            $parameters['filter_by'] ?? '',
            $this->filters($builder),
        );

        if (! empty($builder->orders)) {
            if (! empty($parameters['sort_by'])) {
                $parameters['sort_by'] .= ',';
            } else {
                $parameters['sort_by'] = '';
            }

            $parameters['sort_by'] .= implode(',', $this->buildSortFromOrderByClauses($builder));
        }

        $parameters['page'] = $page;
        $parameters['per_page'] = $perPage;

        return $this->applySemanticSearchParameters($builder, $parameters);
    }

    /**
     * @param Builder<*> $builder
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    private function applyApplicationOptions(Builder $builder, array $defaults = []): array
    {
        $modelOptions = ! $builder->explicitFiltersOnly && method_exists($builder->model, 'typesenseSearchParameters')
            ? $builder->model->typesenseSearchParameters()
            : [];

        return array_merge($defaults, $modelOptions, $builder->options);
    }

    /**
     * Apply semantic and hybrid search parameters to the search parameters.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    protected function applySemanticSearchParameters(Builder $builder, array $parameters): array
    {
        if (! $builder->semanticSearch && $builder->hybridSearch === null) {
            return $parameters;
        }

        if (array_key_exists('vector_query', $builder->options)) {
            throw new ScoutException('Typesense semantic and hybrid searches cannot be combined with a custom [vector_query] option.');
        }

        $settings = $this->embeddingSettings($builder->model);

        unset($parameters['vector']);

        if ($builder->semanticSearch) {
            $parameters = $this->usesNativeEmbeddings($settings)
                ? $this->applyNativeSemanticQueryBy($parameters, $settings['attribute'])
                : array_merge($parameters, ['q' => '*']);
        } else {
            $parameters = $this->applyHybridQueryBy($parameters, $settings);
        }

        if (($vectorQuery = $this->buildVectorQueryParameter($builder, $settings)) !== null) {
            $parameters['vector_query'] = $vectorQuery;
        }

        $parameters['exclude_fields'] = $this->appendField($parameters['exclude_fields'] ?? '', $settings['attribute']);

        return $parameters;
    }

    /**
     * Target the embedding field for a semantic search using native embeddings.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    protected function applyNativeSemanticQueryBy(array $parameters, string $attribute): array
    {
        $parameters['query_by'] = $attribute;

        // Remote embedders reject prefix searches on embedding fields.
        $parameters['prefix'] = false;

        unset($parameters['query_by_weights']);

        foreach (['num_typos', 'infix'] as $parameter) {
            if (isset($parameters[$parameter]) && str_contains((string) $parameters[$parameter], ',')) {
                unset($parameters[$parameter]);
            }
        }

        return $parameters;
    }

    /**
     * Prepare the "query_by" fields and their per-field parameters for a hybrid search.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function applyHybridQueryBy(array $parameters, array $settings): array
    {
        $fields = array_filter(array_map('trim', explode(',', (string) ($parameters['query_by'] ?? ''))));

        if (empty(array_diff($fields, [$settings['attribute']]))) {
            throw new ScoutException('Typesense hybrid searches require at least one keyword field in the [query_by] search parameter.');
        }

        if (! $this->usesNativeEmbeddings($settings)) {
            return $parameters;
        }

        if (! in_array($settings['attribute'], $fields, true)) {
            $fields[] = $settings['attribute'];
            $parameters['query_by'] = implode(',', $fields);

            if (isset($parameters['query_by_weights']) && $parameters['query_by_weights'] !== '') {
                $parameters['query_by_weights'] .= ',0';
            }

            foreach (['num_typos' => '0', 'infix' => 'off'] as $parameter => $placeholder) {
                if (isset($parameters[$parameter]) && str_contains((string) $parameters[$parameter], ',')) {
                    $parameters[$parameter] .= ',' . $placeholder;
                }
            }
        }

        // Remote embedders reject prefix searches on embedding fields, so prefix search must be disabled for that field.
        if ($parameters['prefix'] === true || $parameters['prefix'] === 'true') {
            $prefixes = array_fill(0, count($fields), 'true');
        } elseif (is_string($parameters['prefix']) && str_contains($parameters['prefix'], ',')) {
            $prefixes = explode(',', $parameters['prefix']);
        } else {
            return $parameters;
        }

        $prefixes[array_search($settings['attribute'], array_values($fields), true)] = 'false';
        $parameters['prefix'] = implode(',', $prefixes);

        return $parameters;
    }

    /**
     * Build the "vector_query" parameter for the search.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $settings
     */
    protected function buildVectorQueryParameter(Builder $builder, array $settings): ?string
    {
        if ($this->usesNativeEmbeddings($settings)) {
            $vector = [];
        } else {
            $vector = $builder->options['vector']
                ?? $this->generateEmbeddings([$builder->query], $settings)[0];

            if (! is_array($vector) || empty($vector)) {
                throw new ScoutException('The Typesense query [vector] must be a non-empty embedding array.');
            }
        }

        $options = [];

        if ($builder->hybridSearch !== null) {
            $options[] = 'alpha: ' . ($builder->hybridSearch['semantic_weight'] / array_sum($builder->hybridSearch));
        }

        if ($builder->minimumSimilarity !== null) {
            $options[] = 'distance_threshold: ' . (1 - $builder->minimumSimilarity);
        }

        if (empty($vector) && empty($options)) {
            return null;
        }

        return sprintf(
            '%s:([%s]%s)',
            $settings['attribute'],
            implode(', ', $vector),
            empty($options) ? '' : ', ' . implode(', ', $options)
        );
    }

    /**
     * Append a field to a comma-separated field list if not already present.
     */
    protected function appendField(string $fields, string $field): string
    {
        $fields = array_filter(array_map('trim', explode(',', $fields)));

        if (! in_array($field, $fields, true)) {
            $fields[] = $field;
        }

        return implode(',', $fields);
    }

    /**
     * Combine application and Builder filters without changing their precedence.
     */
    protected function combineFilters(string $applicationFilters, string $builderFilters): string
    {
        if (trim($applicationFilters) === '') {
            return $builderFilters;
        }

        if ($builderFilters === '') {
            return $applicationFilters;
        }

        return "({$applicationFilters}) && ({$builderFilters})";
    }

    /**
     * Prepare the filters for a given search query.
     *
     * @param Builder<*> $builder
     */
    protected function filters(Builder $builder): string
    {
        $filters = [];

        foreach ($builder->wheres as ['field' => $field, 'operator' => $operator, 'value' => $value]) {
            $this->validateFieldName($field);
            if ($value === null) {
                throw new InvalidArgumentException('Typesense cannot filter on null. Index a boolean field to track whether a value is present.');
            }

            $value = $this->formatFilterValue($value);

            if ($operator !== '=' && $operator !== '!=' && ! is_numeric($value)) {
                throw new InvalidArgumentException('Typesense ordering comparisons require numeric values.');
            }

            $filters[] = $field . ':' . $operator . $value;
        }

        foreach (['=' => $builder->whereIns, '!=' => $builder->whereNotIns] as $operator => $clauses) {
            foreach ($clauses as ['field' => $field, 'values' => $values]) {
                $this->validateFieldName($field);
                $items = [];
                foreach ($values as $value) {
                    $items[] = $this->formatFilterValue($value, inList: true);
                }

                $filters[] = $field . ':' . $operator . '[' . implode(', ', $items) . ']';
            }
        }

        return implode(' && ', $filters);
    }

    protected function formatFilterValue(string|int|float|bool|BackedEnum|Stringable $value, bool $inList = false): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_float($value)) {
            return $this->formatFilterFloat($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (preg_match('/\A[A-Za-z0-9._-]+\z/', $value) && ! str_contains($value, '..')) {
            return $value;
        }

        $trimmed = trim($value);

        if ($trimmed === $value && is_numeric($value)) {
            return $value;
        }

        if ($trimmed === ''
            || str_contains($value, '`')
            || str_ends_with($trimmed, '*')
            || (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"'))) {
            throw new InvalidArgumentException('Typesense cannot represent this filter value as a single exact literal.');
        }

        // Typesense recognizes backtick quoting only inside lists.
        return $inList ? "`{$value}`" : "[`{$value}`]";
    }

    /**
     * Pluck and return the primary keys of the given results.
     */
    public function mapIds(mixed $results): Collection
    {
        return isset($results['grouped_hits'])
            ? collect($results['grouped_hits'])->pluck('hits.0.document.id')
            : collect($results['hits'] ?? [])->pluck('document.id');
    }

    /**
     * Map the given results to instances of the given model.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param TModel $model
     * @return EloquentCollection<int, TModel>
     */
    public function map(Builder $builder, mixed $results, Model $model): EloquentCollection
    {
        if ($this->getTotalCount($results) === 0) {
            return $model->newCollection();
        }

        /** @var array<int|string> $objectIds */
        $objectIds = $this->mapIds($results)->all();
        $objectIdPositions = array_flip($objectIds);

        /** @var Model&SearchableInterface $model */
        $scoutModels = $model->getScoutModelsByIds($builder, $objectIds);

        /** @var EloquentCollection<int, TModel> */
        return $scoutModels
            ->filter(static function (Model $m) use ($objectIdPositions): bool {
                return isset($objectIdPositions[$m->getScoutKey()]);
            })
            ->sortBy(static function (Model $m) use ($objectIdPositions): int {
                return $objectIdPositions[$m->getScoutKey()];
            })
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
        if ((int) ($results['found'] ?? 0) === 0) {
            return LazyCollection::empty();
        }

        /** @var array<int|string> $objectIds */
        $objectIds = $this->mapIds($results)->all();
        $objectIdPositions = array_flip($objectIds);

        return $model->queryScoutModelsByIds($builder, $objectIds)
            ->cursor()
            ->filter(static function (Model $m) use ($objectIdPositions): bool {
                return isset($objectIdPositions[$m->getScoutKey()]);
            })
            ->sortBy(static function (Model $m) use ($objectIdPositions): int {
                return $objectIdPositions[$m->getScoutKey()];
            })
            ->values();
    }

    /**
     * Get the total count from a raw result returned by the engine.
     */
    public function getTotalCount(mixed $results): int
    {
        return (int) ($results['found'] ?? 0);
    }

    /**
     * Flush all of the model's records from the engine.
     *
     * @throws TypesenseClientError
     */
    public function flush(Model $model): void
    {
        /** @var Model&SearchableInterface $model */
        try {
            $this->collection($model->indexableAs())->delete();
        } catch (ObjectNotFound) {
            // The collection is already absent.
        }
    }

    /**
     * Delete every document matching the prepared Builder filters.
     */
    public function deleteByFilter(Builder $builder): void
    {
        Scout::prepareBuilder($builder, $this);

        $rawFilter = $this->applyApplicationOptions($builder)['filter_by'] ?? '';
        $this->validateDeleteFilter($rawFilter);
        $filters = $this->combineFilters($rawFilter, $this->filters($builder));

        if (trim($filters) === '') {
            throw new InvalidArgumentException('Typesense filter deletion requires a non-empty filter.');
        }

        $index = $builder->index ?? $builder->model->indexableAs();

        $this->runOperation(
            'delete_by_filter',
            $builder,
            function () use ($filters, $index): void {
                $collection = $this->collection($index);

                try {
                    $collection->getDocuments()->delete(['filter_by' => $filters]);
                } catch (ObjectNotFound) {
                    // The collection is already absent.
                }
            },
            index: $index,
        );
    }

    private function validateDeleteFilter(string $filter): void
    {
        if (! str_contains($filter, '*')) {
            return;
        }

        // @TODO: Remove this guard once the minimum Typesense version fixes prefix expansion on delete.
        // Only standalone ID wildcards bypass prefix expansion, including inside joins.
        $remaining = preg_replace('~(?:^|\(|&&|\|\|)\s*id\s*:\s*=?\s*\*(?=\s*(?:$|\)|&&|\|\|))~', '', $filter);

        if ($remaining === null || str_contains($remaining, '*')) {
            throw new InvalidArgumentException('Typesense can delete the wrong records with prefix filters. Use exact filters or delete by ID.');
        }
    }

    /**
     * Create a search index.
     *
     * @throws NotSupportedException
     */
    #[Unsupported('Indexes are created automatically when objects are added.')]
    public function createIndex(string $name, array $options = []): mixed
    {
        throw new NotSupportedException('Typesense indexes are created automatically upon adding objects.');
    }

    /**
     * Delete a search index.
     *
     * @return array<string, mixed>
     * @throws TypesenseClientError
     * @throws ObjectNotFound
     */
    public function deleteIndex(string $name): array
    {
        return $this->collection($name)->delete();
    }

    /**
     * Configure the given attribute as a filter-only string field within a Typesense collection schema.
     */
    public function configureFilterAttribute(array $settings, string $attribute): array
    {
        $fields = $settings['fields'] ?? null;

        if (! is_array($fields) || ! array_is_list($fields)) {
            return $settings;
        }

        $settings['fields'] = [
            ...array_values(array_filter(
                $fields,
                static fn (mixed $field): bool => ! is_array($field)
                    || ($field['name'] ?? null) !== $attribute,
            )),
            [
                'name' => $attribute,
                'type' => 'string',
            ],
        ];

        return $settings;
    }

    /**
     * Issue a short-lived Typesense scoped search key restricted to one filter value.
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
                '[scout.typesense.search_key] must contain a search-only parent key.',
            );
        }

        $clientSettings = is_array($this->config['client-settings'] ?? null)
            ? $this->config['client-settings']
            : [];
        $writeKey = $clientSettings['api_key'] ?? null;

        if (is_string($writeKey) && $writeKey === $searchKey) {
            throw new ScoutException(
                '[scout.typesense.search_key] must be a search-only parent key and must differ from [scout.typesense.client-settings.api_key].',
            );
        }

        $this->validateFieldName($filterField);
        $filter = $filterField . ':=' . $this->formatFilterValue($filterValue);

        $credential = $this->typesense->keys->generateScopedSearchKey(
            $searchKey,
            [
                'filter_by' => $filter,
                'filter_curated_hits' => true,
                'expires_at' => $expiresAt->getTimestamp(),
            ],
        );

        /** @var list<array<string, mixed>> $configuredNodes */
        $configuredNodes = is_array($clientSettings['nodes'] ?? null)
            ? $clientSettings['nodes']
            : [];

        // Only browser connection fields may cross this response boundary.
        $nodes = array_map(
            static fn (array $node): array => Arr::only(
                $node,
                ['host', 'port', 'path', 'protocol'],
            ),
            $configuredNodes,
        );

        return new ScopedSearchKey(
            driver: 'typesense',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'nodes' => $nodes,
            ],
        );
    }

    /**
     * Create the model's Typesense collection.
     *
     * @param Model&SearchableInterface $model
     * @throws TypesenseClientError
     */
    protected function createCollectionFromModel(Model $model, string $collectionName): void
    {
        $modelClass = get_class($model);
        $schema = $this->getConfig("typesense.model-settings.{$modelClass}.collection-schema", []);

        if (method_exists($model, 'typesenseCollectionSchema')) {
            $schema = $model->typesenseCollectionSchema();
        }

        // Keep target selection authoritative even when a settings callback supplies a different name.
        unset($schema['name']);
        $schema = Scout::prepareIndexSettings($schema, $model, $this, $collectionName);
        $schema['name'] = $collectionName;

        try {
            $this->typesense->getCollections()->create($schema);
        } catch (ObjectAlreadyExists) {
            // Another process created the collection first.
        }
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
            throw new ScoutException('No Typesense embedding settings have been configured for [' . $model::class . '].');
        }

        if (! isset($settings['attribute']) || ! is_string($settings['attribute']) || trim($settings['attribute']) === '') {
            throw new ScoutException('Typesense embedding settings must contain an [attribute].');
        }

        $driver = $settings['driver'] ?? 'hypervel-ai';

        if (! in_array($driver, ['hypervel-ai', 'typesense'], true)) {
            throw new ScoutException("The [{$driver}] Typesense embedding driver is not supported.");
        }

        $settings['driver'] = $driver;

        if ($this->usesNativeEmbeddings($settings)) {
            return $settings;
        }

        if (! isset($settings['dimensions'])
            || filter_var($settings['dimensions'], FILTER_VALIDATE_INT) === false
            || $settings['dimensions'] < 1) {
            throw new ScoutException('Typesense embedding settings must contain positive [dimensions].');
        }

        $settings['dimensions'] = (int) $settings['dimensions'];

        return $settings;
    }

    /**
     * Determine if Typesense should generate embeddings natively.
     *
     * @param array<string, mixed> $settings
     */
    protected function usesNativeEmbeddings(array $settings): bool
    {
        return ($settings['driver'] ?? null) === 'typesense';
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
     * Get a detached Typesense collection handle.
     */
    protected function collection(string $name): TypesenseCollection
    {
        $collections = $this->typesense->getCollections();
        $collection = $collections[$name];
        unset($collections[$name]);

        return $collection;
    }

    /**
     * Determine if model uses soft deletes.
     */
    protected function usesSoftDelete(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    /**
     * Get the underlying Typesense client.
     */
    public function getTypesenseClient(): Typesense
    {
        return $this->typesense;
    }

    /**
     * Get a Scout configuration value.
     */
    protected function getConfig(string $key, mixed $default = null): mixed
    {
        // @phpstan-ignore hypervel.untypedConfigRead (This accessor reads action names and structured Typesense model settings.)
        return Container::getInstance()
            ->make('config')
            ->get("scout.{$key}", $default);
    }

    /**
     * Dynamically proxy missing methods to the Typesense client instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->typesense->{$method}(...$parameters);
    }
}
