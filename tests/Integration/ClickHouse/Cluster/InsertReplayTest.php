<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\InsertResult;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Str;
use Hypervel\Tests\Integration\ClickHouse\Fixtures\LostInsertAcknowledgementTransport;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function hrtime;
use function Hypervel\Coroutine\parallel;
use function range;
use function strtolower;

#[Group('clickhouse-cluster')]
class InsertReplayTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('insertModes')]
    public function testLostAcknowledgementDoesNotDuplicateReplicatedOrDistributedRows(bool $synchronous, bool $distributed): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'cluster_replay_' . strtolower(Str::random(16));
        $target = $distributed ? $table . '_distributed' : $table;
        $path = '/clickhouse/tests/' . $primary->getDatabaseName() . '/' . $table;
        $connection = null;

        try {
            $schema->create($table, function (Blueprint $table) use ($primary, $path, $distributed): void {
                $table->uint64('id');
                $table->string('value');
                // Distributed coverage uses two independent shards; the other cases share one replica set.
                $table->engine('ReplicatedMergeTree(' . $primary->escape($path . ($distributed ? '/{replica}' : '')) . ", '{replica}')");
                $table->orderBy('id');
                $table->settings(['replicated_deduplication_window' => 100, 'replicated_deduplication_window_seconds' => 3600]);
            });

            if ($distributed) {
                $schema->create($target, function (Blueprint $definition) use ($primary, $table): void {
                    $definition->uint64('id');
                    $definition->string('value');
                    $definition->engine('Distributed(sharded, ' . $primary->escape($primary->getDatabaseName()) . ', ' . $primary->escape($table) . ', id)');
                });
            }

            $config = $primary->getConfig();
            $opens = 0;
            $sql = 'insert into ' . $primary->getQueryGrammar()->wrapTable($target) . ' format JSONEachRow';
            $connection = $this->replayingConnection($config, $sql, $opens);

            $result = $connection->table($target)->insertRows([
                ['id' => 1, 'value' => 'first'], ['id' => 2, 'value' => 'second'],
            ], options: InsertOptions::make()->synchronous($synchronous)->deduplicated('token-' . $table));
            $this->assertTrue($result->retried());
            $this->assertTrue($result->waited());
            $this->assertSame(2, $opens);

            if ($distributed) {
                $this->assertSame(1, $primary->table($table)->count());
                $this->assertSame(1, $secondary->table($table)->count());
                $this->assertSame(['first', 'second'], $primary->table($target)->orderBy('id')->pluck('value')->all());
            } else {
                $secondary->statement('SYSTEM SYNC REPLICA ' . $secondary->getQueryGrammar()->wrapTable($table));

                foreach ([$primary, $secondary] as $replica) {
                    $this->assertSame(['first', 'second'], $replica->table($table)->orderBy('id')->pluck('value')->all());
                }
            }
        } finally {
            try {
                $connection?->disconnect();
            } finally {
                if ($distributed) {
                    $schema->dropIfExists($target);
                }

                $schema->dropIfExists($table);
            }
        }
    }

    /**
     * Cover replicated acknowledgement modes and the replay-safe Distributed mode.
     */
    public static function insertModes(): iterable
    {
        yield 'replicated awaited' => [false, false];
        yield 'replicated synchronous' => [true, false];
        yield 'distributed synchronous' => [true, true];
    }

    public function testConcurrentAsyncInsertsCoalesceWithoutDuplicatingAReplayedToken(): void
    {
        $primary = ClickHouse::connection();
        $secondary = ClickHouse::connection('clickhouse_secondary');
        $schema = $primary->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'coalesced_' . strtolower(Str::random(16));
        $path = $primary->escape('/clickhouse/tests/' . $primary->getDatabaseName() . '/' . $table);
        $config = $primary->getConfig();
        $sql = 'insert into ' . $primary->getQueryGrammar()->wrapTable($table) . ' format JSONEachRow';
        $connections = [];

        try {
            $schema->create($table, function (Blueprint $table) use ($path): void {
                $table->uint64('tenant_id');
                $table->uint64('id');
                $table->engine("ReplicatedMergeTree({$path}, '{replica}')");
                $table->partitionBy('tenant_id');
                $table->orderBy('tenant_id', 'id');
                $table->settings(['replicated_deduplication_window' => 100, 'replicated_deduplication_window_seconds' => 3600]);
            });

            $callbacks = [];
            $queryIds = [];
            $opens = 0;

            foreach (range(1, 4) as $tenant) {
                $connection = $tenant === 1
                    ? $this->replayingConnection($config, $sql, $opens)
                    : new Connection($config, new EndpointSelector($config, new ConfigurationUrlParser), new RequestCompiler(new SqlLexer, new BinaryJsonEncoder), new BinaryJsonDecoder, new ValueDecoder);

                $connections[] = $connection;
                $queryIds[] = $queryId = $table . '-' . $tenant;
                $callbacks[$tenant] = static fn (): InsertResult => $connection->table($table)->queryId($queryId)->timeout(30)
                    ->settings([
                        'async_insert_use_adaptive_busy_timeout' => 0,
                        'async_insert_busy_timeout_ms' => 1000,
                        'log_queries' => 1,
                    ])->insertRows([
                        ['tenant_id' => $tenant, 'id' => 1],
                        ['tenant_id' => $tenant, 'id' => 2],
                    ], options: InsertOptions::make()->deduplicated($queryId));
            }

            foreach (parallel($callbacks) as $tenant => $result) {
                $this->assertTrue($result->waited());
                $this->assertSame($tenant === 1, $result->retried());
                $this->assertSame($table . '-' . $tenant, $result->queryId());
            }

            $this->assertSame(2, $opens);
            $secondary->statement('SYSTEM SYNC REPLICA ' . $secondary->getQueryGrammar()->wrapTable($table));
            $expected = [];

            foreach (range(1, 4) as $tenant) {
                foreach (range(1, 2) as $id) {
                    $expected[] = ['tenant_id' => (string) $tenant, 'id' => (string) $id];
                }
            }

            foreach ([$primary, $secondary] as $replica) {
                $rows = $replica->table($table)->orderBy('tenant_id')->orderBy('id')->get();
                $this->assertSame($expected, $rows->map(static fn (object $row): array => (array) $row)->all());
            }

            $primary->statement('SYSTEM FLUSH LOGS');
            $entries = $primary->table('system.asynchronous_insert_log')->whereIn('query_id', $queryIds)->get();
            $this->assertCount(5, $entries);
            $this->assertSame(['Ok'], $entries->pluck('status')->unique()->values()->all());
            $this->assertSame([''], $entries->pluck('exception')->unique()->values()->all());
            // Shared flush IDs prove server coalescing, not just overlapping client requests.
            $this->assertGreaterThan(1, $entries->groupBy('flush_query_id')->map->count()->max());
        } finally {
            try {
                foreach ($connections as $connection) {
                    $connection->disconnect();
                }
            } finally {
                $schema->dropIfExists($table);
            }
        }
    }

    /**
     * Lose one real insert acknowledgement and count physical retry attempts.
     */
    protected function replayingConnection(array $config, string $sql, int &$opens): Connection
    {
        $selector = new EndpointSelector($config, new ConfigurationUrlParser);
        $endpoint = $selector->write[0];
        $connection = Double::for(new Connection(
            $config,
            $selector,
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->allows('transport')->resolves(static function () use (&$opens, $endpoint, $sql): Transport {
            $transport = ++$opens === 1 ? new LostInsertAcknowledgementTransport($endpoint, $sql) : new Transport($endpoint);
            $transport->open(hrtime(true) / 1_000_000_000 + $endpoint->connectTimeout);

            return $transport;
        });

        return $connection;
    }
}
