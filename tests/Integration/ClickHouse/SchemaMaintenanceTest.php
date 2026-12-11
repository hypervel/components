<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Support\Str;

use function strtolower;

class SchemaMaintenanceTest extends TestCase
{
    public function testSkipIndexMaterializationAndClearingRetainTheDefinitionAndRows(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'maintenance_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('period');
                $table->partitionBy('period');
                $table->orderBy('id');
            });
            $connection->table($table)->insert([['id' => 1, 'period' => 0], ['id' => 2, 'period' => 1]]);
            $schema->table($table, fn (Blueprint $table) => $table->skipIndex('lookup', 'id', 'minmax'));
            $bytes = fn (): string => $connection->scalar(
                'select data_compressed_bytes from system.data_skipping_indices where database = currentDatabase() and table = ? and name = ?',
                [$table, 'lookup'],
                false,
            );

            $this->assertSame('0', $bytes());
            $result = $schema->materializeSkipIndex($table, 'lookup', partition: 0);
            $this->assertTrue($result->acknowledged());
            $this->assertTrue($result->waited());
            $this->assertSame(MutationSync::AllReplicas, $result->synchronization());
            $this->assertNotSame('0', $bytes());
            $this->assertTrue($schema->clearSkipIndex($table, 'lookup', Partition::id('0'))->waited());
            $this->assertSame('0', $bytes());

            $schema->materializeSkipIndex($table, 'lookup');
            $this->assertNotSame('0', $bytes());
            $schema->clearSkipIndex($table, 'lookup');
            $this->assertSame('0', $bytes());
            $schema->table($table, fn (Blueprint $table) => $table->dropSkipIndex('lookup'));
            $this->assertSame('0', $connection->scalar(
                'select count() from system.data_skipping_indices where database = currentDatabase() and table = ? and name = ?',
                [$table, 'lookup'],
                false,
            ));
            $this->assertSame(2, $connection->table($table)->count());
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testProjectionMaintenanceHonorsPartitionScopeAndSynchronousCompletion(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'maintenance_' . strtolower(Str::random(16));

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('period');
                $table->partitionBy('period');
                $table->orderBy('id');
            });
            $connection->table($table)->insert([['id' => 1, 'period' => 0], ['id' => 2, 'period' => 1]]);
            $schema->table($table, fn (Blueprint $table) => $table->projection(
                'lookup',
                fn (Builder $query) => $query->select(['id', 'period'])->orderBy('period')->orderBy('id'),
            ));
            $rows = fn (): string => $connection->scalar(
                'select sum(rows) from system.projection_parts where database = currentDatabase() and table = ? and active',
                [$table],
                false,
            );

            $this->assertSame('0', $rows());
            $this->assertTrue($schema->materializeProjection($table, 'lookup', 0)->waited());
            $this->assertSame('1', $rows());
            $schema->materializeProjection($table, 'lookup', 1);
            $this->assertSame('2', $rows());
            $this->assertTrue($schema->clearProjection($table, 'lookup', Partition::id('0'))->waited());
            $this->assertSame('1', $rows());
            $schema->clearProjection($table, 'lookup');
            $this->assertSame('0', $rows());
            $schema->materializeProjection($table, 'lookup');
            $this->assertSame('2', $rows());
            $this->assertSame('1', $connection->scalar(
                'select count() from system.projections where database = currentDatabase() and table = ? and name = ?',
                [$table, 'lookup'],
                false,
            ));
            $this->assertSame(2, $connection->table($table)->count());
        } finally {
            $schema->dropIfExists($table);
        }
    }
}
