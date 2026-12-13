<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\Group;

use function strtolower;

#[Group('clickhouse-cluster')]
class SchemaTest extends TestCase
{
    public function testClusterDefinitionsAndTruncationCompleteOnBothReplicas(): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'cluster_schema_' . strtolower(Str::random(16));
        $path = '/clickhouse/tests/' . $primary->getDatabaseName() . '/' . $table;

        try {
            $schema->create($table, function (Blueprint $table) use ($primary, $path): void {
                $table->uint64('id');
                $table->engine('ReplicatedMergeTree(' . $primary->escape($path) . ", '{replica}')");
                $table->orderBy('id');
            });
            $this->assertTrue($secondary->getSchemaBuilder()->hasTable($table));

            $schema->table($table, fn (Blueprint $table) => $table->string('label')->default('initial'));
            $this->assertSame(['id', 'label'], $secondary->getSchemaBuilder()->getColumnListing($table));
            $primary->table($table)->insertRows([['id' => 1, 'label' => 'replicated']], options: InsertOptions::make()->synchronous());
            $secondary->statement('SYSTEM SYNC REPLICA ' . $secondary->getQueryGrammar()->wrapTable($table));
            $this->assertSame('replicated', $secondary->table($table)->value('label'));

            $schema->truncateTables([$primary->getDatabaseName() . '.' . $table]);
            $this->assertSame(0, $primary->table($table)->count());
            $this->assertSame(0, $secondary->table($table)->count());
            $schema->drop($table);
            $this->assertFalse($primary->getSchemaBuilder()->hasTable($table));
            $this->assertFalse($secondary->getSchemaBuilder()->hasTable($table));
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testClusterAlterDoesNotHideAnErrorOnTheOtherNode(): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'cluster_missing_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
            $this->assertFalse($secondary->getSchemaBuilder()->hasTable($table));

            try {
                $schema->onCluster('replicated')->table($table, fn (Blueprint $table) => $table->string('label'));
                $this->fail('An error on the other node must fail the cluster command.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString($table, $exception->getMessage());
                $this->assertInstanceOf(ClickHouseException::class, $exception->getPrevious());
                $this->assertSame(60, $exception->getPrevious()->getCode());
                $this->assertStringContainsString('UNKNOWN_TABLE', $exception->getMessage());
            }

            // The successful local ALTER is not rolled back by the remote failure.
            $this->assertSame(['id', 'label'], $primary->getSchemaBuilder()->getColumnListing($table));
        } finally {
            $schema->onCluster('replicated')->dropIfExists($table);
        }
    }

    public function testBulkTruncationResetsKeeperMapData(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'keeper_reset_' . strtolower(Str::random(16));
        $path = '/tests/' . $connection->getDatabaseName() . '/' . $table;

        try {
            $schema->create($table, function (Blueprint $table) use ($connection, $path): void {
                $table->uint64('id');
                $table->string('value');
                $table->engine('KeeperMap(' . $connection->escape($path) . ')');
                $table->primary('id');
            });
            $connection->table($table)->insertRows([['id' => 1, 'value' => 'stored']], options: InsertOptions::make()->synchronous());
            $this->assertSame('stored', $connection->table($table)->value('value'));
            $schema->truncateTables([$connection->getDatabaseName() . '.' . $table]);
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testBulkTruncationClearsOnlyTheDistributedSendQueue(): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->onCluster('sharded')->timeout(30);
        $target = 'distributed_reset_' . strtolower(Str::random(16));
        $table = $target . '_queue';
        $identifier = $primary->getQueryGrammar()->wrapTable($table);

        try {
            $schema->create($target, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });

            foreach ([$primary, $secondary] as $replica) {
                $replica->table($target)->timeout(10)->insertRows([['id' => 99]], options: InsertOptions::make()->synchronous());
            }

            $schema->withoutCluster()->create($table, function (Blueprint $table) use ($primary, $target): void {
                $table->uint64('id');
                $table->engine('Distributed(sharded, ' . $primary->escape($primary->getDatabaseName()) . ', ' . $primary->escape($target) . ', id)');
            });
            $primary->statement('SYSTEM STOP DISTRIBUTED SENDS ' . $identifier);

            try {
                $primary->table($table)->timeout(10)->settings(['distributed_foreground_insert' => 0])
                    ->insertRows([['id' => 1], ['id' => 2]], options: InsertOptions::make()->synchronous());
                $queue = $primary->table('system.distribution_queue')->where('database', $primary->getDatabaseName())->where('table', $table);
                $this->assertGreaterThan(0, (int) $queue->sum('data_files'));
                $counts = [$primary->table($target)->count(), $secondary->table($target)->count()];

                $schema->truncateTables([$primary->getDatabaseName() . '.' . $table]);
                $this->assertSame(0, (int) $queue->sum('data_files'));
                $this->assertSame($counts, [$primary->table($target)->count(), $secondary->table($target)->count()]);
            } finally {
                $primary->statement('SYSTEM START DISTRIBUTED SENDS ' . $identifier);
            }

            $primary->statement('SYSTEM FLUSH DISTRIBUTED ' . $identifier);
            $this->assertSame($counts, [$primary->table($target)->count(), $secondary->table($target)->count()]);
        } finally {
            try {
                $schema->withoutCluster()->dropIfExists($table);
            } finally {
                $schema->onCluster('sharded')->dropIfExists($target);
            }
        }
    }
}
