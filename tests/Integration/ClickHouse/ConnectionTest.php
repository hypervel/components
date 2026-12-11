<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;

use function array_column;
use function array_map;
use function bin2hex;
use function implode;
use function iterator_to_array;
use function range;
use function strtolower;
use function strtoupper;
use function version_compare;

class ConnectionTest extends TestCase
{
    public function testNativeConnectionUsesTheIsolatedDatabaseThroughBothFacades(): void
    {
        $connection = ClickHouse::connection();
        $this->assertSame(DB::connection('clickhouse'), $connection);
        $this->assertTrue(version_compare($connection->getServerVersion(), '26.11', '>='));
        $database = config('database.connections.clickhouse.database');
        $this->assertSame($database, $connection->scalar('SELECT currentDatabase()'));
        $this->assertSame($database, $connection->scalar('SELECT currentDatabase()', useReadPdo: false));
        $this->assertArrayNotHasKey('url', config('database.connections.clickhouse'));
        $this->assertArrayNotHasKey('url', config('database.connections.clickhouse_bootstrap'));

        $token = env('TEST_TOKEN');
        $expected = $token !== null && empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])
            ? $this->parallelTestDatabase($this->clickHouseTestDatabase, (string) $token)
            : $this->clickHouseTestDatabase;
        $this->assertSame($expected, $database);
        $this->assertTrue($connection->ping());
    }

    public function testRepeatedDatabasePreparationDoesNotIssueMoreQueries(): void
    {
        $connections = [DB::connection('clickhouse_bootstrap'), ClickHouse::connection()];

        foreach ($connections as $connection) {
            $connection->enableQueryLog();
        }

        try {
            $this->ensureParallelDatabaseExists();
            $this->prepareClickHouseDatabase();
            $this->ensureParallelDatabaseExists();

            foreach ($connections as $connection) {
                $this->assertSame([], $connection->getQueryLog());
            }
        } finally {
            foreach ($connections as $connection) {
                $connection->disableQueryLog();
            }
        }
    }

    public function testFiniteInsertAndAllReadSurfacesPreserveNativeCompositeValues(): void
    {
        $connection = ClickHouse::connection();
        $table = 'connection_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        $occurredAt = CarbonImmutable::parse('2026-09-07 12:34:56.123456', 'UTC');
        $map = MapValue::fromPairs([[42, 'first'], [42, 'second']]);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, tags Array(String), labels Map(Int64, String), occurred_at DateTime64(6, 'UTC')) ENGINE = Memory");
            $this->assertTrue($connection->getSchemaBuilder()->hasTable($table));
            $this->assertTrue($connection->table($table)->insert([
                ['tags' => ['api', 'worker'], 'id' => '18446744073709551615', 'labels' => $map, 'occurred_at' => $occurredAt],
            ]));
            $query = $connection->table($table)->where('tags', ['api', 'worker'])->where('occurred_at', $occurredAt);
            $result = $query->result();
            $this->assertCount(1, $result->rows());
            $row = $result->rows()->first();
            $this->assertSame('18446744073709551615', $row->id);
            $this->assertSame(['api', 'worker'], $row->tags);
            $this->assertSame($map->pairs(), $row->labels->pairs());
            $this->assertSame('2026-09-07 12:34:56.123456', $row->occurred_at);
            $this->assertSame(['id', 'tags', 'labels', 'occurred_at'], array_column($result->columns(), 'name'));
            $this->assertSame($row->id, $query->get()->first()->id);
            $stream = $query->stream();
            $this->assertSame([$row->id], array_column(iterator_to_array($stream), 'id'));
            $this->assertTrue($stream->completed());
            $this->assertSame([$row->id], $query->cursor()->pluck('id')->all());
            $raw = $query->select('id')->streamFormat('TabSeparated');
            $this->assertSame($row->id . "\n", implode('', iterator_to_array($raw)));
            $this->assertTrue($raw->completed());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }

        $this->assertFalse($connection->getSchemaBuilder()->hasTable($table));
    }

    public function testExternalRowsUseTheNativeMultipartQueryPath(): void
    {
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64', 'label' => 'String'], [
            ['id' => 42, 'label' => 'api'],
            ['id' => 43, 'label' => 'worker'],
        ]);
        $result = ClickHouse::table('targets')->externalTable($table)->where('id', '>', 42)->result();
        $this->assertCount(1, $result->rows());
        $this->assertSame('43', $result->rows()->first()->id);
        $this->assertSame('worker', $result->rows()->first()->label);
        $this->assertSame(['id', 'label'], array_column($result->columns(), 'name'));
    }

    public function testEscapedSqlLiteralsRoundTripEveryByte(): void
    {
        $connection = ClickHouse::connection();
        $value = implode('', array_map(chr(...), range(0, 255)));
        $literal = $connection->escape($value, binary: true);

        $this->assertSame(strtoupper(bin2hex($value)), $connection->scalar("SELECT hex({$literal})"));
        $sql = $connection->query()->selectRaw('hex(?)', [$value])->toRawSql();
        $this->assertSame(strtoupper(bin2hex($value)), $connection->scalar($sql));
    }

    public function testSessionKeepsTemporaryTablesOnTheSameNativeConnection(): void
    {
        ClickHouse::session(function (Connection $connection): void {
            $table = 'session_' . strtolower(Str::random(16));
            $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

            try {
                $connection->statement("CREATE TEMPORARY TABLE {$identifier} (id UInt64) ENGINE = Memory");
                $this->assertTrue($connection->table($table)->insert(['id' => 42]));
                $this->assertSame('42', $connection->session(static fn (Connection $connection): mixed => $connection->table($table)->value('id')));
            } finally {
                $connection->statement("DROP TABLE IF EXISTS {$identifier}");
            }
        });

        $this->assertSame(1, ClickHouse::scalar('SELECT 1'));
    }
}
