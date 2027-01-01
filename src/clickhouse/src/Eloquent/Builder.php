<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Eloquent;

use Closure;
use Hypervel\ClickHouse\Mutations\MutationResult;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\Builder as QueryBuilder;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\InsertResult;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\RawStream;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\ResultStream;
use Hypervel\Container\Container;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder as BaseBuilder;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model as BaseModel;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\Pagination\Cursor;
use Hypervel\Support\Collection;
use LogicException;
use stdClass;

use function count;

/**
 * @template TModel of Model
 *
 * @extends BaseBuilder<TModel>
 * @mixin QueryBuilder<int, TModel>
 */
class Builder extends BaseBuilder
{
    /** @var QueryBuilder */
    protected BaseQueryBuilder $query;

    protected ?string $insertTable = null;

    /**
     * Hydrate model rows and relationships while retaining query metadata.
     *
     * @param array<array-key, Expression|string>|Expression|string $columns
     * @return Result<int, TModel>
     */
    public function result(Expression|array|string $columns = ['*']): Result
    {
        $builder = $this->applyScopes();
        $result = $builder->getQuery()->result($columns);
        $models = $builder->hydrate($result->rows()->all())->all();

        if ($models !== []) {
            $models = $builder->eagerLoadRelations($models);
        }

        $models = $builder->getModel()->newCollection($models);
        $result = $result->withRows($models);
        $processed = $this->applyAfterQueryCallbacks($models);

        return $processed === $models ? $result : $result->withRows($processed);
    }

    /**
     * Stream hydrated models without eager-loading relationships.
     *
     * @param array<array-key, Expression|string>|Expression|string $columns
     * @return ResultStream<int, TModel>
     */
    public function stream(Expression|array|string $columns = ['*']): ResultStream
    {
        $builder = $this->applyScopes();
        $source = $builder->getQuery()->stream($columns);
        $instance = $builder->newHydrationInstance();
        $preventsLazyLoading = BaseModel::preventsLazyLoading();
        $stream = $source->mapRows(static function (stdClass $row) use ($instance, $preventsLazyLoading) {
            $model = $instance->newFromBuilder($row);

            if ($preventsLazyLoading) {
                $model->preventsLazyLoading = true;
            }

            return $model;
        });

        if ($this->afterQueryCallbacks === []) {
            return $stream;
        }

        // Match the captured SQL lifetime without retaining later callback edits.
        $callbacks = clone $this;

        return $stream->afterQueryRows(static fn (Collection $rows): Collection => $callbacks
            ->applyAfterQueryCallbacks($instance->newCollection($rows->all()))
            ->filter(static fn ($model): bool => $model !== null));
    }

    /**
     * Create a collection of models from a raw query using ISO-8601 UTC datetimes.
     *
     * @param array<array-key, mixed> $bindings
     * @return EloquentCollection<int, TModel>
     */
    public function fromQuery(string $query, array $bindings = []): EloquentCollection
    {
        return $this->hydrate(
            $this->query->getConnection()->selectResult(
                $query,
                $bindings,
                options: QueryOptions::make()->settings(['date_time_output_format' => 'iso']),
            )->rows()->all()
        );
    }

    /**
     * Stream raw output without model hydration or after-query callbacks.
     *
     * @param array<array-key, Expression|string>|Expression|string $columns
     */
    public function streamFormat(string $format, Expression|array|string $columns = ['*']): RawStream
    {
        return $this->toBase()->streamFormat($format, $columns);
    }

    /**
     * Insert uncast rows into the model's insert destination.
     *
     * @param array<array-key, mixed> $values
     */
    public function insert(array $values): bool
    {
        return $this->queryForInsert()->insert($values);
    }

    /**
     * Stream uncast rows and wait for the selected acknowledgement policy.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRows(iterable|Closure $rows, array $columns = [], ?InsertOptions $options = null): InsertResult
    {
        return $this->queryForInsert()->insertRows($rows, $columns, $options);
    }

    /**
     * Stream uncast rows without waiting for asynchronous insertion to finish.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRowsWithoutWaiting(iterable|Closure $rows, array $columns = [], ?InsertOptions $options = null): string
    {
        return $this->queryForInsert()->insertRowsWithoutWaiting($rows, $columns, $options);
    }

    /**
     * Insert an encoded body into the model's insert destination.
     *
     * @param Closure(): iterable<array-key, string>|iterable<array-key, string>|resource $source
     * @param list<string> $columns
     */
    public function insertFormat(mixed $source, string $format, array $columns = [], ?InsertOptions $options = null): InsertResult
    {
        return $this->queryForInsert()->insertFormat($source, $format, $columns, $options);
    }

    /**
     * Insert query results into the model's insert destination.
     *
     * @param array<array-key, Expression|string> $columns
     * @param Closure|BaseQueryBuilder|BaseBuilder<*>|Relation<*, *, *>|string $query
     */
    public function insertUsing(array $columns, Closure|BaseQueryBuilder|BaseBuilder|Relation|string $query): int
    {
        return $this->queryForInsert()->insertUsing($columns, $query);
    }

    /**
     * Apply model casts and normalize storage dates for bulk insertion.
     */
    public function fillForInsert(array $values): array
    {
        $rows = parent::fillForInsert($values);

        foreach ($rows as $key => $attributes) {
            $rows[$key] = $this->getModel()->prepareAttributesForDatabase($attributes);
        }

        return $rows;
    }

    /**
     * Run a heavyweight update with model timestamps and query scopes.
     *
     * @param array<array-key, mixed> $values
     */
    public function updateMutation(array $values, MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        $this->ensureWritableConnection();

        $builder = $this->applyScopes()->withoutGlobalScopes();

        return $builder->toBase()->updateMutation($builder->addUpdatedAtColumn($values), $sync);
    }

    /**
     * Run a heavyweight deletion with query scopes.
     */
    public function deleteMutation(MutationSync $sync = MutationSync::AllReplicas): MutationResult
    {
        $this->ensureWritableConnection();

        return $this->toBase()->deleteMutation($sync);
    }

    /**
     * Reject direct and relationship helpers requiring unique-constraint recovery.
     */
    public function ensureCanCreateOrFirst(): never
    {
        throw new LogicException('ClickHouse does not enforce uniqueness. Use firstOrNew() or an explicit ingestion design.');
    }

    /**
     * Get the underlying ClickHouse query builder.
     */
    public function getQuery(): QueryBuilder
    {
        return $this->query;
    }

    /**
     * Apply model scopes and return the underlying query builder.
     */
    public function toBase(): QueryBuilder
    {
        return $this->applyScopes()->getQuery();
    }

    /**
     * Attach the model while keeping read and insert destinations separate.
     */
    // @phpstan-ignore selfOut.type (@TODO: Remove once PHPStan checks inherited static out types against the overriding class.)
    public function setModel(BaseModel $model): static
    {
        $this->insertTable = $model instanceof Model ? $model->getInsertTable() : null;

        return parent::setModel($model);
    }

    /**
     * Apply the given scope on the current builder instance, grouping prewhere and qualify clauses.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function callScope(callable $scope, array $parameters = []): mixed
    {
        $query = $this->getQuery();
        $originalCounts = [
            'prewheres' => count($query->prewheres),
            'qualifies' => count($query->qualifies),
        ];

        $result = parent::callScope($scope, $parameters);

        // addNewWheresWithinGroup() only groups wheres, so each bucket takes its place while it is grouped.
        foreach ($originalCounts as $bucket => $originalCount) {
            if (count($query->{$bucket}) > $originalCount) {
                [$query->wheres, $query->{$bucket}] = [$query->{$bucket}, $query->wheres];
                $this->addNewWheresWithinGroup($query, $originalCount);
                [$query->wheres, $query->{$bucket}] = [$query->{$bucket}, $query->wheres];
            }
        }

        return $result;
    }

    /**
     * Create the ClickHouse cursor paginator, which keeps datetime offsets and microseconds.
     *
     * @param EloquentCollection<int, TModel> $items
     * @param array<string, mixed> $options
     * @return CursorPaginator<int, TModel, EloquentCollection<int, TModel>>
     */
    protected function cursorPaginator(Collection $items, int $perPage, ?Cursor $cursor, array $options): CursorPaginator
    {
        return Container::getInstance()->makeWith(CursorPaginator::class, [
            'items' => $items, 'perPage' => $perPage, 'cursor' => $cursor, 'options' => $options,
        ]);
    }

    /**
     * Get a cursor parameter in its storage form, so date casts bind as dates.
     */
    protected function getCursorParameterBinding(Cursor $cursor, string $parameter): mixed
    {
        $key = $this->getPagingAttribute($this->model, $parameter);

        return $this->getModel()->prepareAttributesForDatabase([
            $key => parent::getCursorParameterBinding($cursor, $parameter),
        ])[$key];
    }

    /**
     * Route only the insert clone, leaving scopes and the reusable read query intact.
     */
    protected function queryForInsert(): QueryBuilder
    {
        $this->ensureWritableConnection();

        $query = $this->toBase();

        return $this->insertTable === null ? $query : (clone $query)->from($this->insertTable);
    }
}
