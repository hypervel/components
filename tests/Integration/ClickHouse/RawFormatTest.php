<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

use function ftell;
use function fwrite;
use function md5;
use function rewind;
use function strlen;
use function strtolower;
use function strtoupper;

class RawFormatTest extends TestCase
{
    #[DataProvider('formats')]
    public function testNativeExportsRoundTripThroughCallerOwnedUploadResources(string $format): void
    {
        $connection = ClickHouse::connection();
        $name = 'raw_' . strtolower(Str::random(16));
        $source = $name . '_source';
        $target = $name . '_target';
        $grammar = $connection->getQueryGrammar();
        $sourceSql = $grammar->wrapIdentifier($source);
        $targetSql = $grammar->wrapIdentifier($target);
        $resource = fopen('php://temp', 'w+b');
        $rows = [
            ['id' => '18446744073709551615', 'label' => "café,\"quoted\"\nnext\tcolumn"],
            ['id' => 42, 'label' => 'plain'],
        ];

        try {
            $connection->statement("CREATE TABLE {$sourceSql} (id UInt64, label String) ENGINE = Memory");
            $connection->statement("CREATE TABLE {$targetSql} (id UInt64, label String) ENGINE = Memory");
            $connection->table($source)->insertRows($rows, options: InsertOptions::make()->synchronous());
            $query = $connection->table($source)->orderBy('id')->timeout(5);

            if ($format === 'Parquet') {
                $query->settings(['output_format_parquet_compression_method' => 'zstd']);
            }

            $stream = $query->streamFormat($format);

            try {
                foreach ($stream as $chunk) {
                    $this->assertSame(strlen($chunk), fwrite($resource, $chunk));
                }

                $this->assertTrue($stream->completed());
            } finally {
                $stream->close();
            }

            $length = ftell($resource);
            $this->assertGreaterThan(0, $length);
            rewind($resource);
            $result = $connection->table($target)->timeout(5)->insertFormat($resource, $format, ['id', 'label'], InsertOptions::make()->synchronous());
            $this->assertTrue($result->waited());
            $this->assertFalse($result->retried());
            $this->assertSame(2, $result->summary()->writtenRows);
            $this->assertIsResource($resource);
            $this->assertSame($length, ftell($resource));
            $this->assertSame(['42', $rows[0]['id']], $connection->table($target)->orderBy('id')->pluck('id')->all());
            $this->assertSame($rows[0]['label'], $connection->table($target)->where('id', $rows[0]['id'])->value('label'));
        } finally {
            fclose($resource);

            try {
                $connection->statement("DROP TABLE IF EXISTS {$sourceSql} SYNC");
            } finally {
                $connection->statement("DROP TABLE IF EXISTS {$targetSql} SYNC");
            }
        }
    }

    public static function formats(): iterable
    {
        yield ['CSV'];
        yield ['TabSeparated'];
        yield ['JSONEachRow'];
        yield ['Parquet'];
    }

    public function testLargeParquetBodiesCanSkipCompressionForInsertsAndExternalTables(): void
    {
        $connection = ClickHouse::connection();
        $table = 'raw_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);
        $resource = fopen('php://temp', 'w+b');
        $stream = $connection->query()->fromRaw('numbers(10000)')
            ->selectRaw('number AS id, hex(MD5(toString(number))) AS label')->streamFormat('Parquet');

        try {
            foreach ($stream as $chunk) {
                $this->assertSame(strlen($chunk), fwrite($resource, $chunk));
            }

            $this->assertTrue($stream->completed());
            $length = ftell($resource);
            $this->assertGreaterThan(65536, $length);
            rewind($resource);
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, label String) ENGINE = Memory");
            $result = $connection->table($table)->compressUploads(false)->insertFormat(
                $resource,
                'Parquet',
                options: InsertOptions::make()->synchronous(),
            );

            $this->assertTrue($result->waited());
            $this->assertSame(10000, $connection->table($table)->count());
            $this->assertSame(strtoupper(md5('42')), $connection->table($table)->where('id', 42)->value('label'));
            $this->assertSame($length, ftell($resource));

            rewind($resource);
            $external = ExternalTable::fromStream('incoming', ['id' => 'UInt64', 'label' => 'String'], $resource, 'Parquet');
            $this->assertSame(10000, $connection->table('incoming')->externalTable($external)->compressUploads(false)->count());
            $this->assertIsResource($resource);
        } finally {
            $stream->close();
            fclose($resource);
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
