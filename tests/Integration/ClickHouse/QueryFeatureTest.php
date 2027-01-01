<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Eloquent\Builder as EloquentBuilder;
use Hypervel\ClickHouse\Eloquent\Model;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Database\Query\Expression;
use Hypervel\Pagination\Cursor;
use Hypervel\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use UnitEnum;

use function array_push;
use function array_slice;
use function count;
use function strtolower;

class QueryFeatureTest extends TestCase
{
    public function testFinalSampleAndPrewhereUseNativeTableSemantics(): void
    {
        $connection = ClickHouse::connection();
        $table = 'predicates_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, version UInt64, occurred_at DateTime64(6, 'UTC'), label Nullable(String)) ENGINE = ReplacingMergeTree(version) ORDER BY id SAMPLE BY id");
            $connection->table($table)->insertRows([
                ['id' => 1, 'version' => 1, 'occurred_at' => '2026-09-07 12:34:56.123456', 'label' => 'old'],
                ['id' => 1, 'version' => 2, 'occurred_at' => '2026-09-07 12:34:56.123456', 'label' => 'new'],
                ['id' => 2, 'version' => 1, 'occurred_at' => '2026-09-08 01:02:03.000000', 'label' => null],
            ], options: InsertOptions::make()->synchronous());

            $query = $connection->table($table)->final()->sample(1)->prewhereNested(static fn (Builder $query): Builder => $query
                ->whereIn('id', [1, 2])->whereBetween('version', [1, 2]))
                ->prewhereDate('occurred_at', '2026-09-07')->prewhereDay('occurred_at', 7)
                ->prewhereMonth('occurred_at', 9)->prewhereYear('occurred_at', 2026)
                ->prewhereTime('occurred_at', '12:34:56')->prewhereNotNull('label');
            $this->assertSame(['new'], $query->pluck('label')->all());
            $this->assertSame(['2'], $connection->table($table)->prewhereNull('label')->prewhereColumn('id', '>', 'version')->pluck('id')->all());
            $this->assertSame(['1'], $connection->table($table)->final()->prewhereNotBetween('id', [2, 3])->pluck('id')->all());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testArrayAndMapPredicatesAndArrayJoinsKeepCompositeBindings(): void
    {
        $connection = ClickHouse::connection();
        $source = $connection->query()->selectRaw("['production', 'web'] AS tags, map('host', 'one') AS labels, CAST([], 'Array(String)') AS missing");
        $query = $connection->query()->fromSub($source, 'events')
            ->where('tags', ['production', 'web'])->whereArrayContains('tags', 'web')
            ->whereArrayDoesntContain('tags', 'worker')->whereArrayContainsAll('tags', ['production', 'web'])
            ->whereArrayContainsAny('tags', ['unknown', 'web'])->whereArrayNotEmpty('tags')
            ->whereArrayEmpty('missing')->whereMapContainsKey('labels', 'host');
        $this->assertTrue($query->exists());
        $this->assertSame(['production', 'web'], $query->arrayJoin('tags', 'tag')->orderBy('tag')->pluck('tag')->all());
        $this->assertSame([''], $connection->query()->fromSub($source, 'events')->leftArrayJoin('missing', 'tag')->pluck('tag')->all());
        $this->assertSame(['1', '3'], $connection->query()->fromRaw('numbers(5)')->whereGlobalIn('number', [1, 3])->orderBy('number')->pluck('number')->all());
        $this->assertSame(['0', '2', '4'], $connection->query()->fromRaw('numbers(5)')->whereGlobalNotIn('number', [1, 3])->orderBy('number')->pluck('number')->all());
    }

    public function testOrdinaryRecursiveAndMaterializedExpressionsExecuteThroughOneBuilder(): void
    {
        $connection = ClickHouse::connection();
        $source = $connection->query()->fromRaw('numbers(5)')->where('number', '>', 1);
        $this->assertSame(['2', '3', '4'], $connection->table('selected')->withExpression('selected', $source)->orderBy('number')->pluck('number')->all());
        $this->assertSame(['2', '3', '4'], $connection->table('selected')->withMaterializedExpression('selected', $source)->orderBy('number')->pluck('number')->all());
        $recursive = $connection->query()->selectRaw('toUInt64(1) AS number')->unionAll(
            $connection->table('sequence')->selectRaw('number + 1 AS number')->where('sequence.number', '<', 4),
        );
        $this->assertSame(['1', '2', '3', '4'], $connection->table('sequence')->withRecursiveExpression('sequence', $recursive)->orderBy('number')->pluck('number')->all());
    }

    public function testGroupingRetainsTotalsExtremesAndNativeSubtotals(): void
    {
        $connection = ClickHouse::connection();
        $query = $connection->query()->fromRaw('numbers(6)')->selectRaw('number % 2 AS bucket, sum(number) AS amount');
        $result = (clone $query)->groupBy('bucket')->withTotals()->withExtremes()->orderBy('bucket')->result();
        $this->assertSame(['6', '9'], $result->rows()->pluck('amount')->all());
        $this->assertSame('15', $result->totals()->amount);
        $this->assertNotNull($result->extremes());
        $this->assertSame(2, $result->rows()->count());

        foreach (['groupByWithRollup', 'groupByWithCube'] as $method) {
            $rows = (clone $query)->{$method}('bucket')->get();
            $this->assertCount(3, $rows);
            $this->assertSame(['6', '9', '15'], $rows->pluck('amount')->sort(SORT_NUMERIC)->values()->all());
        }

        $sets = (clone $query)->groupByGroupingSets([['bucket'], []])->get();
        $this->assertSame(['6', '9', '15'], $sets->pluck('amount')->sort(SORT_NUMERIC)->values()->all());
    }

    public function testPaginationRetainsTheEmptyGroupingSetWhenItsAggregateIsPruned(): void
    {
        $query = ClickHouse::connection()->query()->fromRaw('numbers(6)')
            ->selectRaw('number % 2 AS bucket, sum(number) AS amount')
            ->groupByGroupingSets([['bucket'], []]);

        $this->assertCount(3, $query->get());
        $this->assertSame(3, $query->getCountForPagination());
    }

    public function testQualifyAndLimitByPaginationCountTheSelectedRows(): void
    {
        $connection = ClickHouse::connection();
        $query = $connection->query()->fromRaw('numbers(6)')->selectRaw('number, number % 2 AS bucket, row_number() OVER (PARTITION BY number % 2 ORDER BY number) AS position')
            ->qualifyBetween('position', [1, 2])->orderBy('number');
        $this->assertSame(['0', '1', '2', '3'], $query->get()->pluck('number')->all());
        $this->assertSame(4, $query->getCountForPagination());
        $limited = $connection->query()->fromRaw('numbers(6)')->selectRaw('number, number % 2 AS bucket')->orderBy('number')->limitBy(1, 'bucket', 1);
        $this->assertSame(['2', '3'], $limited->get()->pluck('number')->all());
        $this->assertSame(2, $limited->getCountForPagination());
    }

    #[TestWith(['qualify'])]
    #[TestWith(['limitBy'])]
    #[TestWith(['callbackLimitBy'])]
    public function testAnalyticalAggregatesReadTheSelectedRows(string $clause): void
    {
        $query = ClickHouse::connection()->query()->fromRaw('numbers(6)')
            ->selectRaw('number, number % 2 AS bucket, row_number() OVER (PARTITION BY number % 2 ORDER BY number) AS position')
            ->orderBy('number');

        match ($clause) {
            'qualify' => $query->qualify('position', 2),
            'limitBy' => $query->limitBy(1, 'bucket', 1),
            'callbackLimitBy' => $query->beforeQuery(static fn (Builder $query): Builder => $query->limitBy(1, 'bucket', 1)),
        };

        $this->assertSame(2, $query->count());
        $this->assertEquals(5, $query->sum('number'));
    }

    public function testKeysetPaginationPreservesQualifyAndLimitByMembership(): void
    {
        $connection = ClickHouse::connection();

        foreach (['qualify', 'limitBy', 'callbackLimitBy'] as $clause) {
            $query = function (bool $union = true) use ($connection, $clause): Builder {
                $member = $connection->query()->fromRaw('numbers(6)')
                    ->select('number')
                    ->selectRaw('number % 2 AS bucket, row_number() OVER (PARTITION BY number % 2 ORDER BY number) AS position')
                    ->orderByRaw('number + ?', [7])->orderBy('number');

                if ($clause === 'qualify') {
                    $member->qualify('position', 2);
                } elseif ($clause === 'limitBy') {
                    $member->limitBy(1, 'bucket', 1);
                } else {
                    $member->beforeQuery(static fn (Builder $query): Builder => $query->limitBy(1, 'bucket', 1));
                }

                if (! $union) {
                    return $member;
                }

                return $member->unionAll($connection->query()->fromRaw('numbers(8, 1)')->select('number')
                    ->selectRaw('toUInt64(0) AS bucket, toUInt64(1) AS position'))
                    ->orderBy('number');
            };

            $first = $query()->cursorPaginate(1);
            $this->assertSame(['2'], $first->pluck('number')->all(), $clause);
            $second = $query()->cursorPaginate(1, cursor: $first->nextCursor());
            $this->assertSame(['3'], $second->pluck('number')->all(), $clause);
            $third = $query()->cursorPaginate(1, cursor: $second->nextCursor());
            $this->assertSame(['8'], $third->pluck('number')->all(), $clause);
            $this->assertSame([], $query()->cursorPaginate(1, cursor: new Cursor(['number' => 8]))->items(), $clause);

            // A cursor page compares named values, so it orders the bound expression through a selected alias.
            $orderedByAlias = static fn (): Builder => $query(false)->reorder()
                ->selectRaw('number + ? AS shifted', [7])->orderBy('shifted')->orderBy('number');
            $first = $orderedByAlias()->cursorPaginate(1);
            $second = $orderedByAlias()->cursorPaginate(1, cursor: $first->nextCursor());
            $this->assertSame(['2'], $first->pluck('number')->all(), $clause);
            $this->assertSame(['3'], $second->pluck('number')->all(), $clause);
            $this->assertSame(['2'], $orderedByAlias()->cursorPaginate(1, cursor: $second->previousCursor())->pluck('number')->all(), $clause);
            $this->assertSame([], $orderedByAlias()->cursorPaginate(1, cursor: new Cursor(['shifted' => 10, 'number' => 3]))->items(), $clause);

            $descending = [];
            $this->assertTrue($query(false)->chunkByIdDesc(1, function ($rows) use (&$descending): bool {
                array_push($descending, ...$rows->pluck('number')->all());

                return count($descending) < 3;
            }, 'number'));
            $this->assertSame(['3', '2'], $descending, $clause);
            $this->assertSame(['2', '3'], $query(false)->lazyById(1, 'number')->take(3)->pluck('number')->all(), $clause);
            $aliased = $query(false)->select('number as n')
                ->selectRaw('number % 2 AS bucket, row_number() OVER (PARTITION BY number % 2 ORDER BY number) AS position');
            $this->assertSame(['2', '3'], $aliased->lazyById(1, 'number', 'n')->take(3)->pluck('n')->all(), $clause);
            $this->assertSame(['3'], $query(false)->forPageAfterId(1, null, 'number')
                ->reorder('number', 'desc')->get()->pluck('number')->all(), $clause);
        }
    }

    public function testIdPagingKeepsClickHouseAliasResolutionForItsOrder(): void
    {
        $connection = ClickHouse::connection();
        $source = $connection->query()->fromRaw('numbers(4)')
            ->selectRaw('number + 1 AS id, (4 - number) * 10 AS name');
        $query = $connection->query()->fromSub($source, 'entries')->select('name as id')
            ->settings(['prefer_column_name_to_alias' => 0]);
        $visited = [];

        $this->assertTrue($query->chunkById(2, function ($rows) use (&$visited): bool {
            array_push($visited, ...$rows->pluck('id')->all());

            return count($visited) < 6;
        }));
        $this->assertSame([10, 20, 30, 40], $visited);
    }

    public function testFilledOrderingAndInterpolationRetainGeneratedRowsInCounts(): void
    {
        $query = ClickHouse::connection()->query()->fromRaw('numbers(6)')->selectRaw('number, number * 10 AS amount')
            ->whereRaw('number % 2 = ?', [0])->orderByWithFill('number', from: 0, to: 6, step: 1)->interpolate(['amount']);
        $this->assertSame(['0', '0', '20', '20', '40', '40'], $query->get()->pluck('amount')->all());
        $this->assertSame(6, $query->getCountForPagination());
        $this->assertSame(3, $query->count());
        $query->interpolate(['amount' => new Expression('amount + 1')]);
        $this->assertSame(['0', '1', '20', '21', '40', '41'], $query->get()->pluck('amount')->all());
    }

    #[TestWith(['limitBy', true])]
    #[TestWith(['qualify', true])]
    #[TestWith(['fill', true])]
    #[TestWith(['alias', false])]
    #[TestWith(['expressionAlias', false])]
    public function testLimitedIdIterationChecksTheSelectedOrderBeforeAnalyticalIsolation(string $shape, bool $conflicts): void
    {
        $connection = ClickHouse::connection();
        $query = $connection->query()->fromRaw('numbers(6)')->select('number')->selectRaw('10 - number AS score')->limit(3);
        $column = match ($shape) {
            'alias' => 'n',
            'expressionAlias' => 'amount',
            default => 'number',
        };
        match ($shape) {
            'limitBy' => $query->orderBy('score')->limitBy(1, 'number'),
            'qualify' => $query->selectRaw('row_number() OVER (PARTITION BY number ORDER BY number) AS position')
                ->orderBy('score')->qualify('position', 1),
            'fill' => $query->orderBy('score')->orderByWithFill('number', from: 0, to: 6),
            'alias' => $query->select('number as n')->orderBy('n'),
            'expressionAlias' => $query->selectRaw('number * 10 AS amount')->orderBy('amount'),
        };

        if ($shape === 'limitBy') {
            $this->assertSame(['3', '4', '5'], $connection->query()->fromSub(clone $query, 'ranked')
                ->lazyById(2, 'number')->pluck('number')->all());
        }
        if ($conflicts) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('fromSub()');
        }

        $this->assertSame(
            $shape === 'expressionAlias' ? ['0', '10', '20'] : ['0', '1', '2'],
            $query->lazyById(2, $column)->pluck($column)->all()
        );
    }

    #[TestWith([false, false], 'ascending fill')]
    #[TestWith([true, false], 'descending fill')]
    #[TestWith([false, true], 'ascending fill with a replacing scope')]
    #[TestWith([true, true], 'descending fill with a replacing scope')]
    public function testFilledResultsKeepCursorAndIdIterationConsistent(bool $descending, bool $scoped): void
    {
        $connection = ClickHouse::connection();
        $query = fn () => ($scoped
            ? (new FilledPagingModel)->newQuery()->withGlobalScope('replace', static fn (EloquentBuilder $builder) => $builder->reorder('number', $descending ? 'asc' : 'desc'))
            : $connection->query())->fromRaw('numbers(6)')->selectRaw('number, number * 10 AS amount')
            ->whereRaw('number % 2 = ?', [0])
            ->orderByWithFill('number', $descending ? 'desc' : 'asc', from: $descending ? 6 : 0, to: $descending ? 0 : 6, step: $descending ? -1 : 1)
            ->interpolate(['amount']);
        $rows = ($scoped ? $query()->withoutGlobalScope('replace') : $query())->get();
        $expected = $rows->map(static fn (object $row): array => [$row->number, $row->amount])->all();
        $first = $query()->cursorPaginate(3);
        $second = $query()->cursorPaginate(3, cursor: $first->nextCursor());
        $previous = $query()->cursorPaginate(3, cursor: $second->previousCursor());

        $this->assertSame(array_slice($expected, 0, 3), $first->map(static fn (object $row): array => [$row->number, $row->amount])->all());
        $this->assertSame(array_slice($expected, 3, 3), $second->map(static fn (object $row): array => [$row->number, $row->amount])->all());
        $this->assertSame(array_slice($expected, 0, 3), $previous->map(static fn (object $row): array => [$row->number, $row->amount])->all());
        $this->assertSame([], $query()->cursorPaginate(3, cursor: new Cursor(['number' => $rows->last()->number]))->items());

        $ids = [];
        $this->assertTrue($query()->chunkById(2, function ($chunk) use (&$ids): bool {
            array_push($ids, ...$chunk->pluck('number')->all());

            return count($ids) < 10;
        }, 'number'));
        $this->assertSame($rows->pluck('number')->sort(SORT_NUMERIC)->values()->all(), $ids);
        $iterated = $query()->lazyByIdDesc(2, 'number')->take(10)->collect();
        $this->assertSame($rows->pluck('number')->sortDesc(SORT_NUMERIC)->values()->all(), $iterated->pluck('number')->all());
        $this->assertSame($rows->sortByDesc('number', SORT_NUMERIC)->pluck('amount')->all(), $iterated->pluck('amount')->all());
    }

    #[TestWith([false, false], 'member fill')]
    #[TestWith([true, false], 'outer fill in an explicit subquery')]
    #[TestWith([false, true], 'member fill with a replacing scope')]
    public function testUnionFillCanBePagedAfterItsRowsAreGenerated(bool $outer, bool $scoped): void
    {
        $connection = ClickHouse::connection();
        $query = function () use ($connection, $outer, $scoped): Builder|EloquentBuilder {
            $first = ($scoped
                ? (new FilledPagingModel)->newQuery()->withGlobalScope('replace', static fn (EloquentBuilder $builder) => $builder->reorder('number', 'desc'))
                : $connection->query())->fromRaw('numbers(3)')->select('number')->selectRaw('number * 10 AS amount')
                ->whereRaw('number % 2 = ?', [0]);
            $second = $connection->query()->fromRaw('numbers(4, 1)')->select('number')->selectRaw('number * 10 AS amount');
            if ($outer) {
                $filled = $first->unionAll($second)->orderByWithFill('number', from: 0, to: 6)->interpolate(['amount']);

                return $connection->query()->fromSub($filled, 'filled')->orderBy('number');
            }

            return $first->orderByWithFill('number', from: 0, to: 4)->interpolate(['amount'])->unionAll($second)->orderBy('number');
        };
        $expected = $outer ? ['0', '1', '2', '3', '4', '5'] : ['0', '1', '2', '3', '4'];
        $first = $query()->cursorPaginate(3);
        $second = $query()->cursorPaginate(3, cursor: $first->nextCursor());

        $this->assertSame(array_slice($expected, 0, 3), $first->pluck('number')->all());
        $this->assertSame(array_slice($expected, 3, 3), $second->pluck('number')->all());
        $this->assertSame(['0', '0', '20'], $first->pluck('amount')->all());
        $this->assertSame($outer ? ['20', '40', '40'] : ['20', '40'], $second->pluck('amount')->all());
        $iterated = $query()->lazyById(2, 'number')->take(8)->collect();
        $this->assertSame($expected, $iterated->pluck('number')->all());
        $this->assertSame($outer ? ['0', '0', '20', '20', '40', '40'] : ['0', '0', '20', '20', '40'], $iterated->pluck('amount')->all());
    }

    public function testInterpolationAcceptsABoundConstantForGeneratedRows(): void
    {
        $query = ClickHouse::connection()->query()->fromRaw('numbers(6)')
            ->selectRaw('number, number * 10 AS amount')
            ->whereRaw('number % 2 = ?', [0])
            ->orderByWithFill('number', from: 0, to: 6, step: 1)
            ->interpolate(['amount' => 7]);

        $this->assertSame(['0', '7', '20', '7', '40', '7'], $query->get()->pluck('amount')->all());
        $this->assertSame(6, $query->getCountForPagination());
    }

    public function testSetOperationsRetainGlobalOrderingLimitsAndCounts(): void
    {
        $connection = ClickHouse::connection();

        foreach (['union' => ['0', '1', '2', '3'], 'unionAll' => ['0', '1', '2', '2', '3'], 'intersect' => ['2'], 'intersectAll' => ['2'], 'except' => ['0', '1'], 'exceptAll' => ['0', '1']] as $method => $expected) {
            $query = $connection->query()->fromRaw('numbers(3)')->{$method}($connection->query()->fromRaw('numbers(2, 2)'))->orderBy('number');
            $this->assertSame($expected, $query->pluck('number')->all(), $method);
            $this->assertSame(count($expected), $query->getCountForPagination(), $method);
            $this->assertSame(array_slice($expected, 1, 1), $query->offset(1)->limit(1)->pluck('number')->all(), $method);
        }
    }
}

class FilledPagingModel extends Model
{
    protected UnitEnum|string|null $connection = 'clickhouse';

    protected ?string $primaryKey = 'number';
}
