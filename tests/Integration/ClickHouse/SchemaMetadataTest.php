<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\Metadata\ColumnInfo;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Str;

use function array_column;
use function strtolower;

class SchemaMetadataTest extends TestCase
{
    public function testDeclaredColumnsRetainNativeModifiersWithConflictingDescriptionDefaults(): void
    {
        $connection = ClickHouse::connection();
        $table = 'columns_' . strtolower(Str::random(16));
        $physicalTable = 'meta_' . $table;
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($physicalTable);

        try {
            $connection->statement("CREATE TABLE {$identifier} (
                id UInt64,
                labels Map(String, Array(UInt64)) DEFAULT map() COMMENT 'labels' CODEC(ZSTD(3)),
                expires_at DateTime TTL expires_at + INTERVAL 1 YEAR,
                derived UInt64 MATERIALIZED id + 1,
                computed UInt64 ALIAS id + 2,
                input UInt64 EPHEMERAL id + 3
            ) ENGINE = MergeTree ORDER BY id");
            $connection->setTablePrefix('meta_');
            $connection->enableQueryLog();
            $columns = $connection->getSchemaBuilder()->describeColumns($table);

            $this->assertSame(['id', 'labels', 'expires_at', 'derived', 'computed', 'input'], array_column($columns, 'name'));
            $this->assertInstanceOf(ColumnInfo::class, $columns[1]);
            $this->assertSame('Map(String, Array(UInt64))', (string) $columns[1]->type);
            $this->assertSame('DEFAULT', $columns[1]->defaultKind);
            $this->assertSame('map()', $columns[1]->defaultExpression);
            $this->assertSame('labels', $columns[1]->comment);
            $this->assertSame('ZSTD(3)', $columns[1]->codec);
            $this->assertSame('expires_at + toIntervalYear(1)', $columns[2]->ttl);
            $this->assertSame(['', 'DEFAULT', '', 'MATERIALIZED', 'ALIAS', 'EPHEMERAL'], array_column($columns, 'defaultKind'));
            $this->assertCount(1, $connection->getQueryLog());

            $connection->statement("ALTER TABLE {$identifier} MODIFY COLUMN labels REMOVE COMMENT");
            $updated = $connection->getSchemaBuilder()->describeColumns($table);
            $this->assertSame('', $updated[1]->comment);
            $this->assertSame('labels', $columns[1]->comment);
            $this->assertCount(3, $connection->getQueryLog());
        } finally {
            $connection->setTablePrefix('');
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    /**
     * Verify metadata operations own the complete declared-column response shape.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.clickhouse.settings', [
            'describe_include_subcolumns' => 1,
            'describe_include_virtual_columns' => 1,
            'describe_compact_output' => 1,
            'describe_extend_object_types' => 1,
        ]);
    }
}
