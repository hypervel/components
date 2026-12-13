<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\Support\Str;
use LogicException;

use function ftell;
use function fwrite;
use function rewind;
use function strtolower;

class ExternalTableTest extends TestCase
{
    public function testLargeStreamingExternalTableJoinsNativeRowsWithoutBufferingTheSource(): void
    {
        $connection = ClickHouse::connection();
        $source = (static function (): Generator {
            for ($id = 0; $id < 100_000; $id += 10) {
                yield ['id' => $id, 'label' => 'target-' . $id];
            }
        })();
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64', 'label' => 'String'], $source);
        $count = $connection->query()->fromRaw('numbers(100000) as source')->externalTable($table)
            ->join('targets', 'source.number', '=', 'targets.id')->timeout(5)->count();
        $this->assertSame(10_000, $count);
        $this->assertFalse($source->valid());
    }

    public function testFactoryBackedPaginationRetainsInputsAndSeparatesRequestIdentity(): void
    {
        $connection = ClickHouse::connection();
        $preparations = 0;
        $queryId = 'external-page-' . strtolower(Str::random(16));
        $source = static function () use (&$preparations): Generator {
            ++$preparations;

            for ($id = 0; $id < 10_000; ++$id) {
                yield ['id' => $id];
            }
        };
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], $source);
        $events = [];
        $connection->getEventDispatcher()->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$events): void {
            $events[] = $event;
        });
        $page = $connection->table('targets')->externalTable($table)->where('id', '>', 9990)->orderBy('id')
            ->queryId($queryId)->settings(['max_threads' => 1])->timeout(5)->paginate(3, page: 2);
        $this->assertSame(9, $page->total());
        $this->assertSame(['9994', '9995', '9996'], $page->pluck('id')->all());
        $this->assertSame(2, $preparations);
        $this->assertCount(2, $events);
        $this->assertNotSame($queryId, $events[0]->queryId);
        $this->assertSame($queryId, $events[1]->queryId);
    }

    public function testSingleUsePaginationFailsWithoutClosingTheCallerResource(): void
    {
        $connection = ClickHouse::connection();
        $resource = fopen('php://temp', 'w+b');

        try {
            fwrite($resource, "1\n2\n3\n");
            rewind($resource);
            $table = ExternalTable::fromStream('targets', ['id' => 'UInt64'], $resource, 'TabSeparated');

            try {
                $connection->table('targets')->externalTable($table)->orderBy('id')->paginate(1, page: 1);
                $this->fail('A caller-owned source cannot be replayed for the page after the count.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('already been prepared', $exception->getMessage());
                $this->assertIsResource($resource);
                $this->assertSame(6, ftell($resource));
            }
        } finally {
            fclose($resource);
        }

        $this->assertSame(42, $connection->scalar('SELECT 42'));
    }
}
