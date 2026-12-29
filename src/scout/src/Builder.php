<?php

declare(strict_types=1);

namespace Hypervel\Scout;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Scout\Contracts\PaginatesEloquentModels;
use Hypervel\Scout\Contracts\PaginatesEloquentModelsUsingDatabase;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\SupportsSemanticSearch;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Exceptions\NotSupportedException;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\Tappable;
use InvalidArgumentException;

use function call_user_func;
use function func_num_args;
use function in_array;
use function is_array;
use function is_finite;
use function max;
use function strtolower;
use function trim;

/**
 * Fluent search query builder for searchable models.
 *
 * @template TModel of Model
 */
class Builder
{
    use Conditionable;
    use Macroable;
    use Tappable;

    /**
     * The model instance.
     *
     * @var SearchableInterface&TModel
     */
    public Model $model;

    /**
     * The query expression.
     */
    public string $query;

    /**
     * Optional callback before search execution.
     */
    public ?Closure $callback;

    /**
     * Optional callback before model query execution.
     */
    public ?Closure $queryCallback = null;

    /**
     * Optional callback after raw search.
     */
    public ?Closure $afterRawSearchCallback = null;

    /**
     * The custom index specified for the search.
     */
    public ?string $index = null;

    /**
     * The "where" constraints added to the query.
     *
     * @var array<int, array{field: string, operator: string, value: mixed}>
     */
    public array $wheres = [];

    /**
     * The "where in" constraints added to the query.
     *
     * @var list<array{field: string, values: array<mixed>}>
     */
    public array $whereIns = [];

    /**
     * The "where not in" constraints added to the query.
     *
     * @var list<array{field: string, values: array<mixed>}>
     */
    public array $whereNotIns = [];

    /**
     * The "limit" that should be applied to the search.
     */
    public ?int $limit = null;

    /**
     * The "order" that should be applied to the search.
     *
     * @var array<array{column: string, direction: 'asc'|'desc'}>
     */
    public array $orders = [];

    /**
     * Indicates that the query should use semantic search.
     */
    public bool $semanticSearch = false;

    /**
     * The minimum similarity for semantic search results.
     */
    public float|int|null $minimumSimilarity = null;

    /**
     * The hybrid search ranking weights.
     *
     * @var null|array{text_weight: float|int, semantic_weight: float|int}
     */
    public ?array $hybridSearch = null;

    /**
     * Extra options that should be applied to the search.
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * Indicates that terminal compilation should use only explicit Builder filters and framework policy.
     *
     * @internal
     */
    public bool $explicitFiltersOnly = false;

    /**
     * Create a new search builder instance.
     *
     * @param TModel $model
     */
    public function __construct(
        Model $model,
        ?string $query,
        ?Closure $callback = null,
        bool $softDelete = false
    ) {
        /** @var SearchableInterface&TModel $model */
        $this->model = $model;
        $this->query = $query ?? '';
        $this->callback = $callback;

        if ($softDelete) {
            $this->wheres[] = [
                'field' => '__soft_deleted',
                'operator' => '=',
                'value' => 0,
            ];
        }
    }

    /**
     * Specify a custom index for search or filtered deletion.
     *
     * @return $this
     */
    public function within(string $index): static
    {
        $this->index = $index;

        return $this;
    }

    /**
     * Add a constraint to the search query.
     *
     * @return $this
     */
    public function where(string $field, mixed $operator, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        } elseif (! in_array($operator, ['=', '!=', '<', '<=', '>', '>='], true)) {
            throw new InvalidArgumentException('Scout filter operator must be =, !=, <, <=, > or >=.');
        } elseif ($value === null && $operator !== '=' && $operator !== '!=') {
            throw new InvalidArgumentException('Only = and != can compare a Scout field with null.');
        }

        if (is_array($value)) {
            throw new InvalidArgumentException('Use whereIn() for a list of values or options() for an engine expression.');
        }

        $this->wheres[] = [
            'field' => $field,
            'operator' => $operator,
            'value' => $value,
        ];

        return $this;
    }

    /**
     * Add a "where in" constraint to the search query.
     *
     * @param array<mixed>|Arrayable $values
     * @return $this
     */
    public function whereIn(string $field, array|Arrayable $values): static
    {
        $this->whereIns[] = ['field' => $field, 'values' => $this->normalizeFilterValues($values)];

        return $this;
    }

    /**
     * Add a "where not in" constraint to the search query.
     *
     * @param array<mixed>|Arrayable $values
     * @return $this
     */
    public function whereNotIn(string $field, array|Arrayable $values): static
    {
        $this->whereNotIns[] = ['field' => $field, 'values' => $this->normalizeFilterValues($values)];

        return $this;
    }

    /**
     * @param array<mixed>|Arrayable $values
     * @return array<mixed>
     */
    private function normalizeFilterValues(array|Arrayable $values): array
    {
        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        if (in_array(null, $values, true)) {
            throw new InvalidArgumentException('Scout whereIn() and whereNotIn() lists cannot contain null.');
        }

        return $values;
    }

    /**
     * Include soft deleted records in the results.
     *
     * @return $this
     */
    public function withTrashed(): static
    {
        $this->wheres = collect($this->wheres)
            ->where('field', '!==', '__soft_deleted')
            ->values()
            ->all();

        return $this;
    }

    /**
     * Include only soft deleted records in the results.
     *
     * @return $this
     */
    public function onlyTrashed(): static
    {
        return tap($this->withTrashed(), function () {
            $this->wheres[] = [
                'field' => '__soft_deleted',
                'operator' => '=',
                'value' => 1,
            ];
        });
    }

    /**
     * Set the "limit" for the search query.
     *
     * @return $this
     */
    public function take(int $limit): static
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('Scout search limits must be zero or greater.');
        }

        $this->limit = $limit;

        return $this;
    }

    /**
     * Add an "order" for the search query.
     *
     * @return $this
     */
    public function orderBy(string $column, string $direction = 'asc'): static
    {
        $direction = strtolower($direction);

        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new InvalidArgumentException('Order direction must be "asc" or "desc".');
        }

        $this->orders[] = [
            'column' => $column,
            'direction' => $direction,
        ];

        return $this;
    }

    /**
     * Add a descending "order by" clause to the search query.
     *
     * @return $this
     */
    public function orderByDesc(string $column): static
    {
        return $this->orderBy($column, 'desc');
    }

    /**
     * Add an "order by" clause for a timestamp to the query (descending).
     *
     * @return $this
     */
    public function latest(?string $column = null): static
    {
        $column ??= $this->model->getCreatedAtColumn() ?? 'created_at';

        return $this->orderBy($column, 'desc');
    }

    /**
     * Add an "order by" clause for a timestamp to the query (ascending).
     *
     * @return $this
     */
    public function oldest(?string $column = null): static
    {
        $column ??= $this->model->getCreatedAtColumn() ?? 'created_at';

        return $this->orderBy($column, 'asc');
    }

    /**
     * Perform a semantic search for the query expression.
     *
     * @return $this
     */
    public function semantic(float|int|null $minSimilarity = null): static
    {
        if (trim($this->query) === '') {
            throw new ScoutException('Semantic searches require a non-empty query.');
        }

        $this->validateMinimumSimilarity($minSimilarity);

        $this->semanticSearch = true;
        $this->minimumSimilarity = $minSimilarity;
        $this->hybridSearch = null;

        return $this;
    }

    /**
     * Perform a hybrid full-text and semantic search for the query expression.
     *
     * @return $this
     */
    public function hybrid(
        float|int $textWeight = 1,
        float|int $semanticWeight = 1,
        float|int|null $minSimilarity = null
    ): static {
        if (trim($this->query) === '') {
            throw new ScoutException('Hybrid searches require a non-empty query.');
        }

        if (! is_finite($textWeight) || ! is_finite($semanticWeight) || $textWeight <= 0 || $semanticWeight <= 0) {
            throw new ScoutException('Hybrid search weights must be finite positive numbers.');
        }

        $this->validateMinimumSimilarity($minSimilarity);

        $this->semanticSearch = false;
        $this->minimumSimilarity = $minSimilarity;

        $this->hybridSearch = [
            'text_weight' => $textWeight,
            'semantic_weight' => $semanticWeight,
        ];

        return $this;
    }

    private function validateMinimumSimilarity(float|int|null $similarity): void
    {
        if ($similarity !== null && (! is_finite($similarity) || $similarity < 0 || $similarity > 1)) {
            throw new ScoutException('The minimum similarity must be between 0 and 1.');
        }
    }

    /**
     * Set extra options for the search query.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function options(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * Set the callback that should have an opportunity to modify the database query.
     *
     * @return $this
     */
    public function query(callable $callback): static
    {
        $this->queryCallback = $callback(...);

        return $this;
    }

    /**
     * Get the raw results of the search.
     */
    public function raw(): mixed
    {
        return $this->preparedEngine()->runSearch($this);
    }

    /**
     * Set the callback that should have an opportunity to inspect and modify
     * the raw result returned by the search engine.
     *
     * @return $this
     */
    public function withRawResults(callable $callback): static
    {
        $this->afterRawSearchCallback = $callback(...);

        return $this;
    }

    /**
     * Get the keys of search results.
     *
     * @return Collection<int, int|string>
     */
    public function keys(): Collection
    {
        return $this->preparedEngine()->keys($this);
    }

    /**
     * Get the first result from the search.
     *
     * @return null|TModel
     */
    public function first(): ?Model
    {
        return $this->get()->first();
    }

    /**
     * Get the results of the search.
     *
     * @return EloquentCollection<int, TModel>
     */
    public function get(): EloquentCollection
    {
        return $this->preparedEngine()->get($this);
    }

    /**
     * Get the results of the search as a lazy collection.
     *
     * @return LazyCollection<int, TModel>
     */
    public function cursor(): LazyCollection
    {
        return $this->preparedEngine()->cursor($this);
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @return PaginatorContract<int, TModel>
     */
    public function simplePaginate(
        ?int $perPage = null,
        string $pageName = 'page',
        ?int $page = null
    ): PaginatorContract {
        $perPage = $this->resolvePerPage($perPage);
        $engine = $this->preparedEngine();
        $page = max(1, $page ?? Paginator::resolveCurrentPage($pageName));

        if ($engine instanceof PaginatesEloquentModels) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->simplePaginate($this, $perPage, $page),
            )->appends('query', $this->query);
        }

        if ($engine instanceof PaginatesEloquentModelsUsingDatabase) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->simplePaginateUsingDatabase($this, $perPage, $pageName, $page),
            )->appends('query', $this->query);
        }

        $rawResults = $this->applyAfterRawSearchCallback(
            $engine->runPaginate($this, $perPage, $page)
        );
        $mappedModels = $engine->map(
            $this,
            $rawResults,
            $this->model
        )->all();
        $results = $this->model->newCollection($mappedModels);

        return Container::getInstance()->makeWith(Paginator::class, [
            'items' => $results,
            'perPage' => $perPage,
            'currentPage' => $page,
            'options' => [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        ])->hasMorePagesWhen(
            ($perPage * $page) < $engine->getTotalCount($rawResults)
        )->appends('query', $this->query);
    }

    /**
     * Paginate the given query into a length-aware paginator.
     *
     * @return LengthAwarePaginatorContract<int, TModel>
     */
    public function paginate(
        ?int $perPage = null,
        string $pageName = 'page',
        ?int $page = null
    ): LengthAwarePaginatorContract {
        $perPage = $this->resolvePerPage($perPage);
        $engine = $this->preparedEngine();
        $page = max(1, $page ?? Paginator::resolveCurrentPage($pageName));

        if ($engine instanceof PaginatesEloquentModels) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->paginate($this, $perPage, $page),
            )->appends('query', $this->query);
        }

        if ($engine instanceof PaginatesEloquentModelsUsingDatabase) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->paginateUsingDatabase($this, $perPage, $pageName, $page),
            )->appends('query', $this->query);
        }

        $rawResults = $this->applyAfterRawSearchCallback(
            $engine->runPaginate($this, $perPage, $page)
        );
        $mappedModels = $engine->map(
            $this,
            $rawResults,
            $this->model
        )->all();
        $results = $this->model->newCollection($mappedModels);

        return Container::getInstance()->makeWith(LengthAwarePaginator::class, [
            'items' => $results,
            'total' => $engine->getTotalCount($rawResults),
            'perPage' => $perPage,
            'currentPage' => $page,
            'options' => [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        ])->appends('query', $this->query);
    }

    /**
     * Paginate the given query into a length-aware paginator with raw data.
     *
     * @return LengthAwarePaginatorContract<array-key, mixed>
     */
    public function paginateRaw(
        ?int $perPage = null,
        string $pageName = 'page',
        ?int $page = null
    ): LengthAwarePaginatorContract {
        $perPage = $this->resolvePerPage($perPage);
        $engine = $this->preparedEngine();
        $page = max(1, $page ?? Paginator::resolveCurrentPage($pageName));

        if ($engine instanceof PaginatesEloquentModels) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->paginate($this, $perPage, $page),
            )->appends('query', $this->query);
        }

        if ($engine instanceof PaginatesEloquentModelsUsingDatabase) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->paginateUsingDatabase($this, $perPage, $pageName, $page),
            )->appends('query', $this->query);
        }

        $results = $this->applyAfterRawSearchCallback(
            $engine->runPaginate($this, $perPage, $page)
        );

        return Container::getInstance()->makeWith(LengthAwarePaginator::class, [
            'items' => $results,
            'total' => $engine->getTotalCount($results),
            'perPage' => $perPage,
            'currentPage' => $page,
            'options' => [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        ])->appends('query', $this->query);
    }

    /**
     * Paginate the given query into a simple paginator with raw data.
     *
     * @return PaginatorContract<array-key, mixed>
     */
    public function simplePaginateRaw(
        ?int $perPage = null,
        string $pageName = 'page',
        ?int $page = null
    ): PaginatorContract {
        $perPage = $this->resolvePerPage($perPage);
        $engine = $this->preparedEngine();
        $page = max(1, $page ?? Paginator::resolveCurrentPage($pageName));

        if ($engine instanceof PaginatesEloquentModels) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->simplePaginate($this, $perPage, $page),
            )->appends('query', $this->query);
        }

        if ($engine instanceof PaginatesEloquentModelsUsingDatabase) {
            return $engine->runOperation(
                'paginate',
                $this,
                fn () => $engine->simplePaginateUsingDatabase($this, $perPage, $pageName, $page),
            )->appends('query', $this->query);
        }

        $results = $this->applyAfterRawSearchCallback(
            $engine->runPaginate($this, $perPage, $page)
        );

        return Container::getInstance()->makeWith(Paginator::class, [
            'items' => $results,
            'perPage' => $perPage,
            'currentPage' => $page,
            'options' => [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        ])->hasMorePagesWhen(
            ($perPage * $page) < $engine->getTotalCount($results)
        )->appends('query', $this->query);
    }

    private function resolvePerPage(?int $perPage): int
    {
        $perPage = $perPage ?: $this->model->getPerPage();

        if ($perPage < 1) {
            throw new InvalidArgumentException('Scout pagination requires a positive page size.');
        }

        return $perPage;
    }

    /**
     * Invoke the "after raw search" callback.
     */
    public function applyAfterRawSearchCallback(mixed $results): mixed
    {
        if ($this->afterRawSearchCallback !== null) {
            $results = call_user_func($this->afterRawSearchCallback, $results) ?? $results;
        }

        return $results;
    }

    /**
     * Get the prepared engine that should handle the query.
     */
    protected function preparedEngine(): Engine
    {
        $engine = $this->engine();

        Scout::prepareBuilder($this, $engine);

        // Check after preparation because the callback may enable semantic search.
        if ($this->semanticSearch && ! $engine instanceof SupportsSemanticSearch) {
            throw new NotSupportedException('The configured Scout engine does not support semantic search.');
        }

        return $engine;
    }

    /**
     * Get the engine that should handle the query.
     */
    protected function engine(): Engine
    {
        return $this->model->searchableUsing();
    }

    /**
     * Get the connection type for the underlying model.
     */
    public function modelConnectionType(): string
    {
        return $this->model->getConnection()->getDriverName();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
