<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function array_column;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function strtolower;
use function usleep;

#[Group('clickhouse-cluster')]
class ReplicationTest extends TestCase
{
    public function testCurrentReplicaCompletionDoesNotRequireTheOtherReplicasQueue(): void
    {
        $this->withTable(function (Connection $primary, Connection $secondary, string $table): void {
            $identifier = $secondary->getQueryGrammar()->wrapTable($table);
            $secondary->statement('SYSTEM STOP REPLICATION QUEUES ' . $identifier);

            try {
                $result = $primary->table($table)->timeout(30)->updateMutation(['score' => 42], MutationSync::CurrentReplica);
                $this->assertTrue($result->waited());
                $this->assertSame('42', $primary->table($table)->value('score'));
                $this->assertSame('0', $secondary->table($table)->value('score'));
            } finally {
                $secondary->statement('SYSTEM START REPLICATION QUEUES ' . $identifier);
            }

            $secondary->statement('SYSTEM SYNC REPLICA ' . $identifier);
            $this->assertSame('42', $secondary->table($table)->value('score'));
            $mutation = $secondary->getSchemaBuilder()->mutations($table)[0];
            $secondary->getSchemaBuilder()->waitForMutation($table, $mutation, 10);
            $this->assertTrue($secondary->getSchemaBuilder()->mutations($table)[0]->isDone);
        });
    }

    public function testExactMutationCancellationPreservesAnIdenticalSiblingOnBothReplicas(): void
    {
        $this->withTable(function (Connection $primary, Connection $secondary, string $table): void {
            $identifier = $primary->getQueryGrammar()->wrapTable($table);
            $schema = $primary->getSchemaBuilder()->timeout(10);

            try {
                // Neither replica may apply or supply a mutated part before cancellation.
                $primary->statement('SYSTEM STOP MERGES ' . $identifier);
                $secondary->statement('SYSTEM STOP MERGES ' . $identifier);
                $primary->table($table)->timeout(10)->updateMutation(['score' => new Expression('score + 1')], MutationSync::Async);
                $primary->table($table)->timeout(10)->updateMutation(['score' => new Expression('score + 1')], MutationSync::Async);
                $mutations = $schema->mutations($table);
                $this->assertCount(2, $mutations);
                [$canceled, $retained] = $mutations;
                $this->assertNotSame($canceled->id, $retained->id);
                $this->assertSame($canceled->command, $retained->command);
                $this->assertFalse($canceled->isDone);
                $this->assertFalse($retained->isDone);
                $statuses = $schema->killMutation($table, $canceled->id);
                $this->assertCount(1, $statuses);
                $this->assertSame($canceled->id, $statuses->first()->mutation_id);
                $this->assertSame('waiting', $statuses->first()->kill_status);

                foreach ([$primary, $secondary] as $replica) {
                    $replicaSchema = $replica->getSchemaBuilder()->timeout(10);
                    $deadline = hrtime(true) + 10_000_000_000;

                    do {
                        $remaining = $replicaSchema->mutations($table);

                        if (array_column($remaining, 'id') === [$retained->id]) {
                            break;
                        }

                        usleep(50_000);
                    } while (hrtime(true) < $deadline);

                    $this->assertSame([$retained->id], array_column($remaining, 'id'));
                    $this->assertFalse($remaining[0]->isDone);
                }
            } finally {
                try {
                    $primary->statement('SYSTEM START MERGES ' . $identifier);
                } finally {
                    $secondary->statement('SYSTEM START MERGES ' . $identifier);
                }
            }

            foreach ([$primary, $secondary] as $replica) {
                $replica->getSchemaBuilder()->waitForMutation($table, $retained, 10);
                $this->assertSame('1', $replica->table($table)->timeout(10)->value('score'));
            }
        });
    }

    #[DataProvider('replicatedOperations')]
    public function testAllReplicaCompletionWaitsForDelayedRemoteExecution(string $operation, MutationSync $sync): void
    {
        $this->withTable(function (Connection $primary, Connection $secondary, string $table) use ($operation, $sync): void {
            $identifier = $secondary->getQueryGrammar()->wrapTable($table);
            $schema = $primary->getSchemaBuilder()->timeout(30);

            if ($operation === 'materialize' || $operation === 'clear') {
                $schema->onCluster('replicated')->table($table, fn (Blueprint $table) => $table->skipIndex('lookup', 'score', 'minmax'));
                $schema->withoutCluster();

                if ($operation === 'clear') {
                    $schema->materializeSkipIndex($table, 'lookup');
                }
            }

            $secondary->statement('SYSTEM SYNC REPLICA ' . $identifier);
            $secondary->statement('SYSTEM STOP REPLICATION QUEUES ' . $identifier);
            $finished = false;

            try {
                parallel([
                    function () use ($operation, $table, $sync, &$finished): void {
                        $connection = ClickHouse::connection();
                        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);

                        match ($operation) {
                            'update' => $connection->table($table)->timeout(30)->updateMutation(['score' => 42], $sync),
                            'materialize' => $schema->materializeSkipIndex($table, 'lookup', sync: $sync),
                            'clear' => $schema->clearSkipIndex($table, 'lookup', sync: $sync),
                            'truncate' => $connection->table($table)->timeout(30)->truncate(),
                        };

                        $finished = true;
                    },
                    function () use ($secondary, $table, $identifier, &$finished): void {
                        try {
                            $deadline = hrtime(true) + 10_000_000_000;

                            do {
                                $queued = $secondary->table('system.replication_queue')
                                    ->where('database', $secondary->getDatabaseName())->where('table', $table)->count();

                                if ($queued > 0) {
                                    break;
                                }

                                usleep(10_000);
                            } while (hrtime(true) < $deadline);

                            $this->assertGreaterThan(0, $queued, 'The operation must reach the paused replica.');
                            $this->assertFalse($finished, 'All-replica completion must wait for the paused queue.');
                        } finally {
                            $secondary->statement('SYSTEM START REPLICATION QUEUES ' . $identifier);
                        }
                    },
                ]);
            } finally {
                $secondary->statement('SYSTEM START REPLICATION QUEUES ' . $identifier);
            }

            $this->assertTrue($finished);

            foreach ([$primary, $secondary] as $replica) {
                if ($operation === 'truncate') {
                    $this->assertSame(0, $replica->table($table)->count());
                } elseif ($operation === 'update') {
                    $this->assertSame('42', $replica->table($table)->value('score'));
                } else {
                    $bytes = $replica->table('system.data_skipping_indices')
                        ->where('database', $replica->getDatabaseName())->where('table', $table)->where('name', 'lookup')
                        ->value('data_compressed_bytes');
                    $this->assertSame($operation === 'clear', $bytes === '0');
                    $this->assertSame(1, $replica->table($table)->count());
                }
            }
        });
    }

    /**
     * Exercise both native synchronization settings through their owning APIs.
     */
    public static function replicatedOperations(): iterable
    {
        foreach (['update', 'materialize', 'clear', 'truncate'] as $operation) {
            yield $operation => [$operation, MutationSync::AllReplicas];
        }

        yield 'active replicas' => ['update', MutationSync::ActiveReplicas];
    }

    /**
     * Create one replicated row and remove its table on both nodes after the test.
     *
     * @param Closure(Connection, Connection, string): void $callback
     */
    protected function withTable(Closure $callback): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'replication_' . strtolower(Str::random(16));
        $path = $primary->escape('/clickhouse/tests/' . $primary->getDatabaseName() . '/' . $table);

        try {
            $schema->create($table, function (Blueprint $table) use ($path): void {
                $table->uint64('id');
                $table->uint64('score');
                $table->engine("ReplicatedMergeTree({$path}, '{replica}')");
                $table->orderBy('id');
            });
            $primary->table($table)->insertRows([['id' => 1, 'score' => 0]], options: InsertOptions::make()->synchronous());
            $secondary->statement('SYSTEM SYNC REPLICA ' . $secondary->getQueryGrammar()->wrapTable($table));
            $callback($primary, $secondary, $table);
        } finally {
            $schema->dropIfExists($table);
        }
    }
}
