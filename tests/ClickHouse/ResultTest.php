<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use RuntimeException;

class ResultTest extends TestCase
{
    public function testEmptyResultsHaveEmptyMetadataWithoutInventedTotals(): void
    {
        $rows = new Collection;
        $result = new Result($rows, [], 'empty-query');

        $this->assertSame($rows, $result->rows());
        $this->assertSame([], $result->columns());
        $this->assertSame('empty-query', $result->queryId());
        $this->assertNull($result->totals());
        $this->assertNull($result->extremes());
        $this->assertNull($result->rowsBeforeLimitAtLeast());
        $this->assertEquals(new Progress, $result->progress());
        $this->assertEquals(new Summary, $result->summary());
    }

    public function testTransformingRowsRetainsMetadataAndTheReplacementCollection(): void
    {
        $rows = new Collection([(object) ['id' => '18446744073709551615']]);
        $columns = [new Column('id', Type::uint64())];
        $totals = (object) ['id' => '0'];
        $extremes = new Extremes((object) ['id' => '1'], (object) ['id' => '18446744073709551615']);
        $progress = new Progress(readRows: 12);
        $summary = new Summary(readRows: 12, resultRows: 1);
        $result = new Result($rows, $columns, 'query-identifier', $totals, $extremes, $progress, $summary, 0);
        $models = new ClickHouseResultModelCollection(['event' => new ClickHouseResultModel(['id' => '18446744073709551615'])]);
        $calls = 0;

        $mapped = $result->mapRows(function (Collection $received) use ($rows, $models, &$calls): Collection {
            ++$calls;
            $this->assertSame($rows, $received);

            return $models;
        });

        $this->assertSame(1, $calls);
        $this->assertNotSame($result, $mapped);
        $this->assertSame($rows, $result->rows());
        $this->assertSame($models, $mapped->rows());
        $this->assertSame(['event'], $mapped->rows()->keys()->all());
        $this->assertSame($columns, $mapped->columns());
        $this->assertSame($totals, $mapped->totals());
        $this->assertSame($extremes, $mapped->extremes());
        $this->assertSame($progress, $mapped->progress());
        $this->assertSame($summary, $mapped->summary());
        $this->assertSame(0, $mapped->rowsBeforeLimitAtLeast());
        $this->assertSame('query-identifier', $mapped->queryId());
    }

    public function testTheCollectionTransformRunsForEmptyResults(): void
    {
        $result = new Result(new Collection, [], 'empty-query');
        $models = new ClickHouseResultModelCollection;

        $mapped = $result->mapRows(function (Collection $rows) use ($models): Collection {
            $this->assertTrue($rows->isEmpty());

            return $models;
        });

        $this->assertSame($models, $mapped->rows());
    }

    public function testTransformExceptionsPropagateUnchanged(): void
    {
        $result = new Result(new Collection, [], 'query-identifier');
        $exception = new RuntimeException('Application mapping failed.');

        $this->expectExceptionObject($exception);

        $result->mapRows(static fn () => throw $exception);
    }
}

class ClickHouseResultModel extends Model
{
    protected array $guarded = [];
}

class ClickHouseResultModelCollection extends EloquentCollection
{
}
