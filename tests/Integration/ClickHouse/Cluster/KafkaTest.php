<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

use function hrtime;
use function json_decode;
use function strtolower;
use function usleep;

#[Group('clickhouse-cluster')]
#[Large]
class KafkaTest extends TestCase
{
    public function testMaterializedViewRetainsMalformedMessagesAndResumesCommittedOffsetsAfterGracefulRestart(): void
    {
        $this->compose();
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $topic = 'kafka_' . $connection->getDatabaseName() . '_' . strtolower(Str::random(16));
        $source = $topic . '_source';
        $target = $topic . '_target';
        $view = $topic . '_view';
        $this->assertSame('clickhouse-1', $connection->query()->timeout(10)->selectRaw('hostName() AS host')->value('host'));
        $this->rpk(['topic', 'create', $topic, '--partitions', '1', '--replicas', '1']);

        try {
            $schema->create($target, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('offset');
                $table->string('error');
                $table->string('raw');
                $table->engine('MergeTree');
                $table->orderBy('offset');
            });
            $schema->create($source, function (Blueprint $table) use ($topic): void {
                $table->uint64('id');
                $table->engine('Kafka');
                $table->settings([
                    'kafka_broker_list' => 'redpanda:9092',
                    'kafka_topic_list' => $topic,
                    'kafka_group_name' => $topic,
                    'kafka_format' => 'JSONEachRow',
                    'kafka_num_consumers' => 1,
                    'kafka_handle_error_mode' => 'stream',
                    'kafka_commit_every_batch' => 0,
                    'kafka_poll_timeout_ms' => 100,
                    'kafka_flush_interval_ms' => 100,
                ]);
            });
            $schema->createMaterializedView($view, fn (MaterializedViewDefinition $view) => $view
                ->to($target)->sqlSecurity(SqlSecurity::Definer)
                ->as(fn (Builder $query) => $query->from($source)
                    ->select(['id', '_offset as offset', '_error as error', '_raw_message as raw'])));

            $this->rpk(['topic', 'produce', $topic], "{\"id\":1}\nnot json\n{\"id\":2}\n");
            $this->waitForIngestion($connection, $target, $topic, 3);
            $rows = $connection->table($target)->timeout(10)->orderBy('offset')->get();
            $this->assertSame(['0', '1', '2'], $rows->pluck('offset')->all());
            $this->assertSame(['1', '0', '2'], $rows->pluck('id')->all());
            $this->assertSame('', $rows[0]->error);
            $this->assertNotSame('', $rows[1]->error);
            $this->assertSame('not json', $rows[1]->raw);
            $this->assertSame('', $rows[2]->error);

            try {
                $this->compose(['stop', '--timeout', '60', 'clickhouse-1']);
                $state = json_decode($this->compose(['ps', '--all', '--format', 'json', 'clickhouse-1']), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('exited', $state['State']);
                $this->assertSame(0, $state['ExitCode']);
                $committed = json_decode($this->rpk(['group', 'describe', $topic, '--format', 'json']), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(3, $committed[0]['partitions'][0]['current_offset']);
                $this->rpk(['topic', 'produce', $topic], "{\"id\":3}\n");
            } finally {
                $this->compose(['up', '--detach', '--wait', '--wait-timeout', '120', 'clickhouse-1']);
            }

            // This verifies graceful recovery, not atomicity between broker commits and disk durability.
            $this->waitForIngestion($connection, $target, $topic, 4);
            $rows = $connection->table($target)->timeout(10)->orderBy('offset')->get();
            $this->assertSame(['0', '1', '2', '3'], $rows->pluck('offset')->all());
            $this->assertSame(['1', '0', '2', '3'], $rows->pluck('id')->all());
            $this->assertSame('', $rows[3]->error);
        } finally {
            try {
                $schema->dropIfExists($view);
            } finally {
                try {
                    $schema->dropIfExists($source);
                } finally {
                    try {
                        $schema->dropIfExists($target);
                    } finally {
                        try {
                            $this->deleteConsumerGroup($topic);
                        } finally {
                            $this->rpk(['topic', 'delete', $topic]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Await materialized rows and the corresponding broker-owned committed offset.
     */
    protected function waitForIngestion(Connection $connection, string $table, string $group, int $expected): void
    {
        $deadline = hrtime(true) + 30_000_000_000;
        $rows = 0;
        $offset = null;

        do {
            $rows = $connection->table($table)->timeout(10)->count();
            $groups = json_decode($this->rpk(['group', 'describe', $group, '--format', 'json']), true, flags: JSON_THROW_ON_ERROR);
            $offset = $groups[0]['partitions'][0]['current_offset'] ?? null;

            if ($rows >= $expected && $offset === $expected) {
                break;
            }

            usleep(250_000);
        } while (hrtime(true) < $deadline);

        $this->assertSame($expected, $rows, 'Kafka materialized-view delivery did not reach the expected row count.');
        $this->assertSame($expected, $offset, 'The Kafka consumer group did not commit the expected offset.');
    }

    /**
     * Wait for native membership expiry before deleting the fixture's committed offsets.
     */
    protected function deleteConsumerGroup(string $group): void
    {
        $deadline = hrtime(true) + 30_000_000_000;

        do {
            $groups = json_decode($this->rpk(['group', 'describe', $group, '--format', 'json']), true, flags: JSON_THROW_ON_ERROR);
            $state = $groups[0]['state'];

            if ($state === 'Dead') {
                return;
            }

            if ($state === 'Empty') {
                $deleted = json_decode($this->rpk(['group', 'delete', $group, '--format', 'json']), true, flags: JSON_THROW_ON_ERROR);
                // rpk reports per-group failures in the result without a failing exit status.
                $this->assertSame('OK', $deleted[0]['status']);

                return;
            }

            usleep(250_000);
        } while (hrtime(true) < $deadline);

        $this->fail('Kafka consumer group did not release its members: ' . $state);
    }

    /**
     * Use the fixture's native broker client without a PHP Kafka dependency.
     *
     * @param list<string> $arguments
     */
    protected function rpk(array $arguments, ?string $input = null): string
    {
        return $this->compose(['exec', '-T', 'redpanda', 'rpk', ...$arguments, '--brokers', '127.0.0.1:9092'], $input);
    }
}
