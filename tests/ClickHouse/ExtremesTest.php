<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Query\Extremes;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Tests\TestCase;

class ExtremesTest extends TestCase
{
    public function testExtremesRetainDecodedAggregateRowsWithoutProjection(): void
    {
        $minimum = (object) ['amount' => '0.000000001', 'tags' => MapValue::fromPairs([])];
        $maximum = (object) ['amount' => '18446744073709551615.123456789', 'tags' => MapValue::fromArray(['env' => 'production'])];
        $extremes = new Extremes($minimum, $maximum);

        $this->assertSame($minimum, $extremes->min);
        $this->assertSame($maximum, $extremes->max);
    }
}
