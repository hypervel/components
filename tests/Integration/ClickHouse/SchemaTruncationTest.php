<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Support\Str;
use LogicException;

use function array_column;
use function array_map;
use function array_values;
use function count;
use function strtolower;

class SchemaTruncationTest extends TestCase
{
    public function testBulkResetClearsOwnedStorageAndMaterializedViewInnerRows(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $grammar = $connection->getQueryGrammar();
        $database = $connection->getDatabaseName();
        $prefix = 'truncate_' . strtolower(Str::random(16));
        $engines = [
            'tree' => 'MergeTree ORDER BY id',
            'memory' => 'Memory',
            'log' => 'Log',
            'set' => 'Set',
            'join' => 'Join(ANY, LEFT, id)',
            'rocks' => 'EmbeddedRocksDB PRIMARY KEY id',
            'file' => 'File(CSV)',
        ];
        $names = [];
        $view = $prefix . '_view';

        try {
            foreach ($engines as $suffix => $engine) {
                $name = $prefix . '.' . $suffix;
                $names[$suffix] = $name;
                $connection->unprepared('CREATE TABLE ' . $grammar->wrapIdentifier($name) . ' (id UInt64) ENGINE = ' . $engine);
            }

            $connection->unprepared('CREATE MATERIALIZED VIEW ' . $grammar->wrapIdentifier($view)
                . ' ENGINE = Memory AS SELECT id FROM ' . $grammar->wrapIdentifier($names['memory']));

            foreach ($names as $name) {
                $connection->insertResult('INSERT INTO ' . $grammar->wrapIdentifier($name) . ' VALUES (7)', insertOptions: InsertOptions::make()->synchronous());
            }

            $inner = $connection->scalar('SELECT target_table FROM system.tables WHERE database = ? AND name = ?', [$database, $view], false);
            $this->assertStringStartsWith('.inner_id.', $inner);
            $this->assertSame('1', $connection->scalar('SELECT count() FROM ' . $grammar->wrapIdentifier($view), [], false));
            $this->assertSame(1, $connection->scalar('SELECT toUInt64(7) IN ' . $grammar->wrapIdentifier($names['set']), [], false));
            $names['inner'] = $inner;
            $selected = array_map(static fn (string $name): string => $database . '.' . $name, array_values($names));
            $listed = array_column($schema->getTables($schema->getCurrentSchemaListing()), 'schema_qualified_name');

            foreach ($selected as $name) {
                $this->assertContains($name, $listed);
            }

            $connection->enableQueryLog();
            $schema->truncateTables($selected);
            $queries = $connection->getQueryLog();
            $connection->disableQueryLog();
            $this->assertCount(count($selected) + 1, $queries);

            foreach ($names as $kind => $name) {
                if ($kind === 'set') {
                    $this->assertSame(0, $connection->scalar('SELECT toUInt64(7) IN ' . $grammar->wrapIdentifier($name), [], false));
                } else {
                    $this->assertSame('0', $connection->scalar('SELECT count() FROM ' . $grammar->wrapIdentifier($name), [], false));
                }
            }

            $this->assertSame('0', $connection->scalar('SELECT count() FROM ' . $grammar->wrapIdentifier($view), [], false));
        } finally {
            $connection->disableQueryLog();
            $schema->dropIfExists($view);

            foreach ($names as $kind => $name) {
                if ($kind !== 'inner') {
                    $connection->unprepared('DROP TABLE IF EXISTS ' . $grammar->wrapIdentifier($name) . ' SYNC');
                }
            }
        }
    }

    public function testNonOwnedEnginesStayUsableAndKnownEmptyTablesNeedNoDdl(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $database = $connection->getDatabaseName();
        $prefix = 'truncate_' . strtolower(Str::random(16));
        $source = $prefix . '_source';
        $merge = $prefix . '_merge';
        $null = $prefix . '_null';
        $empty = $prefix . '_empty';

        try {
            $connection->unprepared("CREATE TABLE {$source} (id UInt64) ENGINE = Memory");
            $connection->unprepared("CREATE TABLE {$merge} (id UInt64) ENGINE = Merge(" . $connection->escape($database) . ", '^{$source}$')");
            $connection->unprepared("CREATE TABLE {$null} (id UInt64) ENGINE = Null");
            $connection->unprepared("CREATE TABLE {$empty} (id UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->insertResult("INSERT INTO {$source} VALUES (1)", insertOptions: InsertOptions::make()->synchronous());
            $connection->enableQueryLog();
            $schema->truncateTables([$database . '.' . $merge, $database . '.' . $null, $database . '.' . $empty]);
            $this->assertCount(1, $connection->getQueryLog());
            $connection->disableQueryLog();
            $this->assertSame('1', $connection->scalar("SELECT count() FROM {$merge}", [], false));
            $this->assertSame('0', $connection->scalar("SELECT count() FROM {$null}", [], false));
            $this->assertSame('0', $connection->scalar("SELECT count() FROM {$empty}", [], false));
        } finally {
            $connection->disableQueryLog();

            foreach ([$merge, $null, $empty, $source] as $name) {
                $schema->dropIfExists($name);
            }
        }
    }

    public function testBufferResetFailsWithoutClaimingItsRowsWereCleared(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder();
        $name = 'truncate_buffer_' . strtolower(Str::random(16));

        try {
            $connection->unprepared("CREATE TABLE {$name} (id UInt64) ENGINE = Buffer('', '', 1, 10000, 10000, 1000000, 1000000, 1000000, 1000000)");
            $connection->enableQueryLog();

            try {
                $schema->truncateTables([$connection->getDatabaseName() . '.' . $name]);
                $this->fail('A Buffer table cannot be reset by truncation.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('cannot truncate Buffer table', $exception->getMessage());
                $this->assertStringContainsString('exceptTables', $exception->getMessage());
            }

            $this->assertCount(1, $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $schema->dropIfExists($name);
        }
    }
}
