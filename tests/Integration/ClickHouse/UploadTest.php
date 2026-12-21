<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Support\Str;

use function fseek;
use function fwrite;
use function hrtime;
use function strtolower;
use function usleep;

class UploadTest extends TestCase
{
    public function testRowAndRawUploadsWaitForVisibleNativeData(): void
    {
        $connection = ClickHouse::connection();
        $table = 'upload_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        $resource = fopen('php://temp', 'w+b');

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label String) ENGINE = Memory");
            $rows = (static function (): Generator {
                for ($id = 1; $id <= 2000; ++$id) {
                    yield ['label' => 'row-' . $id, 'id' => $id];
                }
            })();
            $result = $connection->table($table)->queryId('rows-' . $table)->insertRows($rows, ['id', 'label'], InsertOptions::make()->synchronous());
            $this->assertSame('rows-' . $table, $result->queryId());
            $this->assertTrue($result->waited());
            $this->assertFalse($result->retried());
            $this->assertSame(2000, $result->summary()->writtenRows);
            $this->assertSame(2000, $connection->table($table)->count());

            $awaited = $connection->table($table)->insertRows([['id' => 2001, 'label' => "binary\0\xff"]]);
            $this->assertTrue($awaited->waited());
            $this->assertSame("binary\0\xff", $connection->table($table)->where('id', 2001)->value('label'));

            fwrite($resource, "ignored\n2002,raw\n");
            fseek($resource, 8);
            $raw = $connection->table($table)->insertFormat($resource, 'CSV', ['id', 'label'], InsertOptions::make()->synchronous());
            $this->assertTrue($raw->waited());
            $this->assertSame(1, $raw->summary()->writtenRows);
            $this->assertIsResource($resource);
            $this->assertSame('raw', $connection->table($table)->where('id', 2002)->value('label'));
        } finally {
            fclose($resource);
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testInputOptionsAndAutomaticallySelectedMapPairsReachTheServer(): void
    {
        $connection = ClickHouse::connection();
        $table = 'upload_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, labels Map(Bool, String)) ENGINE = Memory");
            $labels = MapValue::fromPairs([[true, 'yes'], [false, 'no']]);
            $connection->table($table)->insertRows(
                [['id' => null, 'labels' => $labels, 'extra' => 'ignored']],
                options: InsertOptions::make()->synchronous()->nullAsDefault()->skipUnknownFields(),
            );
            $row = $connection->table($table)->first();
            $this->assertSame('0', $row->id);
            $this->assertSame($labels->pairs(), $row->labels->pairs());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testNulPrefixedColumnNamesRetainTheirInsertedValues(): void
    {
        $connection = ClickHouse::connection();
        $table = 'upload_' . strtolower(Str::random(16));
        $grammar = $connection->getQueryGrammar();
        $identifier = $grammar->wrapIdentifier($table);
        $column = "\0hidden";
        $columnSql = $grammar->wrapIdentifier($column);

        try {
            $connection->statement("CREATE TABLE {$identifier} ({$columnSql} UInt64, public UInt64) ENGINE = Memory");
            $connection->table($table)->insertRows([[$column => 42, 'public' => 1]], options: InsertOptions::make()->synchronous());

            $this->assertSame('42', $connection->table($table)->selectRaw("{$columnSql} AS preserved")->value('preserved'));
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testNoWaitReturnsTheAcceptanceIdAndDataFlushesIndependently(): void
    {
        $connection = ClickHouse::connection();
        $table = 'upload_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64) ENGINE = Memory");
            $id = $connection->table($table)->queryId('accepted-' . $table)->settings([
                'async_insert_use_adaptive_busy_timeout' => 0,
                'async_insert_busy_timeout_ms' => 10,
            ])->insertRowsWithoutWaiting([['id' => 42]]);
            $this->assertSame('accepted-' . $table, $id);
            $deadline = hrtime(true) + 5_000_000_000;

            do {
                $count = $connection->table($table)->count();

                if ($count === 1) {
                    break;
                }

                usleep(10_000);
            } while (hrtime(true) < $deadline);

            $this->assertSame(1, $count);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
