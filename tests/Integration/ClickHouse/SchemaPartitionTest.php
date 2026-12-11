<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Support\Str;

use function strtolower;

class SchemaPartitionTest extends TestCase
{
    public function testPartitionCommandsPreserveTheirCopyMoveAndDetachSemantics(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $first = 'partition_' . strtolower(Str::random(16));
        $second = $first . '_other';

        try {
            foreach ([$first, $second] as $table) {
                $schema->create($table, function (Blueprint $table): void {
                    $table->uint64('id');
                    $table->uint64('period');
                    $table->partitionBy('period');
                    $table->orderBy('id');
                });
            }

            $connection->table($first)->insert([['id' => 1, 'period' => 0], ['id' => 2, 'period' => 1]]);
            $connection->table($second)->insert(['id' => 99, 'period' => 0]);
            $schema->detachPartition($first, 0);
            $this->assertSame(['2'], $connection->table($first)->pluck('id')->all());
            $schema->attachPartition($first, Partition::id('0'));
            $this->assertSame(['1', '2'], $connection->table($first)->orderBy('id')->pluck('id')->all());

            $schema->attachPartition($second, 1, from: $first);
            $this->assertSame(['2', '99'], $connection->table($second)->orderBy('id')->pluck('id')->all());
            $this->assertSame(2, $connection->table($first)->count());
            $schema->replacePartition($second, 0, from: $first);
            $this->assertSame(['1', '2'], $connection->table($second)->orderBy('id')->pluck('id')->all());
            $this->assertSame(2, $connection->table($first)->count());

            $schema->dropPartition($second, 1);
            $this->assertSame(['1'], $connection->table($second)->pluck('id')->all());
            $schema->movePartitionToTable($first, 1, $second);
            $this->assertSame(['1'], $connection->table($first)->pluck('id')->all());
            $this->assertSame(['1', '2'], $connection->table($second)->orderBy('id')->pluck('id')->all());
        } finally {
            try {
                $schema->dropIfExists($first);
            } finally {
                $schema->dropIfExists($second);
            }
        }
    }

    public function testNamedPartitionBackupLeavesLiveRowsUnchanged(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $table = 'partition_' . strtolower(Str::random(16));
        $backup = $table . '_backup';
        $frozen = false;

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->partitionBy('id');
                $table->orderBy('id');
            });
            $connection->table($table)->insert(['id' => 0]);
            $schema->freezePartition($table, 0, $backup);
            $frozen = true;
            $this->assertSame('1', $connection->scalar(
                'select count() from system.parts where database = currentDatabase() and table = ? and active and is_frozen',
                [$table],
                false,
            ));
            $schema->unfreezePartition($table, Partition::id('0'), $backup);
            $frozen = false;
            $this->assertSame(['0'], $connection->table($table)->pluck('id')->all());
        } finally {
            try {
                if ($frozen) {
                    $schema->unfreezePartition($table, Partition::id('0'), $backup);
                }
            } finally {
                $schema->dropIfExists($table);
            }
        }
    }
}
