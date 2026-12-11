<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_push;

class QueryBuilderOrderingTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('keysetDirections')]
    public function testKeysetRemovalPreservesInterleavedOrderingBindings(string $method, string $operator, string $direction): void
    {
        $builder = $this->builder()->from('events')
            ->orderByRaw('tenant_id + ?', [9])
            ->orderByWithFill('id', from: 0, to: 10)
            ->orderByRaw('length(?)', [['api']])
            ->orderByWithFill($this->builder()->selectRaw('?', [11]), to: 12)
            ->orderByWithFill('id', step: new Expression('1'), staleness: 13)
            ->orderByWithFill('bucket', from: 20, to: 30);

        $builder->{$method}(2, 1);

        $this->assertSame('select * from (select * from `events` order by tenant_id + ?, `id` asc with fill from ? to ?, length(?), (select ?) asc with fill to ?, `id` asc with fill step 1 staleness ?, `bucket` asc with fill from ? to ?) as `cursor_table` where `id` ' . $operator . ' ? order by `id` ' . $direction . ' limit 2', $builder->toSql());
        $this->assertSame([9, 0, 10, ['api'], 11, 12, 13, 20, 30, 1], $builder->getBindings());

        // Later removals use the offsets after the first removal, including a newly appended fill.
        $builder->orderByWithFill('id', from: 40)->forPageAfterId(2, 2);
        $this->assertSame([9, 0, 10, ['api'], 11, 12, 13, 20, 30, 40, 1, 2], $builder->getBindings());
        $builder->forPageAfterId(2, 3, 'bucket');
        $this->assertSame([9, 0, 10, ['api'], 11, 12, 13, 20, 30, 40, 1, 2, 3], $builder->getBindings());
        $this->assertSame([9, ['api'], 11, 12], $builder->getRawBindings()['order']);
        $this->assertStringContainsString('(select ?) asc with fill to ?', $builder->toSql());
    }

    public static function keysetDirections(): iterable
    {
        yield 'ascending' => ['forPageAfterId', '>', 'asc'];
        yield 'descending' => ['forPageBeforeId', '<', 'desc'];
    }

    public function testExpressionOnlyFillRemovalDoesNotConsumeOtherBindings(): void
    {
        $builder = $this->builder()->from('events')
            ->orderByWithFill('id', step: new Expression('1'))
            ->orderByRaw('bucket + ?', [4])->forPageAfterId(2, 1);

        $this->assertSame('select * from (select * from `events` order by `id` asc with fill step 1, bucket + ?) as `cursor_table` where `id` > ? order by `id` asc limit 2', $builder->toSql());
        $this->assertSame([4, 1], $builder->getBindings());
    }

    #[DataProvider('keysetIterators')]
    public function testKeysetIteratorsPreserveFillInsideEachPage(string $method, bool $lazy, bool $descending): void
    {
        $builder = $this->builder()->from('events')->orderByRaw('id + ?', [7])->orderByWithFill('id', from: 0, to: 9);
        $direction = $descending ? 'desc' : 'asc';
        $operator = $descending ? '<' : '>';
        $first = $descending ? 3 : 1;
        $last = $descending ? 1 : 3;
        $builder->connection->expects('selectResult')
            ->with('select * from (select * from `events` order by id + ?, `id` asc with fill from ? to ?) as `cursor_table` where `id` is not null order by `id` ' . $direction . ' limit 2', [7, 0, 9], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['id' => $first], (object) ['id' => 2]]), [], 'page'));
        $builder->connection->expects('selectResult')
            ->with('select * from (select * from `events` order by id + ?, `id` asc with fill from ? to ?) as `cursor_table` where `id` ' . $operator . ' ? order by `id` ' . $direction . ' limit 2', [7, 0, 9, 2], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['id' => $last]]), [], 'page'));

        $ids = [];

        if ($lazy) {
            $ids = $builder->{$method}(2)->pluck('id')->all();
        } else {
            $this->assertTrue($builder->{$method}(2, function ($rows) use (&$ids): void {
                array_push($ids, ...$rows->pluck('id')->all());
            }));
        }

        $this->assertSame([$first, 2, $last], $ids);
        $this->assertSame([7, 0, 9], $builder->getBindings());
        $this->assertStringContainsString('with fill from ? to ?', $builder->toSql());
    }

    public static function keysetIterators(): iterable
    {
        yield 'chunks ascending' => ['chunkById', false, false];
        yield 'chunks descending' => ['chunkByIdDesc', false, true];
        yield 'lazy ascending' => ['lazyById', true, false];
        yield 'lazy descending' => ['lazyByIdDesc', true, true];
    }

    public function testInterpolationFollowsAllOrdersAndPreservesCompositeBindings(): void
    {
        $parameter = Parameter::of(Type::int64(), 7);
        $builder = $this->builder()->from('events')->orderByWithFill('bucket', to: 10)
            ->interpolate(['label', 'value' => $parameter, 'tags' => ['api'], 'next' => new Expression('value + 1')])
            ->orderByRaw('tenant_id + ?', [9])->limit(2);

        $this->assertSame('select * from `events` order by `bucket` asc with fill to ?, tenant_id + ? interpolate (`label`, `value` as ?, `tags` as ?, `next` as value + 1) limit 2', $builder->toSql());
        $this->assertSame([10, 9, $parameter, ['api']], $builder->getBindings());
        $this->assertSame([$parameter, ['api']], $builder->getRawBindings()['interpolate']);
    }

    public function testInterpolationReplacesOrDisablesOnlyItsOwnSide(): void
    {
        $builder = $this->builder()->selectRaw('1 as bucket')->orderByWithFill('bucket')->interpolate(['value' => 3]);
        $builder->unionAll($this->builder()->selectRaw('2 as bucket'))->orderByWithFill('bucket')->interpolate(['value' => 4]);
        $builder->interpolate(['value' => 5, 'label' => null]);

        $this->assertSame([3, 5, null], $builder->getBindings());
        $this->assertSame(['value' => 3], $builder->interpolations);
        $builder->interpolate();
        $this->assertStringEndsWith('order by `bucket` asc with fill interpolate', $builder->toSql());
        $this->assertSame([3], $builder->getBindings());
        $builder->interpolate(null);
        $this->assertNull($builder->unionInterpolations);
        $this->assertSame(['value' => 3], $builder->interpolations);
        $this->assertSame([3], $builder->getBindings());
    }

    public function testRootAndGlobalInterpolationOwnDistinctSqlOrderedSlots(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])->orderByWithFill('bucket', to: 2)
            ->interpolate(['value' => 3])->orderByRaw('bucket + ?', [4])
            ->unionAll($this->builder()->selectRaw('? as bucket', [5])->orderByWithFill('bucket', to: 6)->interpolate(['value' => 7]))
            ->orderByWithFill('bucket', to: 8)->interpolate(['value' => 9])->orderByRaw('bucket + ?', [10]);

        $this->assertSame('select * from ((select ? as bucket order by `bucket` asc with fill to ?, bucket + ? interpolate (`value` as ?)) union all (select ? as bucket order by `bucket` asc with fill to ? interpolate (`value` as ?))) as `union_table` order by `bucket` asc with fill to ?, bucket + ? interpolate (`value` as ?)', $builder->toSql());
        $this->assertSame([1, 2, 4, 3, 5, 6, 7, 8, 10, 9], $builder->getBindings());
    }

    public function testReorderClearsBothSidesAndRetainsUnionMemberBindings(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])->orderByWithFill('bucket', to: 2)->interpolate(['value' => 3])
            ->unionAll($this->builder()->selectRaw('? as bucket', [4]))
            ->orderByWithFill('bucket', to: 5)->interpolate(['value' => 6])->reorderDesc('bucket');

        $this->assertSame('select * from ((select ? as bucket) union all (select ? as bucket)) as `union_table` order by `bucket` desc', $builder->toSql());
        $this->assertSame([1, 4], $builder->getBindings());
        $this->assertNull($builder->interpolations);
        $this->assertNull($builder->unionInterpolations);
    }

    #[DataProvider('invalidInterpolationSides')]
    public function testInterpolationRequiresFillOnItsOwnSide(bool $union, bool $rootFill, bool $plainOrder): void
    {
        $builder = $this->builder()->selectRaw('1 as bucket');

        if ($rootFill) {
            $builder->orderByWithFill('bucket');
        }

        if ($union) {
            $builder->unionAll($this->builder()->selectRaw('2 as bucket'));
        }

        if ($plainOrder) {
            $builder->orderBy('bucket');
        }

        $builder->interpolate();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('INTERPOLATE requires an ORDER BY WITH FILL');
        $builder->toSql();
    }

    public static function invalidInterpolationSides(): iterable
    {
        yield 'root without ordering' => [false, false, false];
        yield 'root with plain ordering' => [false, false, true];
        yield 'global without ordering' => [true, false, false];
        yield 'global with plain ordering' => [true, false, true];
        yield 'root fill cannot satisfy global interpolation' => [true, true, false];
    }

    public function testKeysetPagingKeepsInterpolationWithItsFill(): void
    {
        $builder = $this->builder()->from('events')->orderByWithFill('id', to: 10)->interpolate(['value' => 7])->forPageAfterId(2, 1);

        $this->assertSame([10, 7, 1], $builder->getBindings());
        $this->assertSame('select * from (select * from `events` order by `id` asc with fill to ? interpolate (`value` as ?)) as `cursor_table` where `id` > ? order by `id` asc limit 2', $builder->toSql());
    }

    public function testKeysetPagingPreservesMultipleFillOrdersAndInterpolation(): void
    {
        $builder = $this->builder()->from('events')->orderByWithFill('id', to: 10)
            ->orderByWithFill('bucket', to: 20)->interpolate(['value' => 7])->forPageAfterId(2, 1);

        $this->assertSame('select * from (select * from `events` order by `id` asc with fill to ?, `bucket` asc with fill to ? interpolate (`value` as ?)) as `cursor_table` where `id` > ? order by `id` asc limit 2', $builder->toSql());
        $this->assertSame([10, 20, 7, 1], $builder->getBindings());
    }

    public function testInvalidInterpolationListDoesNotReplaceExistingState(): void
    {
        $builder = $this->builder()->interpolate(['value' => 7]);

        try {
            $builder->interpolate([new Expression('value')]);
            $this->fail('Expected an invalid column-name entry to be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame(['value' => 7], $builder->interpolations);
            $this->assertSame([7], $builder->getBindings());
        }
    }

    public function testUngroupedAggregateClearsInterpolationOnItsClone(): void
    {
        $builder = $this->builder()->from('events')->where('tenant_id', 3)
            ->orderByWithFill('bucket', to: 10)->interpolate(['value' => 7]);
        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from `events` where `tenant_id` = ?', [3], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->count());
        $this->assertSame([3, 10, 7], $builder->getBindings());
        $this->assertSame(['value' => 7], $builder->interpolations);
    }

    public function testGroupedAggregateRetainsInterpolation(): void
    {
        $builder = $this->builder()->from('events')->groupBy('bucket')->orderByWithFill('bucket')->interpolate(['aggregate' => 7]);
        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from `events` group by `bucket` order by `bucket` asc with fill interpolate (`aggregate` as ?)', [7], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->count());
        $this->assertSame([7], $builder->getBindings());
    }

    public function testUnionAggregateCompilesTheGlobalInterpolationExactlyOnce(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])
            ->unionAll($this->builder()->selectRaw('? as bucket', [2]))
            ->orderByWithFill('bucket', to: 8)->interpolate(['value' => 7])->limit(4);
        $builder->aggregate = ['function' => 'count', 'columns' => ['*']];

        $this->assertSame('select count(*) as `aggregate` from (select * from ((select ? as bucket) union all (select ? as bucket)) as `union_table` order by `bucket` asc with fill to ? interpolate (`value` as ?) limit 4) as `temp_table`', $builder->toSql());
        $this->assertSame([1, 2, 8, 7], $builder->getBindings());
    }

    public function testUnionCountClearsGlobalInterpolationWithUnfilledOrdering(): void
    {
        $builder = $this->builder()->selectRaw('? as bucket', [1])
            ->unionAll($this->builder()->selectRaw('? as bucket', [2]))
            ->orderByRaw('bucket + ?', [8])->interpolate(['value' => 7]);
        $builder->connection->expects('selectResult')
            ->with('select count(*) as `aggregate` from ((select ? as bucket) union all (select ? as bucket)) as `aggregate_table`', [1, 2], true, QueryOptions::make())
            ->returns(new Result(new Collection([(object) ['aggregate' => 2]]), [], 'count'));

        $this->assertSame(2, $builder->getCountForPagination());
        $this->assertSame([1, 2, 8, 7], $builder->getBindings());
        $this->assertSame(['value' => 7], $builder->unionInterpolations);
    }

    #[DataProvider('writeCompilers')]
    public function testWritesRejectInterpolationEvenWithoutOrdering(string $method, array $arguments): void
    {
        $builder = $this->builder()->from('events')->interpolate();

        $this->expectException(LogicException::class);
        $builder->grammar->{$method}($builder, ...$arguments);
    }

    public static function writeCompilers(): iterable
    {
        yield 'insert' => ['compileInsert', [[['value' => new Expression('7')]]]];
        yield 'update' => ['compileUpdate', [['value' => 7]]];
        yield 'delete' => ['compileDelete', []];
        yield 'insert rows' => ['compileInsertRows', [['value']]];
        yield 'insert format' => ['compileInsertFormat', [['value'], 'CSV']];
    }

    /**
     * Build a query with its real grammar and no network resources.
     */
    protected function builder(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
