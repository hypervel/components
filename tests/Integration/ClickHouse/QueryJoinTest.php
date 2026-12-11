<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\JoinClause;
use Hypervel\ClickHouse\Query\JoinStrictness;

class QueryJoinTest extends TestCase
{
    public function testNativeJoinStrictnessAndGlobalSubqueriesPreserveTheirResults(): void
    {
        $connection = ClickHouse::connection();
        $right = $connection->query()->fromRaw('numbers(4)')->selectRaw('number % 2 AS key, number AS value');

        foreach ([JoinStrictness::All->value => 5, JoinStrictness::Any->value => 3, JoinStrictness::Semi->value => 2, JoinStrictness::Anti->value => 1] as $strictness => $count) {
            $rows = $connection->query()->fromRaw('numbers(3) AS targets')->select('targets.number')
                ->joinSub($right, 'reference', 'targets.number', '=', 'reference.key', type: 'left', strictness: JoinStrictness::from($strictness), global: true)
                ->orderBy('targets.number')->get();
            $this->assertCount($count, $rows, $strictness);

            if ($strictness === JoinStrictness::Anti->value) {
                $this->assertSame(['2'], $rows->pluck('number')->all());
            }
        }
    }

    public function testAsofJoinUsesTheNearestEarlierValue(): void
    {
        $connection = ClickHouse::connection();
        $left = $connection->query()->fromRaw('numbers(3)')->selectRaw('toUInt64(1) AS key, number * 2 + 1 AS moment');
        $right = $connection->query()->fromRaw('numbers(3)')->selectRaw('toUInt64(1) AS key, number * 2 AS moment');
        $rows = $connection->query()->fromSub($left, 'targets')->select(['targets.moment', 'reference.moment AS matched'])
            ->joinSub($right, 'reference', static fn (JoinClause $join): JoinClause => $join
                ->on('targets.key', '=', 'reference.key')->on('targets.moment', '>=', 'reference.moment'), type: 'left', strictness: JoinStrictness::Asof)
            ->orderBy('targets.moment')->get();
        $this->assertSame(['1', '3', '5'], $rows->pluck('moment')->all());
        $this->assertSame(['0', '2', '4'], $rows->pluck('matched')->all());
    }

    public function testGroupedJoinPredicatesKeepOneArrayOperandAndSubqueryBindingOrder(): void
    {
        $connection = ClickHouse::connection();
        $left = $connection->query()->selectRaw('? AS id, ? AS tags', [1, ['web', 'production']]);
        $right = $connection->query()->selectRaw('? AS id', [1]);
        $rows = $connection->query()->fromSub($left, 'targets')->select('targets.id')
            ->joinSub($right, 'reference', static fn (JoinClause $join): JoinClause => $join
                ->on('targets.id', '=', 'reference.id')->where(static fn (JoinClause $join): JoinClause => $join
                ->where('targets.tags', ['web', 'production'])))
            ->get();
        $this->assertSame([1], $rows->pluck('id')->all());
    }

    public function testFullAnyAndCrossJoinsRetainNativeSettingsAndSyntax(): void
    {
        $connection = ClickHouse::connection();
        $right = $connection->query()->fromRaw('numbers(1, 2)');
        $rows = $connection->query()->fromRaw('numbers(2) AS targets')->select(['targets.number AS target', 'reference.number AS reference'])
            ->joinSub($right, 'reference', 'targets.number', '=', 'reference.number', type: 'full outer', strictness: JoinStrictness::Any)
            ->settings(['any_join_distinct_right_table_keys' => 1])->get();
        $this->assertCount(3, $rows);
        $this->assertSame(6, $connection->query()->fromRaw('numbers(2) AS targets')
            ->crossJoinSub($connection->query()->fromRaw('numbers(3)'), 'reference')->count());
    }
}
