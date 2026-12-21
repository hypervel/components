<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Error;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\Tests\TestCase;

use function array_values;
use function get_object_vars;

class ProgressTest extends TestCase
{
    public function testProgressStartsWithZeroCounters(): void
    {
        $this->assertSame([
            'readRows' => 0,
            'readBytes' => 0,
            'totalRowsToRead' => 0,
            'writtenRows' => 0,
            'writtenBytes' => 0,
            'elapsedNanoseconds' => 0,
        ], get_object_vars(new Progress));
    }

    public function testProgressRetainsExactCumulativeCounters(): void
    {
        $progress = new Progress(
            readRows: 12,
            readBytes: 1200,
            totalRowsToRead: 20,
            writtenRows: 8,
            writtenBytes: 800,
            elapsedNanoseconds: PHP_INT_MAX,
        );

        $this->assertSame([12, 1200, 20, 8, 800, PHP_INT_MAX], array_values(get_object_vars($progress)));
    }

    public function testProgressSnapshotsCannotBeChanged(): void
    {
        $progress = new Progress(readRows: 12);

        $this->expectException(Error::class);

        $progress->readRows = 24;
    }
}
