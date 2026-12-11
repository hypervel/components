<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Query\Summary;
use Hypervel\Tests\TestCase;

use function array_values;
use function get_object_vars;

class SummaryTest extends TestCase
{
    public function testMissingSummaryCountersStartAtZero(): void
    {
        $this->assertSame([
            'readRows' => 0,
            'readBytes' => 0,
            'writtenRows' => 0,
            'writtenBytes' => 0,
            'totalRowsToRead' => 0,
            'resultRows' => 0,
            'resultBytes' => 0,
            'elapsedNanoseconds' => 0,
            'memoryUsage' => 0,
        ], get_object_vars(new Summary));
    }

    public function testSummaryRetainsExactCountersWithoutInferringWrittenRows(): void
    {
        $summary = new Summary(
            readRows: 12,
            readBytes: 1200,
            writtenBytes: 200,
            totalRowsToRead: 20,
            resultRows: 8,
            resultBytes: 800,
            elapsedNanoseconds: PHP_INT_MAX,
            memoryUsage: 4096,
        );

        $this->assertSame([12, 1200, 0, 200, 20, 8, 800, PHP_INT_MAX, 4096], array_values(get_object_vars($summary)));
    }
}
