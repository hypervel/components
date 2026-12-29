<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use Algolia\AlgoliaSearch\Api\SearchClient as AlgoliaSearchClient;
use Algolia\AlgoliaSearch\Exceptions\AlgoliaException;
use Algolia\AlgoliaSearch\Exceptions\NotFoundException;
use Algolia\AlgoliaSearch\Model\Search\FetchedIndex;
use Algolia\AlgoliaSearch\Model\Search\GetTaskResponse;
use Algolia\AlgoliaSearch\Model\Search\UpdatedAtResponse;
use BackedEnum;
use DateTimeInterface;
use Hypervel\Context\RequestContext;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\Exceptions\NotSupportedException;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Jobs\RemoveableScoutCollection;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Scout\Scout;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use InvalidArgumentException;
use SensitiveParameter;

use function array_filter;
use function array_flip;
use function array_is_list;
use function array_merge;
use function array_values;
use function call_user_func;
use function count;
use function filter_var;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_scalar;
use function is_string;
use function json_encode;
use function method_exists;
use function preg_match;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * Algolia search engine implementation (v4 client).
 *
 * The engine survives requests. Pass X-Forwarded-For and X-Algolia-UserToken
 * with each call so a search cannot inherit another user's identity.
 */
class AlgoliaEngine extends Engine implements ConfiguresFilterAttributes, DeletesByFilter, IssuesScopedSearchKeys, PreparesPartitionedSearch, UpdatesIndexSettings
{
    /**
     * Create a new AlgoliaEngine instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected AlgoliaSearchClient $algolia,
        protected bool $softDelete = false,
        protected bool $identify = false,
        #[SensitiveParameter]
        protected array $config = [],
    ) {
    }

    /**
     * Update the given models in the search index.
     *
     * @param EloquentCollection<int, Model> $models
     * @throws AlgoliaException
     */
    public function update(EloquentCollection $models): void
    {
        /** @var EloquentCollection<int, Model&SearchableInterface> $models */
        $firstModel = $models->first();

        if ($firstModel === null) {
            return;
        }
        $index = $firstModel->indexableAs();

        if ($this->usesSoftDelete($firstModel) && $this->softDelete) {
            $models->each->pushSoftDeleteMetadata();
        }

        $objects = $models->map(function (Model $model) {
            $searchableData = $model->toSearchableArray();

            if (empty($searchableData)) {
                return null;
            }

            $document = array_merge(
                $searchableData,
                $model->scoutMetadata(),
                ['objectID' => $model->getScoutKey()],
            );

            return Scout::prepareSearchableDocument($document, $model, $this);
        })
            ->filter()
            ->values()
            ->all();

        if (! empty($objects)) {
            $this->algolia->saveObjects($index, $objects);
        }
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

        $keys = $models instanceof RemoveableScoutCollection
            ? $models->pluck($firstModel->getScoutKeyName())
            : $models->map(fn (Model $model) => $model->getScoutKey());

        $this->algolia->deleteObjects($firstModel->indexableAs(), $keys->all());
    }

    /**
     * Perform a search against the engine.
     */
    public function search(Builder $builder): mixed
    {
        return $this->performSearch($builder, array_filter([
            'hitsPerPage' => $builder->limit,
        ]));
    }

    /**
     * Perform a paginated search against the engine.
     */
    public function paginate(Builder $builder, int $perPage, int $page): mixed
    {
        return $this->performSearch($builder, [
            'hitsPerPage' => $perPage,
            'page' => $page - 1,
        ]);
    }

    /**
     * Perform the given search on the engine.
     *
     * @param Builder<*> $builder
     * @param array<string, mixed> $options
     */
    protected function performSearch(Builder $builder, array $options = []): mixed
    {
        $options = array_merge($builder->options, $options);
        $filters = $this->combineFilters($options['filters'] ?? '', $this->filters($builder));

        if ($filters === '') {
            unset($options['filters']);
        } else {
            $options['filters'] = $filters;
        }

        if ($builder->callback !== null) {
            return call_user_func(
                $builder->callback,
                $this->algolia,
                $builder->query,
                $options,
            );
        }

        $queryParams = array_merge(['query' => $builder->query], $options);

        $requestOptions = [];
        if ($this->identify) {
            $headers = $this->identifyHeaders();
            if ($headers !== []) {
                $requestOptions['headers'] = $headers;
            }
        }

        return $this->algolia->searchSingleIndex(
            $builder->index ?? $builder->model->searchableAs(),
            $queryParams,
            $requestOptions,
        );
    }

    /**
     * Build per-request identify headers for the current request.
     *
     * Reads the current coroutine-local request directly from RequestContext
     * rather than via the request() helper. Matches the pattern used by
     * CookieJar and other Hypervel code that needs request state without
     * depending on HttpServiceProvider being registered. Returns an empty
     * array when no request is in context (e.g. CLI, queue jobs), the IP
     * is missing or private/reserved, or no authenticated user is present.
     *
     * @return array<string, string>
     */
    protected function identifyHeaders(): array
    {
        $headers = [];
        $request = RequestContext::getOrNull();

        if ($request === null) {
            return $headers;
        }

        $ip = $request->ip();
        if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            $headers['X-Forwarded-For'] = $ip;
        }

        $user = $request->user();
        if ($user !== null && method_exists($user, 'getKey')) {
            $key = $user->getKey();
            if ($key !== null) {
                $headers['X-Algolia-UserToken'] = (string) $key;
            }
        }

        return $headers;
    }

    /**
     * Get the filter expression for the query.
     *
     * @param Builder<*> $builder
     */
    protected function filters(Builder $builder): string
    {
        $wheres = collect($builder->wheres)
            ->map(function (array $where): string {
                $field = $where['field'];
                $operator = $where['operator'];
                $value = $where['value'];

                if (! in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true)) {
                    throw new InvalidArgumentException("Unsupported Algolia filter operator [{$operator}].");
                }

                if (in_array($operator, ['<', '>', '<=', '>='], true)) {
                    $formattedValue = $this->formatFilterValue($value);

                    if ($value instanceof BackedEnum) {
                        $value = $value->value;
                    }

                    if (is_bool($value)) {
                        $value = $value ? '1' : '0';
                    } elseif (is_int($value) || is_float($value)) {
                        $value = $formattedValue;
                    } elseif (preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) !== 1) {
                        throw new InvalidArgumentException('Algolia ordering filters require a numeric value.');
                    }

                    return $field . $operator . $value;
                }

                $expression = $this->equalityFilter($field, $value);

                return $operator === '!=' ? 'NOT ' . $expression : $expression;
            })
            ->values();

        $whereIns = collect($builder->whereIns)
            ->map(function (array $values, string $key): string {
                if ($values === []) {
                    return '0:1';
                }

                return '(' . collect($values)
                    ->map(fn (mixed $value): string => $this->equalityFilter($key, $value))
                    ->implode(' OR ') . ')';
            })
            ->values();

        $whereNotIns = collect($builder->whereNotIns)
            ->map(function (array $values, string $key): string {
                if ($values === []) {
                    return '';
                }

                return collect($values)
                    ->map(fn (mixed $value): string => 'NOT ' . $this->equalityFilter($key, $value))
                    ->implode(' AND ');
            })
            ->values();

        return $wheres->merge($whereIns)->merge($whereNotIns)->filter()->implode(' AND ');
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

        return "({$applicationFilters}) AND ({$builderFilters})";
    }

    /**
     * Build an equality filter for the given field and value.
     */
    protected function equalityFilter(string $field, mixed $value): string
    {
        $formattedValue = $this->formatFilterValue($value);

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return $field . (is_int($value) || is_float($value) ? ' = ' : ':') . $formattedValue;
    }

    /**
     * Format the given value for use in an Algolia filter.
     */
    protected function formatFilterValue(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value === null) {
            throw new InvalidArgumentException('Algolia filters do not support null values.');
        }

        if (! is_scalar($value)) {
            throw new InvalidArgumentException('Algolia filters require scalar values.');
        }

        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException('Algolia filters require finite numeric values.');
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * Pluck and return the primary keys of the given results.
     */
    public function mapIds(mixed $results): Collection
    {
        return collect($results['hits'])->pluck('objectID')->values();
    }

    /**
     * Map the given results to instances of the given model.
     */
    public function map(Builder $builder, mixed $results, Model $model): EloquentCollection
    {
        if (count($results['hits']) === 0) {
            return $model->newCollection();
        }

        $objectIds = collect($results['hits'])->pluck('objectID')->values()->all();

        /** @var array<int|string> $objectIds */
        $objectIdPositions = array_flip($objectIds);

        /** @var Model&SearchableInterface $model */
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

        $objectIds = collect($results['hits'])->pluck('objectID')->values()->all();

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
        return $results['nbHits'];
    }

    /**
     * Flush all of the model's records from the engine.
     */
    public function flush(Model $model): void
    {
        /** @var Model&SearchableInterface $model */
        $this->algolia->clearObjects($model->indexableAs());
    }

    /**
     * Delete every document matching the prepared Builder filters.
     */
    public function deleteByFilter(Builder $builder): void
    {
        Scout::prepareBuilder($builder, $this);

        $filters = $this->combineFilters($builder->options['filters'] ?? '', $this->filters($builder));

        if (trim($filters) === '') {
            throw new InvalidArgumentException('Algolia filter deletion requires a non-empty filter.');
        }

        $index = $builder->index ?? $builder->model->indexableAs();

        $this->runOperation(
            'delete_by_filter',
            $builder,
            function () use ($filters, $index): void {
                try {
                    /** @var array{taskID: int}|UpdatedAtResponse $response */
                    $response = $this->algolia->deleteBy($index, ['filters' => $filters]);
                } catch (NotFoundException) {
                    // The index is already absent.
                    return;
                }

                /** @var null|array<string, mixed>|GetTaskResponse $task */
                // @phpstan-ignore offsetAccess.notFound (the SDK's array and its ArrayAccess response model both expose taskID)
                $task = $this->algolia->waitForTask($index, $response['taskID']);

                if (($task['status'] ?? null) !== 'published') {
                    throw new ScoutException('Algolia filter deletion did not complete successfully.');
                }
            },
            index: $index,
        );
    }

    /**
     * Create a search index.
     *
     * @throws NotSupportedException
     */
    #[Unsupported('Indexes are created automatically when objects are added.')]
    public function createIndex(string $name, array $options = []): mixed
    {
        throw new NotSupportedException('Algolia indexes are created automatically upon adding objects.');
    }

    /**
     * Delete a search index.
     */
    public function deleteIndex(string $name): mixed
    {
        return $this->algolia->deleteIndex($name);
    }

    /**
     * Delete all search indexes, optionally scoped by name prefix.
     *
     * When $prefix is non-empty, only indexes whose name starts with $prefix
     * are deleted. When $prefix is null (or empty string, which str_starts_with
     * matches against every string), every index in the Algolia application
     * is deleted.
     *
     * @return array<int, mixed> Task/response objects from each deleteIndex call
     */
    public function deleteAllIndexes(?string $prefix = null): array
    {
        $primaries = [];
        $replicas = [];
        $requiredPrimaries = [];
        /** @var list<array{name?: mixed, primary?: string}|FetchedIndex> $indexes */
        $indexes = $this->algolia->listIndices()['items'] ?? [];
        foreach ($indexes as $index) {
            $name = $index['name'] ?? null;
            if (! is_string($name) || ($prefix !== null && ! str_starts_with($name, $prefix))) {
                continue;
            }

            $primary = $index['primary'] ?? null;
            if (is_string($primary) && $primary !== '') {
                $replicas[] = $name;
                $requiredPrimaries[$primary] = $primary;
            } else {
                $primaries[$name] = $name;
            }
        }

        foreach ($requiredPrimaries as $primary) {
            if (! isset($primaries[$primary])) {
                throw new ScoutException("Cannot delete Algolia replicas without their primary index [{$primary}]. Unlink them first.");
            }
        }

        $responses = [];
        foreach ($primaries as $name) {
            /** @var array{taskID: int} $response */
            $response = $this->algolia->deleteIndex($name);
            $responses[$name] = $response;
        }

        // Replicas become independent only once their primary's deletion is published.
        foreach ($requiredPrimaries as $primary) {
            /** @var null|array<string, mixed>|GetTaskResponse $task */
            $task = $this->algolia->waitForTask($primary, $responses[$primary]['taskID']);
            if (($task['status'] ?? null) !== 'published') {
                throw new ScoutException("Could not confirm deletion of Algolia primary index [{$primary}].");
            }
        }

        foreach ($replicas as $name) {
            $responses[$name] = $this->algolia->deleteIndex($name);
        }

        return array_values($responses);
    }

    /**
     * Update the index settings for the given index.
     */
    public function updateIndexSettings(string $name, array $settings = []): void
    {
        $this->algolia->setSettings($name, $settings);
    }

    /**
     * Configure the soft delete filter within the given settings.
     */
    public function configureSoftDeleteFilter(array $settings = []): array
    {
        $settings['attributesForFaceting'][] = 'filterOnly(__soft_deleted)';

        return $settings;
    }

    /**
     * Configure the given attribute as filter-only within the engine's index settings.
     */
    public function configureFilterAttribute(array $settings, string $attribute): array
    {
        $attributes = $settings['attributesForFaceting'] ?? [];

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw new ScoutException(
                "Scout [algolia] setting [attributesForFaceting] must be a list so [{$attribute}] can be configured as filter-only.",
            );
        }

        $settings['attributesForFaceting'] = [
            ...array_values(array_filter(
                $attributes,
                fn (mixed $entry): bool => ! is_string($entry)
                    || $this->unwrapFacetingAttribute($entry) !== $attribute,
            )),
            "filterOnly({$attribute})",
        ];

        return $settings;
    }

    /**
     * Issue a short-lived Algolia secured API key restricted to one filter value and index set.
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
                '[scout.algolia.search_key] must contain a search-only parent key.',
            );
        }

        $writeKey = $this->config['secret'] ?? null;

        if (is_string($writeKey) && $writeKey === $searchKey) {
            throw new ScoutException(
                '[scout.algolia.search_key] must be a search-only parent key and must differ from [scout.algolia.secret].',
            );
        }

        /** @var string $credential */
        $credential = AlgoliaSearchClient::generateSecuredApiKey($searchKey, [
            'filters' => $this->equalityFilter($filterField, $filterValue),
            'restrictIndices' => $indexes,
            'validUntil' => $expiresAt->getTimestamp(),
        ]);

        return new ScopedSearchKey(
            driver: 'algolia',
            credential: $credential,
            expiresAt: $expiresAt->getTimestamp(),
            indexes: $indexes,
            configuration: [
                'application_id' => is_string($this->config['id'] ?? null) ? $this->config['id'] : '',
            ],
        );
    }

    /**
     * Return the innermost Algolia faceting attribute name.
     */
    protected function unwrapFacetingAttribute(string $attribute): string
    {
        $attribute = trim($attribute);

        while (preg_match(
            '/^(?:filterOnly|searchable|afterDistinct)\((.*)\)$/',
            $attribute,
            $matches,
        ) === 1) {
            $attribute = trim($matches[1]);
        }

        return $attribute;
    }

    /**
     * Determine if the given model uses soft deletes.
     */
    protected function usesSoftDelete(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    /**
     * Dynamically call the Algolia client instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->algolia->{$method}(...$parameters);
    }
}
