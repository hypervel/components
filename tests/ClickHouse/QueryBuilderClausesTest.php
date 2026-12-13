<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\JoinClause;
use Hypervel\ClickHouse\Query\JoinStrictness;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Stringable;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function array_fill;
use function str_contains;
use function strtolower;
use function ucfirst;

class QueryBuilderClausesTest extends TestCase
{
    use VerifiesDoubles;

    public function testArrayJoinsRetainAliasesAndLeftSubquerySemantics(): void
    {
        $builder = $this->builder()->from('events')
            ->arrayJoin('tags', '0')
            ->leftArrayJoin(['labels', 'service' => 'services'])
            ->leftArrayJoin(fn (Builder $query) => $query->selectRaw('?', [['api', 'worker']]), 'selected');

        $this->assertSame(['type' => 'inner', 'column' => 'tags', 'as' => '0'], $builder->arrayJoins[0]);
        $this->assertSame(['type' => 'left', 'column' => 'labels', 'as' => null], $builder->arrayJoins[1]);
        $this->assertSame(['type' => 'left', 'column' => 'services', 'as' => 'service'], $builder->arrayJoins[2]);
        $this->assertSame('left', $builder->arrayJoins[3]['type']);
        $this->assertSame('selected', $builder->arrayJoins[3]['as']);
        $this->assertInstanceOf(Expression::class, $builder->arrayJoins[3]['column']);
        $this->assertSame('(select ?)', $builder->arrayJoins[3]['column']->getValue($builder->grammar));
        $this->assertSame([['api', 'worker']], $builder->getRawBindings()['arrayJoin']);
    }

    public function testArrayJoinRejectsInvalidJoinTypes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->arrayJoin('tags', type: 'right');
    }

    public function testArrayJoinSubqueriesUseTheCommonEmbeddingGuard(): void
    {
        $builder = $this->builder();

        $this->expectException(InvalidArgumentException::class);
        $builder->leftArrayJoin($builder->newQuery()->selectRaw('[1]')->settings(['max_threads' => 2]), 'ids');
    }

    public function testTwoArgumentPrewhereTreatsAnOperatorStringAsTheValue(): void
    {
        $builder = $this->builder()->where('tenant_id', 42)
            ->prewhere('label', '=')->orPrewhere('label', '<>');

        $this->assertSame(['=', '<>', 42], $builder->getBindings());
        $this->assertSame('=', $builder->prewheres[0]['operator']);
        $this->assertSame('=', $builder->prewheres[0]['value']);
        $this->assertSame('or', $builder->prewheres[1]['boolean']);
        $this->assertSame('<>', $builder->prewheres[1]['value']);
        $this->assertSame('tenant_id', $builder->wheres[0]['column']);
    }

    public function testPredicateClausesKeepCompositeValuesInSqlOrder(): void
    {
        $builder = $this->builder()->from('events')->where('tenant_id', 42)
            ->qualify('rank', '<=', 10)
            ->prewhereBetween('coordinates', [[1, 2], [3, 4]])
            ->qualifyNested(fn (Builder $query) => $query->where('tags', ['api'])->orWhereNull('region'))
            ->prewhereNested(fn (Builder $query) => $query->where('labels', ['region' => 'eu']))
            ->orQualifyRaw('hasAny(tags, ?)', [['worker']]);

        $this->assertSame([[1, 2], [3, 4], ['region' => 'eu'], 42, 10, ['api'], ['worker']], $builder->getBindings());
        $this->assertSame([42], $builder->getRawBindings()['where']);
        $this->assertSame('Nested', $builder->prewheres[1]['type']);
        $this->assertSame('Nested', $builder->qualifies[1]['type']);
        $this->assertSame('or', $builder->qualifies[2]['boolean']);
    }

    #[DataProvider('predicateMethods')]
    public function testPredicateConveniencesUseTheCorrectClause(string $method, array $arguments, string $type, array $bindings, string $boolean): void
    {
        $builder = $this->builder()->where('tenant_id', 42);
        $builder->{$method}(...$arguments);
        $property = str_contains(strtolower($method), 'prewhere') ? 'prewheres' : 'qualifies';

        $this->assertSame($type, $builder->{$property}[0]['type']);
        $this->assertSame($boolean, $builder->{$property}[0]['boolean']);
        $this->assertSame($bindings, $builder->getRawBindings()[$property === 'prewheres' ? 'prewhere' : 'qualify']);
        $this->assertSame([42], $builder->getRawBindings()['where']);
        $this->assertCount(1, $builder->wheres);
    }

    /**
     * Cover the forwarding signatures and Boolean variants.
     */
    public static function predicateMethods(): iterable
    {
        foreach (['prewhere', 'qualify'] as $clause) {
            $orClause = 'or' . ucfirst($clause);
            yield $clause => [$clause, ['label', '='], 'Basic', ['='], 'and'];
            yield $orClause => [$orClause, ['label', '<>'], 'Basic', ['<>'], 'or'];
            yield $clause . 'Raw' => [$clause . 'Raw', ['rank < ?', [3]], 'raw', [3], 'and'];
            yield $orClause . 'Raw' => [$orClause . 'Raw', ['rank < ?', [3]], 'raw', [3], 'or'];
            yield $clause . 'Column' => [$clause . 'Column', ['rank', 'previous_rank'], 'Column', [], 'and'];
            yield $orClause . 'Column' => [$orClause . 'Column', ['rank', '>', 'previous_rank'], 'Column', [], 'or'];

            foreach (['In' => 'In', 'NotIn' => 'NotIn', 'Null' => 'Null', 'NotNull' => 'NotNull', 'Between' => 'between', 'NotBetween' => 'between'] as $suffix => $type) {
                $arguments = str_contains($suffix, 'Null') ? ['rank'] : ['rank', [1, 3]];
                $bindings = str_contains($suffix, 'Null') ? [] : [1, 3];
                yield $clause . $suffix => [$clause . $suffix, $arguments, $type, $bindings, 'and'];
                yield $orClause . $suffix => [$orClause . $suffix, $arguments, $type, $bindings, 'or'];
            }
        }
    }

    public function testPrewhereDateConveniencesRetainExplicitParametersAndNativeDateHandling(): void
    {
        $day = Parameter::of(Type::uint8(), 7);
        $builder = $this->builder()
            ->prewhereDate('occurred_at', '2026-09-07')->orPrewhereDate('occurred_at', '2026-09-08')
            ->prewhereTime('occurred_at', '09:30:00')->orPrewhereTime('occurred_at', '10:30:00')
            ->prewhereDay('occurred_at', $day)->orPrewhereDay('occurred_at', 8)
            ->prewhereMonth('occurred_at', 9)->orPrewhereMonth('occurred_at', 10)
            ->prewhereYear('occurred_at', 2026)->orPrewhereYear('occurred_at', 2027);

        $this->assertSame(['2026-09-07', '2026-09-08', '09:30:00', '10:30:00', $day, 8, 9, 10, 2026, 2027], $builder->getBindings());
        $this->assertSame(['Date', 'Date', 'Time', 'Time', 'Day', 'Day', 'Month', 'Month', 'Year', 'Year'], array_column($builder->prewheres, 'type'));
        $this->assertSame([], $builder->getRawBindings()['where']);
    }

    public function testDatePredicatesAcceptStringableColumns(): void
    {
        $column = new Stringable('occurred_at');
        $builder = $this->builder()->whereDate($column, '2026-09-07')
            ->whereTime($column, '09:30:00')->whereDay($column, 7)
            ->whereMonth($column, 9)->whereYear($column, 2026)
            ->prewhereDate($column, '2026-09-07')->orPrewhereDate($column, '2026-09-08')
            ->prewhereTime($column, '09:30:00')->orPrewhereTime($column, '10:30:00')
            ->prewhereDay($column, 7)->orPrewhereDay($column, 8)
            ->prewhereMonth($column, 9)->orPrewhereMonth($column, 10)
            ->prewhereYear($column, 2026)->orPrewhereYear($column, 2027);

        $this->assertSame(array_fill(0, 5, 'occurred_at'), array_column($builder->wheres, 'column'));
        $this->assertSame(array_fill(0, 10, 'occurred_at'), array_column($builder->prewheres, 'column'));
        $this->assertSame(['2026-09-07', '09:30:00', 7, 9, 2026], $builder->getRawBindings()['where']);
        $this->assertSame(
            ['2026-09-07', '2026-09-08', '09:30:00', '10:30:00', 7, 8, 9, 10, 2026, 2027],
            $builder->getRawBindings()['prewhere']
        );
    }

    public function testPredicateConstructionFailureRestoresOtherClauses(): void
    {
        $builder = $this->builder()->where('tenant_id', 42)->prewhere('active', true)->qualify('rank', 1);
        $failure = new RuntimeException('Cannot build this predicate.');

        foreach (['prewhere', 'qualify'] as $method) {
            try {
                $builder->{$method}(static function (Builder $query) use ($failure): never {
                    $query->where('discarded', 'value');
                    throw $failure;
                });
                $this->fail('The predicate callback must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame([true, 42, 1], $builder->getBindings());
            $this->assertSame('tenant_id', $builder->wheres[0]['column']);
            $this->assertSame('active', $builder->prewheres[0]['column']);
            $this->assertSame('rank', $builder->qualifies[0]['column']);
        }
    }

    public function testAnalyticalModifiersKeepExpressionsAndExplicitZeroValues(): void
    {
        $factor = new Expression('1/10');
        $offset = new Expression('1/2');
        $builder = $this->builder()->sample($factor, $offset)->limitBy(0, ['tenant_id'], 0)
            ->inPartition(0)->onCluster('0')->withTotals()->withExtremes();

        $this->assertSame(['factor' => $factor, 'offset' => $offset], $builder->sample);
        $this->assertSame(['limit' => 0, 'columns' => ['tenant_id'], 'offset' => 0], $builder->limitBy);
        $this->assertSame(0, $builder->partition);
        $this->assertSame('0', $builder->cluster);
        $this->assertTrue($builder->withTotals);
        $this->assertSame(['extremes' => 1], $builder->getQueryOptions()->settings);
        $this->assertSame([], $builder->getBindings());

        $builder->sample(0, 0)->withoutCluster()->withTotals(false)->withExtremes(false);
        $this->assertSame(['factor' => 0, 'offset' => 0], $builder->sample);
        $this->assertNull($builder->cluster);
        $this->assertFalse($builder->withTotals);
        $this->assertSame(['extremes' => 0], $builder->getQueryOptions()->settings);
    }

    public function testGroupingModifiersUseNativeGroupsAndPreserveTheEmptySet(): void
    {
        $builder = $this->builder()->groupBy('tenant_id')->groupByWithRollup('service');
        $this->assertSame(['tenant_id', 'service'], $builder->groups);
        $this->assertSame('rollup', $builder->groupModifier);

        $builder = $this->builder()->groupByWithCube(['tenant_id', 'service']);
        $this->assertSame(['tenant_id', 'service'], $builder->groups);
        $this->assertSame('cube', $builder->groupModifier);

        $builder = $this->builder()->groupByGroupingSets([['tenant_id'], []]);
        $this->assertSame([['tenant_id'], []], $builder->groupingSets);
    }

    public function testArrayAndMapPredicatesKeepEachCompositeValueAsOneBinding(): void
    {
        $empty = Parameter::of(Type::array(Type::string()), []);
        $expression = new Expression('currentDatabase()');
        $builder = $this->builder()->whereArrayContains('coordinates', [1, 2])
            ->orWhereArrayDoesntContain('tags', 'worker')
            ->whereArrayContainsAll('tags', ['api', 'production'])
            ->orWhereArrayContainsAny('tags', $empty)
            ->whereMapContainsKey('labels', [1, 2])
            ->orWhereMapContainsKey('labels', $expression)
            ->whereArrayEmpty('tags')->orWhereArrayNotEmpty('coordinates');

        $this->assertSame([[1, 2], 'worker', ['api', 'production'], $empty, [1, 2]], $builder->getBindings());
        $this->assertSame(['has', 'has', 'hasAll', 'hasAny', 'mapContains', 'mapContains'], array_column($builder->wheres, 'function'));
        $this->assertTrue($builder->wheres[1]['not']);
        $this->assertSame('or', $builder->wheres[1]['boolean']);
        $this->assertSame($expression, $builder->wheres[5]['value']);
        $this->assertSame('Empty', $builder->wheres[6]['type']);
        $this->assertSame('NotEmpty', $builder->wheres[7]['type']);
    }

    public function testGlobalInRetainsNativeExpressionAndListBindingRules(): void
    {
        $expression = new Expression('currentDatabase()');
        $builder = $this->builder()->whereGlobalIn('database', ['analytics', $expression])
            ->orWhereGlobalNotIn('tenant_id', [42]);

        $this->assertSame(['analytics', 42], $builder->getBindings());
        $this->assertSame(['GlobalIn', 'GlobalNotIn'], array_column($builder->wheres, 'type'));
        $this->assertSame($expression, $builder->wheres[0]['values'][1]);

        $this->assertSame(['api'], $this->builder()->whereGlobalIn('tags', [['api']])->getBindings());
    }

    #[DataProvider('scalarInLists')]
    public function testInListsRetainLaravelScalarBindings(array $values): void
    {
        $builder = $this->builder()->from('events')->whereIn('id', $values);

        $this->assertSame('select * from "events" where "id" in (?, ?, ?)', $builder->toSql());
        $this->assertSame([42, 7, 3], $builder->getBindings());
    }

    /**
     * Retain the scalar-list shapes explicitly supported by Laravel.
     */
    public static function scalarInLists(): iterable
    {
        yield 'flat' => [[42, 7, 3]];
        yield 'named' => [['issue' => 42, 'id' => 7, 3]];
        yield 'nested single values' => [[['issue' => 42], ['id' => 7], [3]]];
    }

    public function testInListsRetainExplicitElementsAndConvertArrayableOnce(): void
    {
        $parameter = Parameter::of(Type::array(Type::string()), ['api', 'worker']);
        $values = Double::for(Arrayable::class)->strict();
        $values->expects('toArray')->returns([$parameter, new Expression("['system']")]);
        $builder = $this->builder()->from('events')->whereIn('tags', $values);

        $this->assertSame('select * from "events" where "tags" in (?, [\'system\'])', $builder->toSql());
        $this->assertSame([$parameter], $builder->getBindings());
    }

    public function testInSubqueriesPreserveTheirCompositeBindingsAcrossClauseDispatch(): void
    {
        $builder = $this->builder()->from('events');
        $subquery = $builder->newQuery()->select('id')->from('targets')->where('tags', ['api']);
        $builder->whereIn('id', $subquery)->whereNotIn('id', [[42]])
            ->prewhereIn('id', [[7]])->qualifyIn('rank', [[1]])
            ->whereGlobalIn('id', $subquery)
            ->join('services', fn (JoinClause $join) => $join->whereIn('id', [[3]])->whereIn('id', $subquery));

        $this->assertSame([3, ['api'], 7, ['api'], 42, ['api'], 1], $builder->getBindings());
        $this->assertSame([3, ['api']], $builder->getRawBindings()['join']);
        $this->assertSame([7], $builder->getRawBindings()['prewhere']);
        $this->assertSame([1], $builder->getRawBindings()['qualify']);
    }

    public function testInListsKeepNativeNestedArrayRejection(): void
    {
        $invalid = [
            [['api', 'worker']],
            [[[1, 2]]],
            [[[1, 2]], []],
            [[], [[1, new Expression('2')]]],
            [[]],
        ];

        foreach ($invalid as $values) {
            $builder = $this->builder();

            try {
                $builder->whereGlobalIn('tags', $values);
                $this->fail('Nested multi-value arrays must be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('Nested arrays', $exception->getMessage());
                $this->assertSame([], $builder->wheres);
            }
        }
    }

    public function testInListsUnwrapSingletonNestedExpressionAndLazyCollectionOnce(): void
    {
        $builder = $this->builder()->from('events')->whereIn('id', [[new Expression('1')], 2]);
        $this->assertSame('select * from "events" where "id" in (1, ?)', $builder->toSql());
        $this->assertSame([2], $builder->getBindings());

        $traversals = 0;
        $lazy = LazyCollection::make(static function () use (&$traversals): Generator {
            if (++$traversals === 1) {
                yield 7;
            }
        });

        $builder = $this->builder()->from('events')->whereIn('id', [[$lazy]]);
        $this->assertSame('select * from "events" where "id" in (?)', $builder->toSql());
        $this->assertSame([7], $builder->getBindings());
        $this->assertSame(1, $traversals);
    }

    public function testInListsCountTheValuesOfANestedCollection(): void
    {
        $builder = $this->builder()->from('events')->whereIn('id', [new Collection([7]), 8]);

        $this->assertSame([7, 8], $builder->getBindings());

        $this->expectException(InvalidArgumentException::class);
        $builder->whereIn('id', [new Collection([1, 2])]);
    }

    public function testBetweenBoundsKeepFirstTwoValuesWhilePreservingCompositeEndpoints(): void
    {
        $builder = $this->builder()->from('events')
            ->whereBetween('id', [new Expression('1'), 2, 3])
            ->whereBetween('coordinates', [[1, 2], [3, 4], [5, 6]])
            ->havingBetween('total', [10, 20, 30]);

        $this->assertSame(
            'select * from "events" where "id" between 1 and ? and "coordinates" between ? and ? having "total" between ? and ?',
            $builder->toSql(),
        );
        $this->assertSame([2, [1, 2], [3, 4], 10, 20], $builder->getBindings());
    }

    public function testNestedWherePrewhereAndQualifyClosuresRejectInnerPrewhereOrQualifyCalls(): void
    {
        foreach ([
            fn (Builder $query) => $query->where(fn (Builder $nested) => $nested->prewhere('id', 1)),
            fn (Builder $query) => $query->prewhere(fn (Builder $nested) => $nested->prewhere('id', 1)),
            fn (Builder $query) => $query->qualify(fn (Builder $nested) => $nested->qualify('rank', 1)),
        ] as $case) {
            $builder = $this->builder()->from('events');

            try {
                $case($builder);
                $this->fail('Nested closures calling prewhere() or qualify() must throw.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('instead of prewhere() or qualify()', $exception->getMessage());
            }
        }
    }

    public function testJoinOptionsPreserveNativeJoinFactoriesAndBindingOrder(): void
    {
        $builder = $this->builder()->from('events')
            ->join('services', 'services.id', '=', 'events.service_id', type: 'left', strictness: JoinStrictness::Any, global: true)
            ->joinSub(
                fn (Builder $query) => $query->from('targets')->select('id')->where('tags', ['api']),
                'targets',
                'targets.id',
                '=',
                'events.id',
                strictness: JoinStrictness::All,
            )
            ->leftJoinWhere('tenants', 'tenants.active', '=', true);

        $this->assertSame(
            'select * from "events" global left any join "services" on "services"."id" = "events"."service_id"'
            . ' inner all join (select "id" from "targets" where "tags" = ?) as "targets" on "targets"."id" = "events"."id"'
            . ' left join "tenants" on "tenants"."active" = ?',
            $builder->toSql(),
        );
        $this->assertSame([['api'], true], $builder->getBindings());
        $this->assertContainsOnlyInstancesOf(JoinClause::class, $builder->joins);
    }

    #[DataProvider('invalidModifiers')]
    public function testInvalidAnalyticalModifiersFailBeforeExecution(string $method, array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->{$method}(...$arguments);
    }

    /**
     * Cover malformed numeric and empty-clause inputs.
     */
    public static function invalidModifiers(): iterable
    {
        yield 'negative sample' => ['sample', [-1]];
        yield 'infinite sample' => ['sample', [INF]];
        yield 'NaN sample' => ['sample', [NAN]];
        yield 'negative sample offset' => ['sample', [0.1, -0.1]];
        yield 'large sample offset' => ['sample', [0.1, 2]];
        yield 'NaN sample offset' => ['sample', [0.1, NAN]];
        yield 'negative limit' => ['limitBy', [-1, 'tenant_id']];
        yield 'negative limit offset' => ['limitBy', [1, 'tenant_id', -1]];
        yield 'missing limit columns' => ['limitBy', [1, []]];
        yield 'missing grouping sets' => ['groupByGroupingSets', [[]]];
    }

    /**
     * Build a real query without a network connection.
     */
    protected function builder(): Builder
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');

        return new Builder($connection, new Grammar($connection), new Processor);
    }
}
