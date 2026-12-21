<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Pagination\Cursor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;

class QueryBuilderPaginationTest extends TestCase
{
    use VerifiesDoubles;

    public function testCursorWrappingKeepsRequestOptionsOutsideAndAnalyticalClausesInside(): void
    {
        $builder = $this->builder()->from('events')->select('id')
            ->arrayJoin('tags', 'tag')->prewhere('tenant_id', 9)->orderBy('id')->limit(2)
            ->unionAll($this->builder()->from('archive')->select('id'))->orderBy('id')
            ->settings(['max_threads' => 2])->queryId('page')->timeout(3);

        $builder->connection->expects('selectResult')->with(
            'select * from ((select * from (select `id` from `events` array join `tags` as `tag` prewhere `tenant_id` = ? order by `id` asc limit 2) as `cursor_table` where (`id` > ?)) union all (select `id` from `archive` where (`id` > ?))) as `union_table` order by `id` asc limit 3',
            [9, 1, 1],
            true,
            QueryOptions::make()->settings(['max_threads' => 2])->queryId('page')->timeout(3),
        )->returns(new Result(new Collection([(object) ['id' => 2]]), [], 'page'));

        $this->assertSame([2], $builder->cursorPaginate(2, cursor: new Cursor(['id' => 1]))->pluck('id')->all());
    }

    public function testPagingRestoresRemovedFillOrdersWithCurrentRetainedBindings(): void
    {
        $builder = $this->builder()->from('events')->select('id', 'bucket')
            ->orderByRaw('tenant_id + ?', [9])
            ->orderByWithFill('id', from: 0, to: 10, step: 2)->orderByDesc('bucket')
            ->limitBy(1, 'bucket')->forPageAfterId(5, 2, 'id');
        $builder->setBindings([8], 'order')->orderByRaw('priority + ?', [11])->forPageBeforeId(5, 7, 'bucket');
        $sql = 'select * from (select `id`, `bucket` from `events` order by tenant_id + ?, `id` asc with fill from ? to ? step ?, `bucket` desc, priority + ? limit 1 by `bucket`) as `cursor_table` where `id` > ? and `bucket` < ? order by `id` asc, `bucket` desc limit 5';

        $this->assertSame($sql, $builder->toSql());
        $this->assertSame([8, 0, 10, 2, 11, 2, 7], $builder->getBindings());
        $this->assertSame([8, 11], $builder->getRawBindings()['order']);
        $builder->connection->expects('selectResult')
            ->with($sql, [8, 0, 10, 2, 11, 2, 7], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['id' => 3, 'bucket' => 6]]), [], 'page'));

        $this->assertSame([3], $builder->get()->pluck('id')->all());
        $this->assertSame($sql, $builder->toSql());
    }

    public function testIsolatedCursorOrdersKeepDriverClausesAndBindingsInside(): void
    {
        $builder = $this->builder()->from('events')->select('id')
            ->orderByRaw('tenant_id + ?', [9])->orderByWithFill('id', from: 0, to: 10, step: 2)
            ->limitBy(1, 'id')
            ->beforeQuery(static fn (Builder $query) => $query->orderByRaw('priority + ?', [11]));
        $builder->connection->expects('selectResult')->with(
            'select * from (select `id` from `events` order by tenant_id + ?, `id` asc with fill from ? to ? step ?, priority + ? limit 1 by `id`) as `cursor_table` where (`id` > ?) order by `id` asc limit 3',
            [9, 0, 10, 2, 11, 2],
            true,
            QueryOptions::make(),
        )->returns(new Result(new Collection([(object) ['id' => 3]]), [], 'page'));

        $this->assertSame([3], $builder->cursorPaginate(2, cursor: new Cursor(['id' => 2]))->pluck('id')->all());
    }

    #[DataProvider('unionFillPagingMethods')]
    public function testUnionOuterFillRequiresAnExplicitSubquery(string $method, bool $late): void
    {
        $query = $this->builder()->from('events')->select('bucket')
            ->unionAll($this->builder()->from('archive')->select('bucket'));
        if ($late) {
            $query->orderBy('bucket')->beforeQuery(static fn (Builder $query) => $query->orderByWithFill('bucket', from: 0, to: 6));
        } else {
            $query->orderByWithFill('bucket', from: 0, to: 6);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fromSub()');
        match ($method) {
            'cursorPaginate' => $query->cursorPaginate(2, cursor: $late ? new Cursor(['bucket' => 1]) : null),
            'chunkById' => $query->chunkById(2, static fn () => true, 'bucket'),
            'lazyById' => $query->lazyById(2, 'bucket')->first(),
            default => $query->{$method}(2, 1, 'bucket'),
        };
    }

    /**
     * Cover removal, initial cursor preparation, deferred iteration and late fill.
     */
    public static function unionFillPagingMethods(): iterable
    {
        yield 'next ID page' => ['forPageAfterId', false];
        yield 'previous ID page' => ['forPageBeforeId', false];
        yield 'first cursor page' => ['cursorPaginate', false];
        yield 'lazy iterator' => ['lazyById', false];
        yield 'late fill during ID iteration' => ['chunkById', true];
        yield 'late fill during cursor iteration' => ['cursorPaginate', true];
    }

    public function testAnalyticalAggregateRetainsRequestIdentityAndResultCallbacks(): void
    {
        $progress = static function (Progress $progress): void {};
        $builder = $this->builder()->from('events')
            ->selectRaw('value, row_number() over (order by value) as position')
            ->queryId('aggregate')->onProgress($progress)->settings(['max_threads' => 2])->timeout(3)
            ->beforeQuery(static fn (Builder $query): Builder => $query->qualify('position', 2));
        $results = [];
        $builder->afterQuery(function (Collection $rows) use (&$results): void {
            $results[] = $rows->first()->aggregate;
        });
        $builder->connection->expects('selectResult')->with(
            'select sum(`value`) as `aggregate` from (select value, row_number() over (order by value) as position from `events` qualify `position` = ?) as `aggregate_table`',
            [2],
            true,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->queryId === 'aggregate'
                && $options->progress === $progress && $options->settings === ['max_threads' => 2] && $options->timeout === 3),
        )->returns(new Result(new Collection([(object) ['aggregate' => 7]]), [], 'aggregate'));

        $this->assertSame(7, $builder->sum('value'));
        $this->assertSame([7], $results);
        $this->assertSame([], $builder->qualifies);
        $this->assertCount(1, $builder->beforeQueryCallbacks);
    }

    #[DataProvider('analyticalCounts')]
    public function testAnalyticalCountsPreserveTheirResultShape(Closure $configure, string $innerSql, array $bindings): void
    {
        $builder = $this->builder()->from('events');
        $configure($builder);
        $builder->limit(10)->offset(20);
        $originalSql = $builder->toSql();
        $originalBindings = $builder->getBindings();

        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from (' . $innerSql . ') as `aggregate_table`', $bindings, true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => '42']]), [], 'count'));

        $this->assertSame(42, $builder->getCountForPagination());
        $this->assertSame($originalSql, $builder->toSql());
        $this->assertSame($originalBindings, $builder->getBindings());
    }

    /**
     * Supply clauses whose rows must be counted through a derived table.
     */
    public static function analyticalCounts(): iterable
    {
        yield 'fill without bounds' => [
            static fn (Builder $query) => $query->select('bucket')->orderByWithFill('bucket'),
            'select `bucket` from `events` order by `bucket` asc with fill',
            [],
        ];
        yield 'fill retains interpolation after complete ordering' => [
            static fn (Builder $query) => $query->select('bucket', 'value')->orderByWithFill('bucket', to: 8)
                ->interpolate(['value' => 7])->orderByRaw('tenant_id + ?', [9]),
            'select `bucket`, `value` from `events` order by `bucket` asc with fill to ?, tenant_id + ? interpolate (`value` as ?)',
            [8, 9, 7],
        ];
        yield 'fill retains preceding bound order and composite predicate' => [
            static fn (Builder $query) => $query->select('bucket')->where('tags', ['api'])
                ->orderByRaw('if(tenant_id = ?, 0, 1)', [9])->orderByWithFill('bucket', from: 0, to: 8, step: 2),
            'select `bucket` from `events` where `tags` = ? order by if(tenant_id = ?, 0, 1), `bucket` asc with fill from ? to ? step ?',
            [['api'], 9, 0, 8, 2],
        ];
        yield 'grouped fill retains all inner slots' => [
            static fn (Builder $query) => $query->selectRaw('bucket, sum(value + ?) as total', [11])
                ->prewhere('tenant_id', 12)->where('tags', ['api'])->groupBy('bucket')->having('total', '>', 13)
                ->orderByWithFill('bucket', from: 0, to: 10),
            'select bucket, sum(value + ?) as total from `events` prewhere `tenant_id` = ? where `tags` = ? group by `bucket` having `total` > ? order by `bucket` asc with fill from ? to ?',
            [11, 12, ['api'], 13, 0, 10],
        ];
        yield 'grouped unfilled ordering is removed' => [
            static fn (Builder $query) => $query->select('tenant_id')->groupBy('tenant_id')->orderByRaw('tenant_id + ?', [99]),
            'select `tenant_id` from `events` group by `tenant_id`',
            [],
        ];
        yield 'having without grouping' => [
            static fn (Builder $query) => $query->selectRaw('sum(value) as total')->having('total', '>', 3),
            'select sum(value) as total from `events` having `total` > ?',
            [3],
        ];
        yield 'qualify keeps window projection' => [
            static fn (Builder $query) => $query->selectRaw('row_number() over (partition by tenant_id order by value desc) as position')
                ->qualify('position', '<=', 3)->orderBy('position'),
            'select row_number() over (partition by tenant_id order by value desc) as position from `events` qualify `position` <= ?',
            [3],
        ];
        yield 'limit by keeps per-key limit and offset' => [
            static fn (Builder $query) => $query->select('tenant_id', 'value')->limitBy(2, 'tenant_id', 1)->orderBy('value'),
            'select `tenant_id`, `value` from `events` limit 1, 2 by `tenant_id`',
            [],
        ];
        yield 'grouping sets keep the empty set' => [
            static fn (Builder $query) => $query->selectRaw('tenant_id, count() as total')->groupByGroupingSets([['tenant_id'], []]),
            'select tenant_id, count() as total from `events` group by grouping sets ((`tenant_id`), ())',
            [],
        ];
    }

    public function testUnionCountRetainsMemberLimitsAndFillButRemovesTheUnfilledGlobalTail(): void
    {
        $builder = $this->builder()->from('events')->select('bucket')->where('tenant_id', 1)
            ->orderByWithFill('bucket', from: 0, to: 5)->interpolate(['value' => 3])->limit(3)->offset(1)
            ->unionAll($this->builder()->from('archive')->select('bucket')->where('tenant_id', 2)->orderBy('bucket')->limit(4))
            ->orderByRaw('bucket + ?', [99])->limit(10)->offset(20);
        $originalSql = $builder->toSql();
        $originalBindings = $builder->getBindings();

        $builder->connection->expects('selectResult')->with(
            'select count(*) as `aggregate` from ((select `bucket` from `events` where `tenant_id` = ? order by `bucket` asc with fill from ? to ? interpolate (`value` as ?) limit 3 offset 1) union all (select `bucket` from `archive` where `tenant_id` = ? order by `bucket` asc limit 4)) as `aggregate_table`',
            [1, 0, 5, 3, 2],
            true,
            QueryOptions::make(),
        )->returns(new Result(new Collection([(object) ['aggregate' => 7]]), [], 'count'));

        $this->assertSame(7, $builder->getCountForPagination());
        $this->assertSame($originalSql, $builder->toSql());
        $this->assertSame($originalBindings, $builder->getBindings());
    }

    public function testUnionCountRetainsTheCompleteGlobalFillingOrder(): void
    {
        $builder = $this->builder()->from('events')->select('bucket')->where('tenant_id', 1)
            ->unionAll($this->builder()->from('archive')->select('bucket')->where('tenant_id', 2))
            ->orderByRaw('bucket + ?', [3])->orderByWithFill('bucket', from: 0, to: 8)->interpolate(['value' => 9])->limit(2)->offset(4);
        $originalSql = $builder->toSql();

        $builder->connection->expects('selectResult')->with(
            'select count(*) as `aggregate` from (select * from ((select `bucket` from `events` where `tenant_id` = ?) union all (select `bucket` from `archive` where `tenant_id` = ?)) as `union_table` order by bucket + ?, `bucket` asc with fill from ? to ? interpolate (`value` as ?)) as `aggregate_table`',
            [1, 2, 3, 0, 8, 9],
            true,
            QueryOptions::make(),
        )->returns(new Result(new Collection([(object) ['aggregate' => 8]]), [], 'count'));

        $this->assertSame(8, $builder->getCountForPagination());
        $this->assertSame($originalSql, $builder->toSql());
    }

    public function testOrdinaryCountRemovesProjectionOrderingAndPageBindings(): void
    {
        $builder = $this->builder()->from('events')->selectRaw('value + ? as adjusted', [11])
            ->prewhere('tenant_id', 12)->where('tags', ['api'])->orderByRaw('value + ?', [13])->limit(10)->offset(20);
        $originalSql = $builder->toSql();

        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from `events` prewhere `tenant_id` = ? where `tags` = ?', [12, ['api']], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => 42]]), [], 'count'));

        $this->assertSame(42, $builder->getCountForPagination());
        $this->assertSame($originalSql, $builder->toSql());
        $this->assertSame([11, 12, ['api'], 13], $builder->getBindings());
    }

    public function testCountCloneClearsInterpolationWithUnfilledOrdering(): void
    {
        $builder = $this->builder()->from('events')->select('bucket')->groupBy('bucket')
            ->orderByRaw('bucket + ?', [8])->interpolate(['value' => 7]);
        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from (select `bucket` from `events` group by `bucket`) as `aggregate_table`', [], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->getCountForPagination());
        $this->assertSame([8, 7], $builder->getBindings());
        $this->assertSame(['value' => 7], $builder->interpolations);
    }

    #[DataProvider('countBranches')]
    public function testCountsOwnOptionsAfterCallbacksWithoutConsumingPageIdentity(Closure $configure): void
    {
        $builder = $this->builder()->from('events');
        $configure($builder);
        $progress = static function (Progress $progress): void {};
        $table = ExternalTable::fromRows('targets', ['id' => Type::uint64()], [['id' => 1]]);
        $builder->queryId('page')->onProgress($progress)->settings(['max_threads' => 2]);
        $originalOptions = $builder->getQueryOptions();
        $calls = 0;
        $builder->beforeQuery(function (Builder $query) use (&$calls, $table): void {
            ++$calls;
            $query->settings(['max_threads' => 4])->timeout(5)->useWritePdo()
                ->externalTable($table)->retryOnConnectionLoss(false)->allowStreamLikeDirectSelect();
        });
        $processor = Double::for(Processor::class)->strict();
        $builder->processor = $processor;
        $builder->connection->expects('selectResult')
            ->with(Argument::type('string'), [], false, QueryOptions::make()->settings(['max_threads' => 4])
                ->timeout(5)->externalTable($table)->retryOnConnectionLoss(false)->allowStreamLikeDirectSelect())
            ->returns(new Result(new Collection([(object) ['aggregate' => 4]]), [], 'count'));
        $processor->expects('processSelect')->resolves(function (Builder $query, array $rows) use ($table): array {
            $options = $query->getQueryOptions();
            $this->assertNull($options->queryId);
            $this->assertNull($options->progress);
            $this->assertSame(['max_threads' => 4], $options->settings);
            $this->assertSame(5, $options->timeout);
            $this->assertSame([$table], $options->externalTables);
            $this->assertFalse($options->retryOnConnectionLoss);
            $this->assertTrue($options->allowStreamLikeDirectSelect);
            $this->assertSame([], $query->beforeQueryCallbacks);

            return $rows;
        });

        $this->assertSame(4, $builder->getCountForPagination());
        $this->assertSame(1, $calls);
        $this->assertCount(1, $builder->beforeQueryCallbacks);
        $this->assertSame($originalOptions, $builder->getQueryOptions());
        $this->assertSame('page', $originalOptions->queryId);
        $this->assertSame($progress, $originalOptions->progress);
        $this->assertNull($builder->timeout);
        $this->assertFalse($builder->useWritePdo);
    }

    /**
     * Supply the ordinary and derived count branches.
     */
    public static function countBranches(): iterable
    {
        yield 'ordinary' => [static fn (Builder $query) => $query->select('tenant_id')];
        yield 'grouped' => [static fn (Builder $query) => $query->select('tenant_id')->groupBy('tenant_id')];
        yield 'union' => [static fn (Builder $query) => $query->select('tenant_id')
            ->unionAll($query->newQuery()->from('archive')->select('tenant_id'))];
    }

    public function testGroupedJoinKeepsTheSourceProjectionAndUnprefixedCountAlias(): void
    {
        $builder = $this->builder('tenant_')->from('events')
            ->join('accounts', 'accounts.id', '=', 'events.tenant_id')->groupBy('events.tenant_id');
        $builder->connection->expects('selectResult')->with(
            'select count(*) as `aggregate` from (select `tenant_events`.* from `tenant_events` inner join `tenant_accounts` on `tenant_accounts`.`id` = `tenant_events`.`tenant_id` group by `tenant_events`.`tenant_id`) as `aggregate_table`',
            [],
            true,
            QueryOptions::make(),
        )->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->getCountForPagination());
        $this->assertNull($builder->columns);
        $this->assertEquals(QueryOptions::make(), $builder->getQueryOptions());
    }

    public function testGroupedJoinUsesTheExplicitSourceAliasForItsDefaultProjection(): void
    {
        foreach ([false, true] as $subquery) {
            $builder = $this->builder();

            if ($subquery) {
                $builder->fromSub($builder->newQuery()->from('events')->where('tags', ['api']), 'source');
            } else {
                $builder->from('events', 'source');
            }

            $builder->join('accounts', 'accounts.id', '=', 'source.tenant_id')->groupBy('source.tenant_id');
            $source = $subquery ? '(select * from `events` where `tags` = ?)' : '`events`';
            $bindings = $subquery ? [['api']] : [];
            $builder->connection->expects('selectResult')->with(
                'select count(*) as `aggregate` from (select `source`.* from ' . $source . ' as `source` inner join `accounts` on `accounts`.`id` = `source`.`tenant_id` group by `source`.`tenant_id`) as `aggregate_table`',
                $bindings,
                true,
                QueryOptions::make(),
            )->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

            $this->assertSame(2, $builder->getCountForPagination());
            $this->assertNull($builder->columns);
            $this->assertSame($bindings, $builder->getBindings());
        }
    }

    /**
     * Build a query with its real grammar and no network resources.
     */
    protected function builder(string $prefix = ''): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns($prefix);
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
