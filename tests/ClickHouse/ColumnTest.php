<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Error;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Tests\TestCase;

class ColumnTest extends TestCase
{
    public function testColumnRetainsItsExactNameAndDeclaredType(): void
    {
        $type = Type::parse('Nested(id UInt64, point Point)');
        $column = new Column('event.details', $type);

        $this->assertSame('event.details', $column->name);
        $this->assertSame($type, $column->type);
        $this->assertSame('Nested(id UInt64, point Point)', (string) $column->type);
    }

    public function testColumnMetadataCannotBeReplaced(): void
    {
        $column = new Column('id', Type::uint64());

        $this->expectException(Error::class);

        $column->type = Type::string();
    }
}
