<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Query\Processors\MariaDbProcessor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class DatabaseMariaDbProcessorTest extends TestCase
{
    public function testProcessColumns(): void
    {
        $processor = new MariaDbProcessor;
        $listing = [
            ['name' => 'id', 'type_name' => 'bigint', 'type' => 'bigint', 'collation' => 'collate', 'nullable' => 'YES', 'default' => '', 'extra' => 'auto_increment', 'comment' => 'bar', 'expression' => null],
            ['name' => 'name', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => 'NO', 'default' => 'foo', 'extra' => '', 'comment' => '', 'expression' => null],
            ['name' => 'email', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => 'YES', 'default' => 'NULL', 'extra' => 'on update CURRENT_TIMESTAMP', 'comment' => 'NULL', 'expression' => null],
            ['name' => 'label', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => 'YES', 'default' => "'NULL'", 'extra' => '', 'comment' => '', 'expression' => null],
        ];
        $expected = [
            ['name' => 'id', 'type_name' => 'bigint', 'type' => 'bigint', 'collation' => 'collate', 'nullable' => true, 'default' => '', 'default_literal' => null, 'auto_increment' => true, 'comment' => 'bar', 'generation' => null],
            ['name' => 'name', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => false, 'default' => 'foo', 'default_literal' => null, 'auto_increment' => false, 'comment' => '', 'generation' => null],
            // MariaDB reports a nullable column with no default as the text NULL, and quotes a default of that word.
            ['name' => 'email', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => true, 'default' => null, 'default_literal' => null, 'auto_increment' => false, 'comment' => 'NULL', 'generation' => null],
            ['name' => 'label', 'type_name' => 'varchar', 'type' => 'varchar(100)', 'collation' => 'collate', 'nullable' => true, 'default' => "'NULL'", 'default_literal' => 'NULL', 'auto_increment' => false, 'comment' => '', 'generation' => null],
        ];
        $this->assertEquals($expected, $processor->processColumns($listing));

        // convert listing to objects to simulate PDO::FETCH_CLASS
        foreach ($listing as &$row) {
            $row = (object) $row;
        }

        $this->assertEquals($expected, $processor->processColumns($listing));
    }

    #[TestWith(["'pending'", 'pending'])]
    #[TestWith(["'it''s'", "it's"])]
    #[TestWith(["'a\\\\b'", 'a\b'])]
    #[TestWith(["''", ''])]
    #[TestWith(['5', '5'])]
    #[TestWith(['-1.50', '-1.50'])]
    // Any other backslash sequence is not unescaped, so the default is left as an expression.
    #[TestWith(["'a\\nb'", null])]
    #[TestWith(['uuid()', null])]
    #[TestWith(['current_timestamp()', null])]
    #[TestWith(['(1 + 1)', null])]
    #[TestWith(["concat('a','b')", null])]
    public function testALiteralDefaultIsToldFromAnExpression(string $default, ?string $literal): void
    {
        $columns = (new MariaDbProcessor)->processColumns([
            ['name' => 'value', 'type_name' => 'varchar', 'type' => 'varchar(255)', 'collation' => null, 'nullable' => 'NO', 'default' => $default, 'extra' => '', 'comment' => '', 'expression' => null],
        ]);

        $this->assertSame($literal, $columns[0]['default_literal']);
    }
}
