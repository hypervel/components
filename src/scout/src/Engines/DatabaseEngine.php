<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Scout\Attributes\SearchUsingFullText;
use Hypervel\Scout\Attributes\SearchUsingPrefix;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\PaginatesEloquentModelsUsingDatabase;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\SupportsSemanticSearch;
use Hypervel\Scout\Engines\Concerns\ConstrainsSearchableFields;
use Hypervel\Scout\Engines\Concerns\PaginatesDatabaseVectorSearch;
use Hypervel\Scout\Engines\Concerns\PerformsDatabaseVectorSearch;
use Hypervel\Scout\SearchableSchema;
use Hypervel\Support\Arr;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use RuntimeException;

use function array_diff;
use function array_fill;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function blank;
use function call_user_func;
use function count;
use function filter_var;
use function get_class;
use function implode;
use function in_array;
use function json_encode;
use function ltrim;
use function method_exists;
use function min;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function substr;

/**
 * Database search engine implementation.
 *
 * Searches model tables directly, with vector search available through PostgreSQL's pgvector extension.
 */
class DatabaseEngine extends Engine implements PaginatesEloquentModelsUsingDatabase, SupportsSemanticSearch
{
    use ConstrainsSearchableFields;
    use PaginatesDatabaseVectorSearch;
    use PerformsDatabaseVectorSearch;

    /**
     * The connections known to have the pg_trgm extension, keyed by connection name, database, and search path.
     *
     * Unlike upstream, this is held on the engine, which the manager keeps for the worker lifetime, instead of in a static property.
     *
     * @var array<string, true>
     */
    protected array $trigramExtensionInstalled = [];

    /**
     * Cached searchable attribute columns by model class and attribute class.
     *
     * @var array<class-string<Model>, array<class-string, array<string>>>
     */
    protected array $attributeColumns = [];

    /**
     * Cached full-text attribute options by model class.
     *
     * @var array<class-string<Model>, array<string, mixed>>
     */
    protected array $fullTextOptions = [];

    /**
     * Perform a search against the engine.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return array{results: EloquentCollection<int, covariant TModel>, total: int}
     */
    public function search(Builder $builder): array
    {
        if ($this->shouldPerformHybridSearch($builder)) {
            $models = $this->hybridSearchModels($builder, min($builder->limit ?? 1000, 1000));

            return [
                'results' => $models,
                'total' => $models->count(),
            ];
        }

        $models = $this->searchModels($builder);

        return [
            'results' => $models,
            'total' => $models->count(),
        ];
    }

    /**
     * Perform a paginated search against the engine.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return LengthAwarePaginatorContract<int, TModel>
     */
    public function paginate(Builder $builder, int $perPage, int $page): LengthAwarePaginatorContract
    {
        return $this->paginateUsingDatabase($builder, $perPage, 'page', $page);
    }

    /**
     * Paginate the given search on the engine using database pagination.
     */
    public function paginateUsingDatabase(
        Builder $builder,
        ?int $perPage,
        string $pageName,
        ?int $page
    ): LengthAwarePaginatorContract {
        if ($this->shouldPerformHybridSearch($builder)) {
            return $this->paginateHybridSearch($builder, $perPage, $pageName, $page);
        }

        if ($builder->semanticSearch) {
            return $this->paginateSemanticSearch($builder, $perPage, $pageName, $page);
        }

        return $this->searchWithTrigramFallback(
            $builder,
            fn (Builder $builder, array $columns, ?Closure $onTrigramFallback) => $this->orderSearchQuery($builder, $this->buildSearchQuery($builder, $columns, $onTrigramFallback))
                ->paginate($perPage, ['*'], $pageName, $page),
            fn (LengthAwarePaginatorContract $paginator): bool => $paginator->total() === 0,
        );
    }

    /**
     * Paginate the given search on the engine using simple pagination.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return PaginatorContract<int, TModel>
     */
    public function simplePaginate(Builder $builder, int $perPage, int $page): PaginatorContract
    {
        return $this->simplePaginateUsingDatabase($builder, $perPage, 'page', $page);
    }

    /**
     * Paginate the given search on the engine using simple database pagination.
     */
    public function simplePaginateUsingDatabase(
        Builder $builder,
        ?int $perPage,
        string $pageName,
        ?int $page
    ): PaginatorContract {
        if ($this->shouldPerformHybridSearch($builder)) {
            return $this->simplePaginateHybridSearch($builder, $perPage, $pageName, $page);
        }

        if ($builder->semanticSearch) {
            return $this->simplePaginateSemanticSearch($builder, $perPage, $pageName, $page);
        }

        return $this->searchWithTrigramFallback(
            $builder,
            fn (Builder $builder, array $columns, ?Closure $onTrigramFallback) => $this->orderSearchQuery($builder, $this->buildSearchQuery($builder, $columns, $onTrigramFallback))
                ->simplePaginate($perPage, ['*'], $pageName, $page),
            // Unlike upstream, an empty later page falls back only when the search matched nothing at all, so every page
            // belongs to the same result set; otherwise a page past the last full-text match would return trigram matches.
            // The probe reads the first page, since pagination replaces any offset and limit on the query.
            fn (PaginatorContract $paginator, array $columns): bool => $paginator->isEmpty()
                && ($paginator->currentPage() === 1 || ! $this->buildSearchQuery($builder, $columns)->forPage(1, 1)->exists()),
        );
    }

    /**
     * Get the Eloquent models for the given builder.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return EloquentCollection<int, TModel>
     */
    protected function searchModels(Builder $builder, ?int $page = null, ?int $perPage = null): EloquentCollection
    {
        if ($builder->semanticSearch) {
            return $this->buildSemanticSearchQuery($builder)
                ->when($page !== null && $perPage !== null, function (EloquentBuilder $query) use ($page, $perPage): void {
                    $query->forPage($page, $perPage);
                })
                ->get();
        }

        return $this->searchWithTrigramFallback(
            $builder,
            fn (Builder $builder, array $columns, ?Closure $onTrigramFallback): EloquentCollection => $this->orderSearchQuery($builder, $this->buildSearchQuery($builder, $columns, $onTrigramFallback))
                ->when($page !== null && $perPage !== null, function (EloquentBuilder $query) use ($page, $perPage): void {
                    $query->forPage($page, $perPage);
                })
                ->get(),
            fn (EloquentCollection $models): bool => $models->isEmpty(),
        );
    }

    /**
     * Initialize / build the search query for the given Scout builder.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @param null|array<int, string> $columns
     * @param null|Closure(): void $onTrigramFallback
     * @return EloquentBuilder<TModel>
     */
    protected function buildSearchQuery(Builder $builder, ?array $columns = null, ?Closure $onTrigramFallback = null): EloquentBuilder
    {
        $query = $this->initializeSearchQuery(
            $builder,
            $columns ?? $this->getSearchableColumns($builder),
            $this->getPrefixColumns($builder),
            $this->getFullTextColumns($builder),
            $onTrigramFallback,
        );

        return $this->constrainForSoftDeletes(
            $builder,
            $this->addAdditionalConstraints($builder, $query->take($builder->limit))
        );
    }

    /**
     * Build the initial text search database query for all relevant columns.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @param array<string> $columns
     * @param array<string> $prefixColumns
     * @param array<string> $fullTextColumns
     * @param null|Closure(): void $onTrigramFallback
     * @return EloquentBuilder<TModel>
     */
    protected function initializeSearchQuery(
        Builder $builder,
        array $columns,
        array $prefixColumns = [],
        array $fullTextColumns = [],
        ?Closure $onTrigramFallback = null,
    ): EloquentBuilder {
        return $this->addTextSearchConstraints(
            $this->newSearchQuery($builder),
            $builder,
            $columns,
            $prefixColumns,
            $fullTextColumns,
            onTrigramFallback: $onTrigramFallback,
        );
    }

    /**
     * Create the model query used for a Scout search.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @return EloquentBuilder<TModel>
     */
    protected function newSearchQuery(Builder $builder): EloquentBuilder
    {
        return method_exists($builder->model, 'newScoutQuery')
            ? $builder->model->newScoutQuery($builder)
            : $builder->model->newQuery();
    }

    /**
     * Add text search constraints to the given query.
     *
     * @template TModel of Model
     * @param EloquentBuilder<TModel> $query
     * @param Builder<TModel> $builder
     * @param array<string> $columns
     * @param array<string> $prefixColumns
     * @param array<string> $fullTextColumns
     * @param null|list<string> $trigramColumns
     * @param null|Closure(): void $onTrigramFallback
     * @return EloquentBuilder<TModel>
     */
    protected function addTextSearchConstraints(
        EloquentBuilder $query,
        Builder $builder,
        array $columns,
        array $prefixColumns = [],
        array $fullTextColumns = [],
        ?array $trigramColumns = null,
        ?Closure $onTrigramFallback = null,
    ): EloquentBuilder {
        if (method_exists($builder->model, 'toSearchableEmbedding')) {
            $embeddingColumn = $this->embeddingColumn($builder->model);

            $columns = array_values(array_diff($columns, [$embeddingColumn]));
            $prefixColumns = array_values(array_diff($prefixColumns, [$embeddingColumn]));
            $fullTextColumns = array_values(array_diff($fullTextColumns, [$embeddingColumn]));
        }

        if (blank($builder->query)) {
            return $query;
        }

        $columns = array_values(array_unique($columns));
        $connectionType = $builder->modelConnectionType();

        return $query->where(function (EloquentBuilder $query) use ($connectionType, $builder, $columns, $prefixColumns, $fullTextColumns, $trigramColumns, $onTrigramFallback): void {
            $integerKeyColumns = $this->integerKeyColumns($builder);
            $searchableIntegerKeyColumns = array_values(array_unique(array_filter(
                array_map(
                    $builder->model->qualifyColumn(...),
                    array_filter($columns, fn (string $column): bool => ! $this->isRelationColumn($builder, $column)),
                ),
                fn (string $column): bool => in_array($column, $integerKeyColumns, true)
            )));
            $integerKeyValue = $builder->query;
            $canSearchIntegerKeys = $searchableIntegerKeyColumns !== []
                && preg_match('/^-?[0-9]+\z/', $integerKeyValue) === 1;

            // PostgreSQL and SQLite store signed 64-bit integers; SQLite otherwise coerces oversized
            // strings to REAL on non-rowid columns, while MySQL/MariaDB allow BIGINT UNSIGNED keys.
            if ($canSearchIntegerKeys && in_array($connectionType, ['pgsql', 'sqlite'], true)) {
                $negative = str_starts_with($integerKeyValue, '-');
                $digits = ltrim($negative ? substr($integerKeyValue, 1) : $integerKeyValue, '0') ?: '0';
                $integerKeyValue = $negative && $digits !== '0' ? '-' . $digits : $digits;
                $canSearchIntegerKeys = filter_var($integerKeyValue, FILTER_VALIDATE_INT) !== false;
            }

            if ($canSearchIntegerKeys) {
                foreach ($searchableIntegerKeyColumns as $keyColumn) {
                    $keyColumn = $query->qualifyColumn($keyColumn);

                    if ($connectionType === 'pgsql') {
                        // Cast to bigint so values outside smallint/integer ranges evaluate to false instead of throwing 22003.
                        $query->orWhereRaw("{$this->wrapColumn($builder, $keyColumn)} = ?::bigint", [$integerKeyValue]);
                    } else {
                        $query->orWhere($keyColumn, $integerKeyValue);
                    }
                }
            }

            $likeOperator = $connectionType === 'pgsql' ? 'ilike' : 'like';
            $groupedRelations = [];

            foreach ($columns as $column) {
                if ($this->isRelationColumn($builder, $column)) {
                    $relation = Str::beforeLast(Str::before($column, '->'), '.');
                    $relatedColumn = Str::after($column, $relation . '.');
                    $groupedRelations[$relation]['columns'][] = $relatedColumn;

                    if (in_array($column, $prefixColumns, true)) {
                        $groupedRelations[$relation]['prefixColumns'][] = $relatedColumn;
                    }

                    continue;
                }

                if (in_array($column, $fullTextColumns, true)) {
                    continue;
                }

                $qualifiedColumn = $builder->model->qualifyColumn($column);

                // Unlike upstream, integer keys are never matched with LIKE, since PostgreSQL has no LIKE operator for integer columns.
                if (in_array($qualifiedColumn, $integerKeyColumns, true)) {
                    continue;
                }

                $pattern = in_array($column, $prefixColumns, true)
                    ? $builder->query . '%'
                    : '%' . $builder->query . '%';

                $query->orWhere(
                    $query->qualifyColumn($column),
                    $likeOperator,
                    $pattern
                );
            }

            foreach ($groupedRelations as $relation => $group) {
                $query->orWhereHas($relation, function (EloquentBuilder $query) use ($builder, $group, $onTrigramFallback): void {
                    $this->addRelatedTextSearchConstraints($query, $builder, $group['columns'], $group['prefixColumns'] ?? [], $onTrigramFallback);
                });
            }

            $fullTextColumns = $query->qualifyColumns($fullTextColumns);

            if ($this->searchesStoredVectors($builder)) {
                foreach ($fullTextColumns as $column) {
                    $query->orWhereRaw(
                        "{$this->wrapColumn($builder, $column)} @@ {$this->tsQueryExpression($builder)}",
                        $this->tsQueryBindings($builder)
                    );
                }
            } elseif (count($fullTextColumns) > 0 && $connectionType === 'pgsql') {
                // Unlike upstream, each vector of a multi-column search is coalesced, so a null column doesn't hide the
                // row; this matches the multi-column full-text index expression the schema grammar creates.
                $vectors = collect($fullTextColumns)
                    ->map(fn (string $column): string => count($fullTextColumns) > 1
                        ? "coalesce({$this->tsVectorExpression($builder, $column)}, ''::tsvector)"
                        : $this->tsVectorExpression($builder, $column))
                    ->implode(' || ');

                $query->orWhereRaw("({$vectors}) @@ {$this->tsQueryExpression($builder)}", $this->tsQueryBindings($builder));
            } elseif (count($fullTextColumns) > 0) {
                $query->orWhereFullText(
                    $fullTextColumns,
                    $builder->query,
                    $this->getFullTextOptions($builder)
                );
            }

            $resolvedTrigrams = $trigramColumns ?? $this->configuredTrigramColumns($builder);

            if ($resolvedTrigrams !== [] && $connectionType === 'pgsql') {
                $options = $this->getFullTextOptions($builder);
                $this->ensureValidFullTextOptions($options);
                $this->ensureTrigramExtensionIsInstalled($builder);

                if (($options['trigram_mode'] ?? 'fallback') === 'blend') {
                    foreach ($resolvedTrigrams as $column) {
                        $query->orWhereRaw("{$this->wrapColumn($builder, $query->qualifyColumn($column))} % ?", [$builder->query]);
                    }
                } elseif ($onTrigramFallback !== null) {
                    $onTrigramFallback();
                }
            }

            // A non-blank search that generates no predicates must not leave an empty group that matches every row.
            if ($query->getQuery()->wheres === []) {
                $query->whereRaw('1 = 0');
            }
        });
    }

    /**
     * Run the given search, retrying with trigram matching when it finds nothing.
     *
     * @template TModel of Model
     * @template TResult
     *
     * @param Builder<TModel> $builder
     * @param Closure(Builder<TModel>, array<int, string>, null|Closure(): void): TResult $search
     * @param Closure(TResult, array<int, string>): bool $isEmpty
     * @return TResult
     */
    protected function searchWithTrigramFallback(Builder $builder, Closure $search, Closure $isEmpty): mixed
    {
        if ($builder->modelConnectionType() === 'pgsql') {
            $this->ensureValidFullTextOptions($this->getFullTextOptions($builder));
        }

        $columns = $this->getSearchableColumns($builder);
        $needsTrigramFallback = false;

        $results = $search($builder, $columns, static function () use (&$needsTrigramFallback): void {
            $needsTrigramFallback = true;
        });

        if (! $needsTrigramFallback || ! $isEmpty($results, $columns)) {
            return $results;
        }

        return $search((clone $builder)->options(array_merge($builder->options, ['trigram_mode' => 'blend'])), $columns, null);
    }

    /**
     * Get the non-relation trigram columns configured for the given search.
     *
     * @param Builder<*> $builder
     * @return list<string>
     */
    protected function configuredTrigramColumns(Builder $builder): array
    {
        if (blank($builder->query) || $builder->modelConnectionType() !== 'pgsql') {
            return [];
        }

        $trigram = $this->getFullTextOptions($builder)['trigram'] ?? [];

        if (empty($trigram)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            Arr::wrap($trigram),
            fn (string $column): bool => ! $this->isRelationColumn($builder, $column),
        )));
    }

    /**
     * Get the columns that should be matched using trigram similarity for the current search.
     *
     * @param Builder<*> $builder
     * @return list<string>
     */
    protected function getTrigramColumns(Builder $builder): array
    {
        if (($this->getFullTextOptions($builder)['trigram_mode'] ?? 'fallback') !== 'blend') {
            return [];
        }

        $columns = $this->configuredTrigramColumns($builder);

        if ($columns !== []) {
            $this->ensureTrigramExtensionIsInstalled($builder);
        }

        return $columns;
    }

    /**
     * Ensure the pg_trgm functions are reachable on the model's connection search path.
     *
     * @param Builder<*> $builder
     * @throws RuntimeException
     */
    protected function ensureTrigramExtensionIsInstalled(Builder $builder): void
    {
        $connection = $builder->model->getConnection();

        $key = implode('|', [
            $connection->getName(),
            $connection->getDatabaseName(),
            json_encode($connection->getConfig('search_path') ?? $connection->getConfig('schema'), JSON_THROW_ON_ERROR),
        ]);

        if (isset($this->trigramExtensionInstalled[$key])) {
            return;
        }

        if (! $connection->selectOne("select to_regprocedure('similarity(text,text)') is not null as installed")->installed) {
            throw new RuntimeException("Scout trigram search requires the pg_trgm extension on the [{$connection->getName()}] connection's search path.");
        }

        $this->trigramExtensionInstalled[$key] = true;
    }

    /**
     * Determine if the full-text columns are stored tsvector columns (Postgres only).
     *
     * @param Builder<*> $builder
     */
    protected function searchesStoredVectors(Builder $builder): bool
    {
        return ! empty($this->getFullTextOptions($builder)['vector']) && $builder->modelConnectionType() === 'pgsql';
    }

    /**
     * Get the tsvector SQL expression for the given full-text column.
     *
     * @param Builder<*> $builder
     */
    protected function tsVectorExpression(Builder $builder, string $column): string
    {
        if ($this->searchesStoredVectors($builder)) {
            return $this->wrapColumn($builder, $column);
        }

        $language = $this->getFullTextOptions($builder)['language'] ?? 'english';

        SearchableSchema::ensureValidLanguage($language);

        return "to_tsvector('{$language}', {$this->wrapColumn($builder, $column)})";
    }

    /**
     * Get the tsquery SQL expression for the search.
     *
     * @param Builder<*> $builder
     */
    protected function tsQueryExpression(Builder $builder): string
    {
        $function = match ($this->getFullTextOptions($builder)['mode'] ?? null) {
            'phrase' => 'phraseto_tsquery',
            'websearch' => 'websearch_to_tsquery',
            'raw' => 'to_tsquery',
            default => 'plainto_tsquery',
        };

        return "{$function}(?::regconfig, ?)";
    }

    /**
     * Get the bindings for the tsquery SQL expression.
     *
     * @param Builder<*> $builder
     * @return array{string, string}
     */
    protected function tsQueryBindings(Builder $builder): array
    {
        return [$this->getFullTextOptions($builder)['language'] ?? 'english', $builder->query];
    }

    /**
     * Qualify and wrap the given column for use in raw SQL.
     *
     * @param Builder<*> $builder
     */
    protected function wrapColumn(Builder $builder, string $column): string
    {
        return $builder->model->getConnection()->getQueryGrammar()->wrap($builder->model->qualifyColumn($column));
    }

    /**
     * Add the ordering clauses to the search query.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @param EloquentBuilder<TModel> $query
     * @return EloquentBuilder<TModel>
     */
    protected function orderSearchQuery(Builder $builder, EloquentBuilder $query): EloquentBuilder
    {
        return $query->when(count($builder->orders) > 0, function (EloquentBuilder $query) use ($builder): void {
            foreach ($builder->orders as $order) {
                $query->orderBy($order['column'], $order['direction']);
            }
        })->when(count($this->getFullTextColumns($builder)) === 0, function (EloquentBuilder $query) use ($builder): void {
            $query->orderBy($query->qualifyColumn($builder->model->getScoutKeyName()), 'desc');
        })->when($this->shouldOrderByRelevance($builder), function (EloquentBuilder $query) use ($builder): void {
            $this->orderByRelevance($builder, $query);

            $query->orderBy(
                $query->qualifyColumn($builder->model->hasPrimaryKey() ? $builder->model->getKeyName() : $builder->model->getScoutKeyName()),
                'desc'
            );
        });
    }

    /**
     * Determine if the query should be ordered by relevance.
     *
     * @param Builder<*> $builder
     */
    protected function shouldOrderByRelevance(Builder $builder): bool
    {
        // MySQL orders by relevance by default, so we will only order by relevance on
        // Postgres with no developer-defined orders.
        return $builder->modelConnectionType() === 'pgsql'
            && count($this->getFullTextColumns($builder)) > 0
            && empty($builder->orders);
    }

    /**
     * Add an "order by" clause that orders by relevance (Postgres only).
     *
     * @template TModel of Model
     *
     * @param Builder<*> $builder
     * @param EloquentBuilder<TModel> $query
     * @return EloquentBuilder<TModel>
     */
    protected function orderByRelevance(Builder $builder, EloquentBuilder $query): EloquentBuilder
    {
        $options = $this->getFullTextOptions($builder);

        $rank = match ($options['rank'] ?? null) {
            'ts_rank_cd' => 'ts_rank_cd',
            default => 'ts_rank',
        };

        $vectors = collect($query->qualifyColumns($this->getFullTextColumns($builder)))
            ->map(fn (string $column): string => "coalesce({$this->tsVectorExpression($builder, $column)}, ''::tsvector)")
            ->implode(' || ');

        $score = "{$rank}({$vectors}, {$this->tsQueryExpression($builder)})";
        $bindings = $this->tsQueryBindings($builder);

        $trigramColumns = $this->getTrigramColumns($builder);

        if ($trigramColumns === []) {
            return $query->orderByRaw("{$score} desc", $bindings);
        }

        $similarity = collect($query->qualifyColumns($trigramColumns))
            ->map(fn (string $column): string => "similarity({$this->wrapColumn($builder, $column)}, ?)")
            ->implode(', ');

        $score = "{$score} + (coalesce(greatest({$similarity}), 0) * 0.25)";

        $bindings = array_merge($bindings, array_fill(0, count($trigramColumns), $builder->query));

        return $query->orderByRaw("{$score} desc", $bindings);
    }

    /**
     * Add additional, developer defined constraints to the search query.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @param EloquentBuilder<TModel> $query
     * @return EloquentBuilder<TModel>
     */
    protected function addAdditionalConstraints(Builder $builder, EloquentBuilder $query): EloquentBuilder
    {
        return $query
            ->when($builder->callback !== null, function (EloquentBuilder $query) use ($builder): void {
                call_user_func($builder->callback, $query, $builder, $builder->query);
            })
            ->when($builder->callback === null, function (EloquentBuilder $query) use ($builder): void {
                $this->applySearchableFieldConstraints($query, $builder);
            })
            ->when($builder->queryCallback !== null, function (EloquentBuilder $query) use ($builder): void {
                call_user_func($builder->queryCallback, $query);
            });
    }

    /**
     * Ensure that soft delete constraints are properly applied to the query.
     *
     * @template TModel of Model
     * @param Builder<TModel> $builder
     * @param EloquentBuilder<TModel> $query
     * @return EloquentBuilder<TModel>
     */
    protected function constrainForSoftDeletes(Builder $builder, EloquentBuilder $query): EloquentBuilder
    {
        $softDeleteWhere = collect($builder->wheres)->firstWhere('field', '__soft_deleted');

        if ($softDeleteWhere !== null && $softDeleteWhere['value'] === 0) {
            /* @phpstan-ignore method.notFound (SoftDeletes adds this method via global scope) */
            return $query->withoutTrashed();
        }

        if ($softDeleteWhere !== null && $softDeleteWhere['value'] === 1) {
            /* @phpstan-ignore method.notFound (SoftDeletes adds this method via global scope) */
            return $query->onlyTrashed();
        }

        $usesSoftDeletes = in_array(
            SoftDeletes::class,
            class_uses_recursive(get_class($builder->model)),
            true
        );

        if ($usesSoftDeletes && config()->boolean('scout.soft_delete')) {
            /* @phpstan-ignore method.notFound (SoftDeletes adds this method via global scope) */
            return $query->withTrashed();
        }

        return $query;
    }

    /**
     * Add the search constraints for fields on a related model, such as "author.name", using the related model's search strategies.
     *
     * @template TModel of Model
     * @param EloquentBuilder<TModel> $query
     * @param Builder<*> $builder
     * @param list<string> $columns
     * @param list<string> $prefixColumns
     * @param null|Closure(): void $onTrigramFallback
     * @return EloquentBuilder<TModel>
     */
    protected function addRelatedTextSearchConstraints(
        EloquentBuilder $query,
        Builder $builder,
        array $columns,
        array $prefixColumns,
        ?Closure $onTrigramFallback = null,
    ): EloquentBuilder {
        $related = new Builder($query->getModel(), $builder->query);

        $related->options(Arr::only($builder->options, ['trigram_mode']));

        $relatedTrigramColumns = array_values(array_intersect($this->configuredTrigramColumns($related), $columns));

        $relatedPrefixColumns = array_values(array_unique(array_merge(
            $prefixColumns,
            array_values(array_intersect($this->getPrefixColumns($related), $columns)),
        )));

        $relatedFullTextColumns = $this->getFullTextColumns($related);
        $matchedFullTextColumns = array_values(array_intersect($relatedFullTextColumns, $columns));

        // MySQL and MariaDB natural-language MATCH() requires the complete FULLTEXT index column list.
        if ($matchedFullTextColumns !== []
            && in_array($related->modelConnectionType(), ['mysql', 'mariadb'], true)
            && count($matchedFullTextColumns) !== count($relatedFullTextColumns)
        ) {
            $matchedFullTextColumns = [];
        }

        return $this->addTextSearchConstraints(
            $query,
            $related,
            $columns,
            $relatedPrefixColumns,
            $matchedFullTextColumns,
            $relatedTrigramColumns,
            $onTrigramFallback,
        );
    }

    /**
     * Get the columns to search: the model's searchable fields, or the keys of its searchable array.
     *
     * @param Builder<*> $builder
     * @return array<int, string>
     */
    protected function getSearchableColumns(Builder $builder): array
    {
        $fields = method_exists($builder->model, 'searchableFields') ? $builder->model->searchableFields() : null;

        return $fields ?? array_keys($builder->model->toSearchableArray());
    }

    /**
     * Determine if the column is on a related model, such as "author.name", rather than a qualified column.
     *
     * @param Builder<*> $builder
     */
    protected function isRelationColumn(Builder $builder, string $column): bool
    {
        $path = Str::before($column, '->');

        return str_contains($path, '.') && $builder->model->isRelation(Str::before($path, '.'));
    }

    /**
     * Get the full-text columns for the query.
     *
     * @param Builder<*> $builder
     * @return array<string>
     */
    protected function getFullTextColumns(Builder $builder): array
    {
        return array_values(array_filter(
            $this->getAttributeColumns($builder, SearchUsingFullText::class),
            fn (string $column): bool => ! $this->isRelationColumn($builder, $column),
        ));
    }

    /**
     * Get the prefix search columns for the query.
     *
     * @param Builder<*> $builder
     * @return array<string>
     */
    protected function getPrefixColumns(Builder $builder): array
    {
        return $this->getAttributeColumns($builder, SearchUsingPrefix::class);
    }

    /**
     * Get the columns marked with a given attribute.
     *
     * @param Builder<*> $builder
     * @param class-string<SearchUsingFullText|SearchUsingPrefix> $attributeClass
     * @return array<string>
     */
    protected function getAttributeColumns(Builder $builder, string $attributeClass): array
    {
        $modelClass = $builder->model::class;

        if (array_key_exists($attributeClass, $this->attributeColumns[$modelClass] ?? [])) {
            return $this->attributeColumns[$modelClass][$attributeClass];
        }

        $columns = [];

        foreach ($this->getSearchAttributes($builder, $attributeClass) as $attribute) {
            $columns = array_merge($columns, $attribute->columns);
        }

        $aliases = method_exists($builder->model, 'searchableFieldAliases') ? $builder->model->searchableFieldAliases() : [];

        $columns = array_map(fn (string $column): string => $aliases[$column] ?? $column, $columns);

        $integerKeyColumns = $this->integerKeyColumns($builder);

        if ($integerKeyColumns !== []) {
            // Unlike upstream, integer keys are excluded from prefix/full-text attributes (see addTextSearchConstraints).
            $columns = array_values(array_filter(
                $columns,
                fn (string $column): bool => $this->isRelationColumn($builder, $column)
                    || ! in_array($builder->model->qualifyColumn($column), $integerKeyColumns, true)
            ));
        }

        return $this->attributeColumns[$modelClass][$attributeClass] = array_values(array_unique($columns));
    }

    /**
     * Get the given attribute from the model's "toSearchableArray" method, falling back to the model class or its nearest parent.
     *
     * @template TAttribute of object
     *
     * @param Builder<*> $builder
     * @param class-string<TAttribute> $attributeClass
     * @return array<int, TAttribute>
     */
    protected function getSearchAttributes(Builder $builder, string $attributeClass): array
    {
        /** @var Model $model */
        $model = $builder->model;

        $attributes = method_exists($model, 'toSearchableArray')
            ? ClassMetadataCache::reflectMethod($model, 'toSearchableArray')->getAttributes($attributeClass)
            : [];

        if ($attributes !== []) {
            return array_map(fn ($attribute): object => $attribute->newInstance(), $attributes);
        }

        $attribute = method_exists($model, 'resolveSearchAttribute')
            ? $model->resolveSearchAttribute($attributeClass)
            : ClassMetadataCache::getAttribute($model::class, $attributeClass)?->instance;

        return $attribute !== null ? [$attribute] : [];
    }

    /**
     * Get the qualified integer key columns that must use exact matching instead of text predicates.
     *
     * @param Builder<*> $builder
     * @return array<int, string>
     */
    protected function integerKeyColumns(Builder $builder): array
    {
        /** @var Model $model */
        $model = $builder->model;

        $columns = [];

        if ($model->hasPrimaryKey() && in_array($model->getKeyType(), ['int', 'integer'], true)) {
            $columns[] = $model->qualifyColumn($model->getKeyName());
        }

        // Related models queried through SearchUsing do not have to use the Searchable trait.
        if (method_exists($model, 'getScoutKeyType')
            && method_exists($model, 'getScoutKeyName')
            && in_array($model->getScoutKeyType(), ['int', 'integer'], true)
        ) {
            $scoutKey = $model->qualifyColumn($model->getScoutKeyName());

            if (! in_array($scoutKey, $columns, true)) {
                $columns[] = $scoutKey;
            }
        }

        return $columns;
    }

    /**
     * Get the full-text search options for the query.
     *
     * @param Builder<*> $builder
     * @return array<string, mixed>
     */
    protected function getFullTextOptions(Builder $builder): array
    {
        $modelClass = $builder->model::class;

        if (! array_key_exists($modelClass, $this->fullTextOptions)) {
            $options = [];

            foreach ($this->getSearchAttributes($builder, SearchUsingFullText::class) as $attribute) {
                $options = array_merge($options, $attribute->options);
            }

            if (! empty($options['trigram'])) {
                $options['trigram'] = $this->resolveTrigramAliases($builder, $options['trigram']);
            }

            $this->fullTextOptions[$modelClass] = $options;
        }

        if ($builder->options === []) {
            return $this->fullTextOptions[$modelClass];
        }

        $overrides = Arr::only($builder->options, ['mode', 'language', 'trigram', 'trigram_mode', 'rank', 'expanded']);

        if (! empty($overrides['trigram'])) {
            $overrides['trigram'] = $this->resolveTrigramAliases($builder, $overrides['trigram']);
        }

        return array_merge($this->fullTextOptions[$modelClass], $overrides);
    }

    /**
     * Translate any aliased field names in a trigram option list to their underlying columns.
     *
     * @param Builder<*> $builder
     * @return array<int, string>
     */
    protected function resolveTrigramAliases(Builder $builder, mixed $trigram): array
    {
        $columns = Arr::wrap($trigram);
        $aliases = method_exists($builder->model, 'searchableFieldAliases')
            ? $builder->model->searchableFieldAliases()
            : [];

        if ($aliases === []) {
            return $columns;
        }

        return array_values(array_unique(array_map(
            fn (string $column): string => $aliases[$column] ?? $column,
            $columns,
        )));
    }

    /**
     * Ensure the given PostgreSQL full-text options are supported.
     *
     * @param array<string, mixed> $options
     *
     * @throws InvalidArgumentException
     */
    protected function ensureValidFullTextOptions(array $options): void
    {
        if (isset($options['rank']) && ! in_array($options['rank'], ['ts_rank', 'ts_rank_cd'], true)) {
            throw new InvalidArgumentException('Invalid full-text search option: [rank] must be one of [ts_rank, ts_rank_cd].');
        }

        if (isset($options['trigram_mode']) && ! in_array($options['trigram_mode'], ['fallback', 'blend'], true)) {
            throw new InvalidArgumentException('Invalid full-text search option: [trigram_mode] must be one of [fallback, blend].');
        }
    }

    /**
     * Pluck and return the primary keys of the given results.
     */
    public function mapIds(mixed $results): Collection
    {
        /** @var EloquentCollection<int, Model&SearchableInterface> $collection */
        $collection = $results['results'];

        if ($collection->isEmpty()) {
            return collect();
        }

        /** @var Model&SearchableInterface $first */
        $first = $collection->first();

        // Unlike upstream's modelKeys(), pluck the Scout key to match the other engines and support keyless models.
        return $collection->pluck($first->getScoutKeyName());
    }

    /**
     * Map the given results to instances of the given model.
     */
    public function map(Builder $builder, mixed $results, Model $model): EloquentCollection
    {
        return $results['results'];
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
        /** @var EloquentCollection<int, TModel> $collection */
        $collection = $results['results'];

        return new LazyCollection($collection->all());
    }

    /**
     * Get the total count from a raw result returned by the engine.
     */
    public function getTotalCount(mixed $results): int
    {
        return (int) $results['total'];
    }

    /**
     * Update the given models in the search index.
     *
     * @param EloquentCollection<int, Model> $models
     */
    public function update(EloquentCollection $models): void
    {
        $this->updateSearchableEmbeddings($models);
    }

    /**
     * Limit vector import concurrency to the imported models' connection pool.
     */
    public function importConcurrency(Model $model, int $configured): int
    {
        if (! method_exists($model, 'toSearchableEmbedding') || ! $this->supportsVectorSearch($model)) {
            return $configured;
        }

        $name = $model->getConnection()->getName();
        $pool = $name === null ? null : Container::getInstance()->make(PoolManager::class)->existing($name);

        // The chunk reader retains one slot while admitting child imports.
        return $pool === null ? $configured : min($configured, $pool->getOptions()->maxConnections - 1);
    }

    /**
     * Observe embedding updates while bypassing no-op database indexing.
     *
     * @param EloquentCollection<int, Model> $models
     */
    public function runUpdate(EloquentCollection $models): void
    {
        $model = $models->first();

        if ($model !== null
            && method_exists($model, 'toSearchableEmbedding')
            && $this->supportsVectorSearch($model)) {
            parent::runUpdate($models);

            return;
        }

        $this->update($models);
    }

    /**
     * Remove the given models from the search index.
     *
     * The database engine doesn't need to remove from an external index.
     *
     * @param EloquentCollection<int, Model> $models
     */
    public function delete(EloquentCollection $models): void
    {
        // No-op: The database is the index.
    }

    /**
     * Delete the given models without observing an external index operation.
     *
     * @param EloquentCollection<int, Model> $models
     */
    public function runDelete(EloquentCollection $models): void
    {
        $this->delete($models);
    }

    /**
     * Flush all of the model's records from the engine.
     */
    public function flush(Model $model): void
    {
        // No-op: The database is the index.
    }

    /**
     * Flush the given model without observing an external index operation.
     */
    public function runFlush(Model $model): void
    {
        $this->flush($model);
    }

    /**
     * Create a search index.
     */
    public function createIndex(string $name, array $options = []): mixed
    {
        // No-op: The database table is the index.
        return null;
    }

    /**
     * Delete a search index.
     */
    public function deleteIndex(string $name): mixed
    {
        // No-op: The database table is the index.
        return null;
    }
}
