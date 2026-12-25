<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SortDirection;

class QueryGrammarTest extends TestCase
{
    use VerifiesDoubles;

    public function testAnalyticalClausesCompileInBindingOrderWithoutRequestSettings(): void
    {
        $builder = $this->builder()
            ->withExpression('targets', fn (Builder $query) => $query->selectRaw('?', [42]))
            ->selectRaw('tenant_id, count() as total')->from('events')->final()->sample(new Expression('1/10'))
            ->leftArrayJoin('tags', 'tag')
            ->prewhere('tags', ['api'])->where('tenant_id', 42)
            ->groupBy('tenant_id')->withTotals()->having('total', '>', 3)
            ->qualifyRaw('row_number() over (order by total desc) <= ?', [10])
            ->orderByDesc('total')->limitBy(2, 'tenant_id', 1)->limit(20)
            ->settings(['max_threads' => 2])->timeout(5);

        $sql = 'with `targets` as (select ?) select tenant_id, count() as total from `events` final sample 1/10'
            . ' left array join `tags` as `tag` prewhere `tags` = ? where `tenant_id` = ?'
            . ' group by `tenant_id` with totals having `total` > ?'
            . ' qualify row_number() over (order by total desc) <= ? order by `total` desc limit 1, 2 by `tenant_id` limit 20';

        $this->assertSame($sql, $builder->toSql());
        $this->assertSame($sql, $builder->toSql());
        $this->assertSame([42, ['api'], 42, 3, 10], $builder->getBindings());
        $this->assertCount(1, $builder->columns);
    }

    public function testPrewhereAndQualifyRejectAnInvalidClauseBoolean(): void
    {
        foreach (['prewhere', 'qualify'] as $method) {
            try {
                $this->builder()->from('events')->{$method}('id', '=', 1, 'or 1 = 1 or')->toSql();
                $this->fail("Expected {$method}() to reject the boolean.");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Clause boolean must be "and", "or", "and not", or "or not".', $exception->getMessage());
            }
        }
    }

    public function testArraySubqueryAliasesAreCompiledOnceWithoutChangingTheSelection(): void
    {
        $builder = $this->builder()->select('selected')->from('events')
            ->leftArrayJoin(fn (Builder $query) => $query->selectRaw('?', [['api']]), 'selected');

        $this->assertSame('select `selected` from `events` left array join (select ?) as `selected`', $builder->toSql());
        $this->assertSame(['selected'], $builder->columns);
        $this->assertSame([['api']], $builder->getBindings());
        $this->assertSame('select * from `events` array join `tags` as `0`', $this->builder()->from('events')->arrayJoin('tags', '0')->toSql());
    }

    public function testPredicateFamiliesUseTheSameNativeExpressionAndBindingRules(): void
    {
        $builder = $this->builder()->from('events')
            ->prewhere(fn (Builder $query) => $query->whereArrayContainsAny('tags', ['api'])->orWhereArrayEmpty('tags'))
            ->whereGlobalIn('tenant_id', [[42]])->whereMapContainsKey('labels', 'region')
            ->qualify(fn (Builder $query) => $query->whereBetween('rank', [1, 3])->orWhereNull('rank'));

        $this->assertSame(
            'select * from `events` prewhere (hasAny(`tags`, ?) or empty(`tags`))'
            . ' where `tenant_id` global in (?) and mapContains(`labels`, ?) qualify (`rank` between ? and ? or `rank` is null)',
            $builder->toSql(),
        );
        $this->assertSame([['api'], 42, 'region', 1, 3], $builder->getBindings());
    }

    public function testGroupingSetsAndSubtotalModifiersCompileDirectly(): void
    {
        $this->assertSame(
            'select * from `events` group by grouping sets ((`tenant_id`, `service`), (`tenant_id`), ())',
            $this->builder()->from('events')->groupByGroupingSets([['tenant_id', 'service'], ['tenant_id'], []])->toSql()
        );
        $this->assertSame(
            'select * from `events` group by `tenant_id`, `service` with rollup',
            $this->builder()->from('events')->groupByWithRollup('tenant_id', 'service')->toSql()
        );
        $this->assertSame(
            'select * from `events` group by `tenant_id`, `service` with cube',
            $this->builder()->from('events')->groupByWithCube('tenant_id', 'service')->toSql()
        );
    }

    public function testFillOptionsBelongToTheirOrderingAndKeepZeroBounds(): void
    {
        $builder = $this->builder()->from('events')->orderBy('tenant_id')
            ->orderByWithFill('bucket', from: 0, to: 10, step: 2)
            ->orderByWithFill('occurred_at', SortDirection::Descending, step: new Expression('INTERVAL 1 SECOND'), staleness: 5);

        $this->assertSame('select * from `events` order by `tenant_id` asc, `bucket` asc with fill from ? to ? step ?, `occurred_at` desc with fill step INTERVAL 1 SECOND staleness ?', $builder->toSql());
        $this->assertSame([0, 10, 2, 5], $builder->getBindings());
        $this->assertSame('select * from `events` order by `bucket` asc with fill', $builder->reorder()->orderByWithFill('bucket')->toSql());
        $this->assertSame([], $builder->getBindings());
    }

    public function testFilledUnionOrderingPreservesTheNativeUnionBindingSlot(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])
            ->unionAll($this->builder()->selectRaw('? as bucket', [3]))
            ->orderByWithFill('bucket', to: 5);

        $this->assertSame('select * from ((select ? as bucket) union all (select ? as bucket)) as `union_table` order by `bucket` asc with fill to ?', $builder->toSql());
        $this->assertSame([1, 3, 5], $builder->getBindings());
        $this->assertSame([], $builder->getRawBindings()['order']);
        $this->assertSame([5], $builder->getRawBindings()['unionOrder']);
    }

    public function testGlobalSetClausesLeaveMemberClausesAndBindingsIntact(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])->orderByRaw('?', [2])->limit(3)
            ->unionAll($this->builder()->selectRaw('? as bucket', [4])->limit(5))
            ->orderByRaw('has(?, bucket)', [[1, 4]])->limit(6)->offset(7);
        $before = $builder->getRawBindings();
        $sql = 'select * from ((select ? as bucket order by ? limit 3) union all (select ? as bucket limit 5))'
            . ' as `union_table` order by has(?, bucket) limit 6 offset 7';

        $this->assertSame($sql, $builder->toSql());
        $this->assertSame($sql, $builder->toSql());
        $this->assertSame([1, 2, 4, [1, 4]], $builder->getBindings());
        $this->assertSame($before, $builder->getRawBindings());
        $this->assertSame(3, $builder->limit);
        $this->assertSame(6, $builder->unionLimit);
        $this->assertSame(7, $builder->unionOffset);
    }

    public function testZeroGlobalLimitAndOffsetStillWrapTheSet(): void
    {
        $builder = $this->builder()->selectRaw('1')->unionAll($this->builder()->selectRaw('2'))->limit(0)->offset(0);

        $this->assertSame('select * from ((select 1) union all (select 2)) as `union_table` limit 0 offset 0', $builder->toSql());
    }

    public function testNestedSetTailsStayAtTheirOwnQueryBoundary(): void
    {
        $inner = $this->builder()->selectRaw('? as bucket', [1])
            ->unionAll($this->builder()->selectRaw('? as bucket', [2]))->orderBy('bucket')->limit(3);
        $outer = $this->builder()->selectRaw('? as bucket', [4])->exceptAll($inner)->orderByDesc('bucket')->limit(5);

        $this->assertSame('select * from ((select ? as bucket) except all (select * from ((select ? as bucket)'
            . ' union all (select ? as bucket)) as `union_table` order by `bucket` asc limit 3))'
            . ' as `union_table` order by `bucket` desc limit 5', $outer->toSql());
        $this->assertSame([4, 1, 2], $outer->getBindings());
    }

    public function testUnionAggregateAppliesTheBoundTailExactlyOnceInsideTheAggregate(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])
            ->unionAll($this->builder()->selectRaw('? as bucket', [3]))
            ->orderByWithFill('bucket', to: 6)->limit(4);
        $builder->aggregate = ['function' => 'count', 'columns' => ['*']];

        $this->assertSame('select count(*) as `aggregate` from (select * from ((select ? as bucket)'
            . ' union all (select ? as bucket)) as `union_table` order by `bucket` asc with fill to ? limit 4)'
            . ' as `temp_table`', $builder->toSql());
        $this->assertSame([1, 3, 6], $builder->getBindings());
    }

    #[DataProvider('setOperations')]
    public function testSetOperationsKeepExplicitDistinctnessAndCompositeBindings(string $method, string $operator): void
    {
        $builder = $this->builder()->selectRaw('?', [['api']]);
        $builder->{$method}($builder->newQuery()->selectRaw('?', [['worker']]));

        $this->assertSame('(select ?) ' . $operator . ' (select ?)', $builder->toSql());
        $this->assertSame([['api'], ['worker']], $builder->getBindings());
    }

    /**
     * Cover every supported set operation.
     */
    public static function setOperations(): iterable
    {
        yield ['union', 'union distinct'];
        yield ['unionAll', 'union all'];
        yield ['intersect', 'intersect distinct'];
        yield ['intersectAll', 'intersect all'];
        yield ['except', 'except distinct'];
        yield ['exceptAll', 'except all'];
    }

    public function testLightweightWritesHaveAnExplicitAllRowsPredicateAndPreserveCompositeBindings(): void
    {
        $builder = $this->builder()->from('events');
        $grammar = $builder->grammar;

        $this->assertSame('update `events` set `tags` = ? where 1', $grammar->compileUpdate($builder, ['tags' => ['api']]));
        $this->assertSame('delete from `events` where 1', $grammar->compileDelete($builder));

        $builder->where('labels', ['region' => 'eu']);
        $this->assertSame('update `events` set `tags` = ? where `labels` = ?', $grammar->compileUpdate($builder, ['tags' => ['api']]));
        $this->assertSame([['api'], ['region' => 'eu']], $grammar->prepareBindingsForUpdate($builder->getRawBindings(), ['tags' => ['api']]));
        $this->assertSame([['region' => 'eu']], $grammar->prepareBindingsForDelete($builder->getRawBindings()));

        $parameter = Parameter::of(Type::tuple([Type::string(), Type::uint64()]), ['api', 42]);
        $this->assertSame([$parameter, ['worker'], ['region' => 'eu']], $grammar->prepareBindingsForUpdate(
            $builder->getRawBindings(),
            ['tuple' => $parameter, 'subquery' => static fn (): array => [['worker']]],
        ));
    }

    #[DataProvider('updateTargets')]
    public function testUpdateTargetsRemoveOnlyTheirTableQualifier(string $table, string $key, string $column): void
    {
        $builder = $this->builder()->from($table)->where('nested.value', [1]);
        $grammar = $builder->grammar;
        $values = [$key => [2], 'updated_at' => new Expression('now64(6)')];
        $assignments = $column . ' = ?, `updated_at` = now64(6) where `nested`.`value` = ?';

        $this->assertSame('update ' . $grammar->wrapTable($table) . ' set ' . $assignments, $grammar->compileUpdate($builder, $values));
        $this->assertSame('alter table ' . $grammar->wrapTable($table) . ' update ' . $assignments, $grammar->compileUpdateMutation($builder, $values));
        $this->assertSame([[2], [1]], $builder->cleanBindings($grammar->prepareBindingsForUpdate($builder->getRawBindings(), $values)));
    }

    public static function updateTargets(): iterable
    {
        yield ['events', 'tags', '`tags`'];
        yield ['events', 'events.tags', '`tags`'];
        yield ['analytics.events', 'analytics.events.tags', '`tags`'];
        yield ['analytics.events', 'events.tags', '`tags`'];
        yield ['events', 'nested.value', '`nested.value`'];
        yield ['events', 'events.nested.value', '`nested.value`'];
        yield ['analytics.events', 'analytics.events.nested.value', '`nested.value`'];
        yield ['analytics.events', 'events.nested.value', '`nested.value`'];
        yield ['events', 'events_archive.value', '`events_archive.value`'];
        yield ['events', 'events.odd`name', '`odd``name`'];
        yield ['events', 'events.odd\name', '`odd\\\name`'];
    }

    public function testRawUpdateTargetsRemainOpaque(): void
    {
        $builder = $this->builder()->fromRaw('events');

        $this->assertSame('update events set `events.value` = ? where 1', $builder->grammar->compileUpdate($builder, ['events.value' => 1]));
    }

    #[DataProvider('updateCompilers')]
    public function testUpdateTargetsStillRejectJsonSelectors(string $method): void
    {
        $builder = $this->builder()->from('events');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('This database engine does not support JSON operations.');

        $builder->grammar->{$method}($builder, ['events.payload->region' => 'eu']);
    }

    public static function updateCompilers(): iterable
    {
        yield ['compileUpdate'];
        yield ['compileUpdateMutation'];
    }

    public function testRowFormatPrefixesRetainTheColumnOrder(): void
    {
        $builder = $this->builder()->from('events');

        $this->assertSame('insert into `events` (`tenant_id`, `tags`) format JSONEachRow', $builder->grammar->compileInsertRows($builder, ['tenant_id', 'tags']));
        $this->assertSame('insert into `events` format Parquet', $builder->grammar->compileInsertFormat($builder, [], 'Parquet'));
        $this->assertSame('insert into `events` format Future_Format2', $builder->grammar->compileInsertFormat($builder, [], 'Future_Format2'));
    }

    #[DataProvider('invalidFormats')]
    public function testMalformedInsertFormatsAreRejected(string $format): void
    {
        $builder = $this->builder()->from('events');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The insert format must be a ClickHouse format name.');

        $builder->grammar->compileInsertFormat($builder, [], $format);
    }

    public static function invalidFormats(): iterable
    {
        yield ['JSONEachRow SETTINGS x=1'];
        yield [''];
        yield ['1Invalid'];
        yield ['_Invalid'];
        yield ["CSV\r\nInjected"];
    }

    public function testExpressionInsertsRejectClusterTargetingBeforeExecution(): void
    {
        $builder = $this->builder()->from('events')->onCluster('analytics');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ordinary writes do not support these read, cluster, or partition clauses');

        $builder->insert([['id' => new Expression('generateUUIDv4()')]]);
    }

    public function testExpressionInsertsRejectMismatchedRowKeysBeforeExecution(): void
    {
        $builder = $this->builder()->from('events');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every insert row must contain exactly the same column keys.');

        $builder->insert([
            ['id' => 1, 'created_at' => new Expression('now()')],
            ['id' => 2, 'other' => 'value'],
        ]);
    }

    public function testCommonTableExpressionsUseTablePrefixConsistently(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('app_');
        $connection->allows('getDatabaseName')->returns('analytics');
        $builder = new Builder($connection, new Grammar($connection), new Processor);

        $sql = $builder
            ->withRecursiveExpression('tree', fn (Builder $query) => $query->select('id')->from('nodes')
                ->unionAll(fn (Builder $step) => $step->select('tree.id')->from('tree')))
            ->from('tree')
            ->join('events', 'events.node_id', '=', 'tree.id')
            ->toSql();

        $this->assertSame(
            'with recursive `app_tree` as ((select `id` from `app_nodes`) union all (select `app_tree`.`id` from `app_tree`))'
            . ' select * from `app_tree` inner join `app_events` on `app_events`.`node_id` = `app_tree`.`id`',
            $sql,
        );

        $quotedSql = $this->builder()
            ->withExpression('daily.events', fn (Builder $query) => $query->select('id')->from('events'))
            ->withExpression('a as b', fn (Builder $query) => $query->select('id')->from('events'))
            ->fromRaw('`daily.events`')
            ->toSql();

        $this->assertSame(
            'with `daily.events` as (select `id` from `events`), `a as b` as (select `id` from `events`) select * from `daily.events`',
            $quotedSql,
        );
    }

    public function testWriteBindingsFollowTheTargetThenAssignmentsThenPredicates(): void
    {
        $table = Parameter::identifier('events');
        $builder = $this->builder()->fromRaw('?', [$table])->where('tags', ['api']);

        $this->assertSame('update ? set `labels` = ? where `tags` = ?', $builder->grammar->compileUpdate($builder, ['labels' => ['region' => 'eu']]));
        $this->assertSame([$table, ['region' => 'eu'], ['api']], $builder->grammar->prepareBindingsForUpdate(
            $builder->getRawBindings(),
            ['labels' => ['region' => 'eu']],
        ));
        $this->assertSame('delete from ? where `tags` = ?', $builder->grammar->compileDelete($builder));
        $this->assertSame([$table, ['api']], $builder->grammar->prepareBindingsForDelete($builder->getRawBindings()));
    }

    public function testLightweightWritesRejectPartitionTargeting(): void
    {
        $builder = $this->builder()->from('events')->inPartition(0);

        $this->expectException(LogicException::class);
        $builder->grammar->compileDelete($builder);
    }

    public function testIdentifiersEscapeBothBackticksAndBackslashes(): void
    {
        $this->assertSame('select `odd``name\\\part` from `events`', $this->builder()->from('events')->select('odd`name\part')->toSql());
    }

    /**
     * Build a query with its real driver grammar and no network resources.
     */
    protected function builder(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
