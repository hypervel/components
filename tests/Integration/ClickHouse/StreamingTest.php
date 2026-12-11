<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function strtolower;
use function usleep;

class StreamingTest extends TestCase
{
    #[DataProvider('rowStreams')]
    public function testOneMillionRowsStayWithinABoundedClientMemoryBudget(string $method): void
    {
        $connection = ClickHouse::connection();
        $connection->scalar('SELECT 1');
        $query = $connection->query()->fromRaw('numbers(1000000)')->selectRaw("number, repeat('x', 64) as payload")->timeout(30);
        $baseline = memory_get_usage(true);
        memory_reset_peak_usage();
        $rows = $query->{$method}();
        $count = 0;
        $sum = 0;

        try {
            foreach ($rows as $row) {
                ++$count;
                $sum += (int) $row->number;

                if ($count % 100_000 === 0) {
                    usleep(1_000);
                }
            }

            $this->assertSame(1_000_000, $count);
            $this->assertSame(499_999_500_000, $sum);
            $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);

            if ($method === 'stream') {
                $this->assertTrue($rows->completed());
                $this->assertSame(['number', 'payload'], array_column($rows->columns(), 'name'));
            }
        } finally {
            if ($method === 'stream') {
                $rows->close();
            }

            unset($rows);
        }

        $this->assertSame(42, $connection->scalar('SELECT 42'));
    }

    public static function rowStreams(): iterable
    {
        yield ['stream'];
        yield ['cursor'];
    }

    public function testClosingARetainedStreamCancelsItsNativeQueryAndLeavesTheConnectionUsable(): void
    {
        $connection = ClickHouse::connection();
        $id = 'stream_' . strtolower(Str::random(16));
        $stream = $connection->query()->fromRaw('numbers(1000000000)')->select('number')->queryId($id)->timeout(10)->stream();

        try {
            foreach ($stream as $row) {
                $this->assertSame('0', $row->number);

                break;
            }
        } finally {
            $stream->close();
        }

        $this->assertFalse($stream->completed());
        // ASYNC cancellation marks the query before its server-side cleanup finishes.
        $this->assertSame(0, $connection->table('system.processes')->useWritePdo()
            ->where('query_id', $id)->where('is_cancelled', 0)->count());
        $this->assertTrue($connection->cancelQuery('absent_' . strtolower(Str::random(16))));
        $this->assertSame(42, $connection->scalar('SELECT 42'));
    }

    public function testLargeGeneratorUploadUsesBoundedMemoryAndRetainsEveryRow(): void
    {
        $connection = ClickHouse::connection();
        $table = 'stream_upload_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label String) ENGINE = MergeTree ORDER BY id");
            $baseline = memory_get_usage(true);
            memory_reset_peak_usage();
            $rows = (static function (): Generator {
                for ($id = 0; $id < 200_000; ++$id) {
                    yield ['id' => $id, 'label' => 'row-' . $id];
                }
            })();
            $result = $connection->table($table)->timeout(30)->insertRows($rows, ['id', 'label'], InsertOptions::make()->synchronous());
            $this->assertTrue($result->waited());
            $this->assertFalse($result->retried());
            $this->assertSame(200_000, $result->summary()->writtenRows);
            $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
            $this->assertSame(200_000, $connection->table($table)->count());
            $this->assertSame('row-199999', $connection->table($table)->where('id', 199999)->value('label'));
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
