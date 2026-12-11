<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Partition;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;

use function hrtime;
use function strtolower;
use function usleep;

class MutationTest extends TestCase
{
    public function testSynchronousUpdatesRetainTuplePartitionsAndCompositeOperands(): void
    {
        $connection = ClickHouse::connection();
        $table = 'mutation_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, period UInt64, tenant String, tags Array(String), score UInt64) ENGINE = MergeTree PARTITION BY (period, tenant) ORDER BY id");
            $connection->table($table)->insertRows([
                ['id' => 1, 'period' => 0, 'tenant' => 'web', 'tags' => ['old'], 'score' => 0],
                ['id' => 1, 'period' => 1, 'tenant' => 'web', 'tags' => ['old'], 'score' => 0],
            ], options: InsertOptions::make()->synchronous());

            foreach ([MutationSync::CurrentReplica, MutationSync::AllReplicas, MutationSync::ActiveReplicas] as $sync) {
                $result = $connection->table($table)->inPartition([0, 'web'])->where('id', 1)
                    ->settings(['mutations_sync' => 0])->queryId($table . '-' . $sync->name)
                    ->updateMutation(['tags' => [$sync->name], 'score' => new Expression('score + 1')], $sync);
                $this->assertSame($table . '-' . $sync->name, $result->queryId());
                $this->assertSame($sync, $result->synchronization());
                $this->assertTrue($result->waited());
                $this->assertTrue($result->acknowledged());
                $this->assertSame([$sync->name], $connection->table($table)->where('period', 0)->value('tags'));
                $this->assertSame(['old'], $connection->table($table)->where('period', 1)->value('tags'));
            }

            $this->assertSame('3', $connection->table($table)->where('period', 0)->value('score'));
            $result = $connection->table($table)->where('tags', ['old'])->deleteMutation();
            $this->assertTrue($result->waited());
            $this->assertSame(['0'], $connection->table($table)->pluck('period')->all());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testZeroPartitionValuesExpressionsAndExactIdsStayDistinct(): void
    {
        $connection = ClickHouse::connection();
        $table = 'mutation_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, period UInt64, score UInt64) ENGINE = MergeTree PARTITION BY period ORDER BY id");
            $connection->table($table)->insertRows([
                ['id' => 1, 'period' => 0, 'score' => 0],
                ['id' => 2, 'period' => 1, 'score' => 0],
            ], options: InsertOptions::make()->synchronous());
            $connection->table($table)->inPartition(0)->updateMutation(['score' => 10]);
            $connection->table($table)->inPartition(Partition::expression(new Expression('tuple(toUInt64(1))')))->updateMutation(['score' => 20]);
            $this->assertSame(['10', '20'], $connection->table($table)->orderBy('id')->pluck('score')->all());
            $partitionId = $connection->table($table)->where('id', 1)->value('_partition_id');
            $this->assertSame('0', $partitionId);
            $connection->table($table)->inPartition(Partition::id($partitionId))->deleteMutation();
            $this->assertSame(['2'], $connection->table($table)->pluck('id')->all());
            $connection->table($table)->deleteMutation();
            $this->assertSame(0, $connection->table($table)->count());
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }

    public function testAsyncAcknowledgementDoesNotClaimCompletedMutation(): void
    {
        $connection = ClickHouse::connection();
        $table = 'mutation_' . strtolower(Str::random(16));
        $identifier = $connection->getQueryGrammar()->wrapIdentifier($table);

        try {
            $connection->statement("CREATE TABLE {$identifier} (id UInt64, score UInt64) ENGINE = MergeTree ORDER BY id");
            $connection->table($table)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());
            $result = $connection->table($table)->updateMutation(['score' => 42], MutationSync::Async);
            $this->assertTrue($result->acknowledged());
            $this->assertFalse($result->waited());
            $this->assertSame(MutationSync::Async, $result->synchronization());
            $deadline = hrtime(true) + 5_000_000_000;

            do {
                $score = $connection->table($table)->value('score');

                if ($score === '42') {
                    break;
                }

                usleep(10_000);
            } while (hrtime(true) < $deadline);

            $this->assertSame('42', $score);
        } finally {
            $connection->statement("DROP TABLE IF EXISTS {$identifier} SYNC");
        }
    }
}
