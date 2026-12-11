<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Hypervel\ClickHouse\Query\JoinClause;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class JoinClauseTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicRawAndGroupedPredicatesPreserveCompositeValues(): void
    {
        $tags = ['production', 'api'];
        $map = MapValue::fromPairs([['region', 'eu'], ['region', 'us']]);
        $tuple = Parameter::of(Type::tuple([Type::string(), Type::uint64()]), ['cpu', 42]);
        $join = $this->join()->where('events.tags', $tags)
            ->whereRaw('hasAny(events.tags, ?)', [$tags])
            ->on(function (JoinClause $conditions) use ($map, $tuple): void {
                $conditions->where('events.labels', $map)->orWhere('events.metric', $tuple);
            });

        $this->assertSame(
            'on "events"."tags" = ? and hasAny(events.tags, ?) and ("events"."labels" = ? or "events"."metric" = ?)',
            $join->getGrammar()->compileWheres($join)
        );
        $this->assertSame([$tags, $tags, $map, $tuple], $join->getBindings());
    }

    public function testNestedJoinFactoryKeepsCompositeBindingsInSqlOrder(): void
    {
        $join = $this->join()->where('events.tags', ['root'])
            ->join('targets', function (JoinClause $nested): void {
                $nested->on(function (JoinClause $conditions): void {
                    $conditions->on('events.id', '=', 'targets.id')
                        ->where('targets.tags', ['nested']);
                });
            });

        $this->assertInstanceOf(JoinClause::class, $join->joins[0]);
        $this->assertSame([['nested'], ['root']], $join->getBindings());
        $this->assertSame(
            'on ("events"."id" = "targets"."id" and "targets"."tags" = ?)',
            $join->getGrammar()->compileWheres($join->joins[0])
        );
    }

    public function testBindingListMethodsKeepTheirNativeContract(): void
    {
        $join = $this->join()->setBindings([['where']], 'where')
            ->addBinding([['having']], 'having')
            ->addBinding([['join']], 'join')
            ->addBinding(['first', 'second']);

        $this->assertSame([['join'], ['where'], 'first', 'second', ['having']], $join->getBindings());
        $this->assertSame([['where'], 'first', 'second'], $join->getRawBindings()['where']);
    }

    #[DataProvider('betweenMethods')]
    public function testRangeEndpointsRemainIndividualArrayOrTupleValues(string $method, string $clause): void
    {
        $lower = [1, 2];
        $upper = Parameter::of(Type::tuple([Type::uint64(), Type::uint64()]), [3, 4]);
        $join = $this->join()->{$method}('metric', new Collection(['lower' => $lower, 'upper' => $upper]));

        $this->assertSame([$lower, $upper], $join->getBindings());
        $this->assertStringContainsString($clause . ' "metric" between ? and ?', $join->toSql());
    }

    #[DataProvider('betweenMethods')]
    public function testGeneratorBoundsAreConsumedOnceAndExpressionsStayInline(string $method, string $clause): void
    {
        $iterations = 0;
        $bounds = (static function () use (&$iterations): iterable {
            ++$iterations;

            yield new Expression('[1, 2]');
            yield [3, 4];
        })();
        $join = $this->join()->{$method}('metric', $bounds, not: true);
        $sql = $join->toSql();

        $this->assertSame([[3, 4]], $join->getBindings());
        $this->assertStringContainsString($clause . ' "metric" not between [1, 2] and ?', $sql);
        $this->assertSame($sql, $join->toSql());
        $this->assertSame(1, $iterations);
    }

    #[DataProvider('betweenMethods')]
    public function testDatePeriodRetainsNativeDateValues(string $method, string $clause): void
    {
        $start = new DateTimeImmutable('2026-09-01T00:00:00Z');
        $end = new DateTimeImmutable('2026-09-03T00:00:00Z');
        $join = $this->join()->{$method}('occurred_at', new DatePeriod($start, new DateInterval('P1D'), $end));

        $this->assertEquals([$start, $end], $join->getBindings());
        $this->assertStringContainsString($clause . ' "occurred_at" between ? and ?', $join->toSql());
    }

    /**
     * Cover the distinct where and having range collectors.
     */
    public static function betweenMethods(): iterable
    {
        yield 'where' => ['whereBetween', 'on'];
        yield 'having' => ['havingBetween', 'having'];
    }

    public function testQueryableRangeColumnsKeepTheirBindingsBeforeTheEndpoints(): void
    {
        $join = $this->join();
        $query = (new Builder($join->getConnection(), $join->getGrammar(), $join->getProcessor()))
            ->select('metric')->from('thresholds')->where('tenant_id', 42);
        $join->whereBetween($query, [[1, 2], [3, 4]]);

        $this->assertSame([42, [1, 2], [3, 4]], $join->getBindings());
        $this->assertSame(
            'on (select "metric" from "thresholds" where "tenant_id" = ?) between ? and ?',
            $join->getGrammar()->compileWheres($join)
        );
    }

    public function testClosureRangeColumnKeepsBindingsBeforeCompositeEndpoints(): void
    {
        $calls = 0;
        $join = $this->join()->whereNotBetween(function (Builder $query) use (&$calls): void {
            ++$calls;
            $query->select('metric')->from('thresholds')->where('tenant_id', 42);
        }, [[1, 2], [3, 4]]);

        $this->assertSame([42, [1, 2], [3, 4]], $join->getBindings());
        $sql = $join->getGrammar()->compileWheres($join);
        $this->assertSame(
            'on (select "metric" from "thresholds" where "tenant_id" = ?) not between ? and ?',
            $sql
        );
        $this->assertSame($sql, $join->getGrammar()->compileWheres($join));
        $this->assertSame(1, $calls);
    }

    public function testValueBetweenAndHavingPreserveCompositeOperands(): void
    {
        $join = $this->join()->whereValueBetween([1, 2], ['lower', 'upper'])
            ->having('metric', [3, 4])->orHaving('metric', [5, 6]);

        $this->assertSame([[1, 2], [3, 4], [5, 6]], $join->getBindings());
        $this->assertSame(
            'select * on ? between "lower" and "upper" having "metric" = ? or "metric" = ?',
            $join->toSql()
        );
    }

    public function testWhereInRetainsItsPlaceholderListAndExpressionSupport(): void
    {
        $join = $this->join()->whereIn('id', [1, new Expression('2'), 3]);

        $this->assertSame([1, 3], $join->getBindings());
        $this->assertSame('on "id" in (?, 2, ?)', $join->getGrammar()->compileWheres($join));
    }

    public function testWhereInStillRejectsNestedArrays(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Nested arrays may not be passed to whereIn method.');

        $this->join()->whereIn('id', [[1, 2]]);
    }

    /**
     * Construct a native join without opening a database connection.
     */
    protected function join(): JoinClause
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('getDatabaseName')->returns('analytics');
        $builder = new Builder($connection, new Grammar($connection), new Processor);

        return new JoinClause($builder, 'inner', 'events');
    }
}
