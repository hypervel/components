<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Query\Processors\PostgresProcessor;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class DatabasePostgresProcessorTest extends TestCase
{
    public function testProcessColumns(): void
    {
        $processor = new PostgresProcessor;

        $listing = [
            ['name' => 'id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => '', 'nullable' => true, 'default' => "nextval('employee_id_seq'::regclass)", 'comment' => '', 'generated' => false],
            ['name' => 'name', 'type_name' => 'varchar', 'type' => 'character varying(100)', 'collation' => 'collate', 'nullable' => false, 'default' => '', 'comment' => 'foo', 'generated' => false],
            ['name' => 'balance', 'type_name' => 'numeric', 'type' => 'numeric(8,2)', 'collation' => '', 'nullable' => true, 'default' => '4', 'comment' => 'NULL', 'generated' => false],
            ['name' => 'birth_date', 'type_name' => 'timestamp', 'type' => 'timestamp(6) without time zone', 'collation' => '', 'nullable' => false, 'default' => '', 'comment' => '', 'generated' => false],
            ['name' => 'always_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => false, 'default' => null, 'comment' => null, 'generated' => '', 'identity' => 'a'],
            ['name' => 'default_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => false, 'default' => null, 'comment' => null, 'generated' => '', 'identity' => 'd'],
            ['name' => 'plain_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => true, 'default' => null, 'comment' => null, 'generated' => '', 'identity' => ''],
        ];
        $expected = [
            ['name' => 'id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => '', 'nullable' => true, 'default' => "nextval('employee_id_seq'::regclass)", 'default_literal' => null, 'auto_increment' => true, 'comment' => '', 'generation' => null],
            ['name' => 'name', 'type_name' => 'varchar', 'type' => 'character varying(100)', 'collation' => 'collate', 'nullable' => false, 'default' => '', 'default_literal' => null, 'auto_increment' => false, 'comment' => 'foo', 'generation' => null],
            ['name' => 'balance', 'type_name' => 'numeric', 'type' => 'numeric(8,2)', 'collation' => '', 'nullable' => true, 'default' => '4', 'default_literal' => '4', 'auto_increment' => false, 'comment' => 'NULL', 'generation' => null],
            ['name' => 'birth_date', 'type_name' => 'timestamp', 'type' => 'timestamp(6) without time zone', 'collation' => '', 'nullable' => false, 'default' => '', 'default_literal' => null, 'auto_increment' => false, 'comment' => '', 'generation' => null],
            ['name' => 'always_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => false, 'default' => null, 'default_literal' => null, 'auto_increment' => true, 'comment' => null, 'generation' => null],
            ['name' => 'default_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => false, 'default' => null, 'default_literal' => null, 'auto_increment' => true, 'comment' => null, 'generation' => null],
            ['name' => 'plain_id', 'type_name' => 'int4', 'type' => 'integer', 'collation' => null, 'nullable' => true, 'default' => null, 'default_literal' => null, 'auto_increment' => false, 'comment' => null, 'generation' => null],
        ];

        $this->assertEquals($expected, $processor->processColumns($listing));

        // convert listing to objects to simulate PDO::FETCH_CLASS
        foreach ($listing as &$row) {
            $row = (object) $row;
        }

        $this->assertEquals($expected, $processor->processColumns($listing));
    }

    #[TestWith(['0', '0', 'int4'])]
    #[TestWith(['1.50', '1.50', 'numeric'])]
    #[TestWith(["'-1'::integer", '-1', 'int4'])]
    #[TestWith(['2.6', null, 'int4'])]
    #[TestWith(["'-1.5'::numeric", '-1.5', 'numeric'])]
    #[TestWith(["'1.2345678'::real", null, 'numeric'])]
    #[TestWith(['true', 'true', 'bool'])]
    #[TestWith(["'pending'::character varying", 'pending'])]
    #[TestWith(["'it''s'::character varying", "it's"])]
    #[TestWith(["'a\\b'::text", null, 'text'])]
    #[TestWith(["'0.5'::double precision", null, 'float8'])]
    #[TestWith(["'abc  '::bpchar", null, 'text'])]
    #[TestWith(["'x'::bpchar", 'x', 'bpchar'])]
    #[TestWith(["'{}'::text[]", null, '_text'])]
    #[TestWith(["'active'::public.status", null, 'status'])]
    #[TestWith(["'thing'::character varying(3)", null, 'text'])]
    #[TestWith(["E'a\\nb'::text", null])]
    #[TestWith(['CURRENT_TIMESTAMP', null])]
    #[TestWith(["nextval('flights_id_seq'::regclass)", null])]
    #[TestWith(["('a'::text || 'b'::text)", null])]
    #[TestWith(["'a'::text || 'b'::text", null, 'text'])]
    #[TestWith(["lower('ABC'::text)", null])]
    // A bytea default is reported in hex notation, not as its value.
    #[TestWith(["'\\x0102'::bytea", null, 'bytea'])]
    public function testColumnDefaultLiteral(string $default, ?string $literal, string $typeName = 'varchar'): void
    {
        $columns = (new PostgresProcessor)->processColumns([
            ['name' => 'value', 'type_name' => $typeName, 'type' => $typeName, 'collation' => null, 'nullable' => false, 'default' => $default, 'comment' => null, 'generated' => ''],
        ]);

        $this->assertSame($literal, $columns[0]['default_literal']);
    }

    public function testProcessIndexesIncludesPartialMetadata(): void
    {
        $processor = new PostgresProcessor;

        $this->assertSame([
            [
                'name' => 'users_active_index',
                'columns' => ['account_id', 'archived_at'],
                'key_columns' => ['account_id', 'archived_at'],
                'type' => 'btree',
                'unique' => false,
                'primary' => false,
                'partial' => true,
            ],
            [
                'name' => 'users_pkey',
                'columns' => ['id'],
                'key_columns' => ['id'],
                'type' => 'btree',
                'unique' => true,
                'primary' => true,
                'partial' => false,
            ],
        ], $processor->processIndexes([
            ['name' => 'Users_Active_Index', 'column_name' => 'account_id', 'type' => 'BTREE', 'unique' => false, 'primary' => false, 'partial' => true],
            ['name' => 'Users_Active_Index', 'column_name' => 'archived_at', 'type' => 'BTREE', 'unique' => false, 'primary' => false, 'partial' => true],
            ['name' => 'Users_PKey', 'column_name' => 'id', 'type' => 'BTREE', 'unique' => true, 'primary' => true, 'partial' => false],
        ]));
    }

    public function testIndexKeysPreserveCommasAndExpressionPositions(): void
    {
        $processor = new PostgresProcessor;
        $metadata = ['type' => 'BTREE', 'unique' => true, 'primary' => false, 'partial' => false];
        $indexes = $processor->processIndexes([
            (object) ($metadata + ['name' => 'mixed', 'column_name' => 'tenant,id']),
            (object) ($metadata + ['name' => 'mixed', 'column_name' => null]),
            (object) ($metadata + ['name' => 'plain', 'column_name' => 'tenant,id']),
        ]);

        $this->assertSame([], $indexes[0]['columns']);
        $this->assertSame(['tenant,id', null], $indexes[0]['key_columns']);
        $this->assertSame(['tenant,id'], $indexes[1]['columns']);
    }

    public function testForeignKeyPairsPreserveNamesAndOrder(): void
    {
        $processor = new PostgresProcessor;
        $metadata = ['name' => 'parent_fk', 'foreign_schema' => 'public', 'foreign_table' => 'parents', 'on_update' => 'c', 'on_delete' => 'r'];

        $this->assertSame([
            ['name' => 'parent_fk', 'columns' => ['tenant,id', 'parent_id'], 'foreign_schema' => 'public', 'foreign_table' => 'parents', 'foreign_columns' => ['tenant,id', 'id'], 'on_update' => 'cascade', 'on_delete' => 'restrict'],
        ], $processor->processForeignKeys([
            $metadata + ['column_name' => 'tenant,id', 'foreign_column_name' => 'tenant,id'],
            $metadata + ['column_name' => 'parent_id', 'foreign_column_name' => 'id'],
        ]));
    }
}
