<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\Database\Migrations\DatabaseMigrationRepository;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;

use function array_column;
use function array_map;
use function strtolower;

class MigrationRepositoryTest extends TestCase
{
    public function testNativeRepositoryPersistsOrderedBatchesAndDeletesSynchronously(): void
    {
        $connection = DB::connection('clickhouse');
        $table = 'migrations_' . strtolower(Str::random(16));
        $repository = new DatabaseMigrationRepository($this->app->make('db'), $table);
        $repository->setSource('clickhouse');
        $inserts = [];
        $this->app->make('events')->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$inserts): void {
            if ($event->waitedForInsert !== null) {
                $inserts[] = $event->waitedForInsert;
            }
        });

        try {
            $this->assertFalse($repository->repositoryExists());
            $repository->createRepository();
            $this->assertTrue($repository->repositoryExists());
            $columns = $connection->getSchemaBuilder()->describeColumns($table);
            $this->assertSame(['migration', 'batch'], array_map(static fn ($column): string => $column->name, $columns));
            $this->assertSame(['String', 'UInt64'], array_map(static fn ($column): string => (string) $column->type, $columns));
            $storage = $connection->selectOne('SELECT engine, sorting_key FROM system.tables WHERE database = currentDatabase() AND name = ?', [$table], false);
            $this->assertSame('MergeTree', $storage->engine);
            $this->assertSame('batch, migration', $storage->sorting_key);
            $this->assertSame([], $repository->getRan());
            $this->assertSame(0, $repository->getLastBatchNumber());
            $this->assertSame(1, $repository->getNextBatchNumber());

            $repository->log('002_second', 1);
            $repository->log('001_first', 1);
            $repository->log('003_latest', 2);
            $this->assertSame([true, true, true], $inserts);
            $this->assertSame(['001_first', '002_second', '003_latest'], $repository->getRan());
            $this->assertSame(['001_first' => '1', '002_second' => '1', '003_latest' => '2'], $repository->getMigrationBatches());
            $this->assertSame(2, $repository->getLastBatchNumber());
            $this->assertSame(3, $repository->getNextBatchNumber());
            $this->assertSame(
                [['migration' => '003_latest', 'batch' => '2']],
                array_map(static fn (object $row): array => (array) $row, $repository->getLast())
            );
            $this->assertSame(['003_latest', '002_second'], array_column($repository->getMigrations(2), 'migration'));
            $this->assertSame(['002_second', '001_first'], array_column($repository->getMigrationsByBatch(1), 'migration'));

            $repository->delete((object) ['migration' => '003_latest']);
            $this->assertSame(['001_first', '002_second'], $repository->getRan());
            $this->assertSame(1, $repository->getLastBatchNumber());
            $repository->deleteRepository();
            $this->assertFalse($repository->repositoryExists());
        } finally {
            $connection->getSchemaBuilder()->dropIfExists($table);
        }
    }
}
