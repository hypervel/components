<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Large;

use function in_array;
use function parse_url;
use function strtolower;

#[Group('clickhouse-cluster')]
#[Large]
class RoutingTest extends TestCase
{
    /**
     * Configure separate roles and complete failover records before service resolution.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase === null || env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT') === null) {
            return;
        }

        $config = $app->make(Repository::class);
        $primary = $config->array('database.connections.clickhouse');
        $secondary = $config->array('database.connections.clickhouse_secondary');
        unset($primary['read'], $primary['write'], $secondary['read'], $secondary['write']);
        $configuration = [...$primary, 'connect_timeout' => 2.0, 'timeout' => 10.0, 'cluster' => null];
        $endpoints = [
            ['host' => $primary['host'], 'port' => $primary['port']],
            ['host' => $secondary['host'], 'port' => $secondary['port']],
        ];

        $config->set('database.connections.routing_split', [
            ...$configuration, 'read' => $endpoints[1], 'write' => $endpoints[0], 'sticky' => true,
        ]);
        $config->set('database.connections.routing_failover', [
            ...$configuration, 'read' => $endpoints, 'write' => $endpoints, 'sticky' => false,
        ]);
    }

    public function testStickyReadsStayOnTheWriterUntilModificationStateIsReset(): void
    {
        $schema = ClickHouse::connection()->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'sticky_' . strtolower(Str::random(16));
        $connection = ClickHouse::connection('routing_split');

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
            $this->assertSame('clickhouse-2', $connection->query()->selectRaw('hostName() AS host')->value('host'));
            $this->assertSame('clickhouse-1', $connection->query()->useWritePdo()->selectRaw('hostName() AS host')->value('host'));
            $connection->table($table)->timeout(10)->insertRows([['id' => 42]], options: InsertOptions::make()->synchronous());
            $this->assertSame('clickhouse-1', $connection->query()->selectRaw('hostName() AS host')->value('host'));
            $this->assertSame('42', $connection->table($table)->value('id'));

            $connection->forgetRecordModificationState();
            $this->assertSame('clickhouse-2', $connection->query()->selectRaw('hostName() AS host')->value('host'));
            $this->assertSame(0, $connection->table($table)->count());
            $this->assertSame('42', $connection->table($table)->useWritePdo()->value('id'));
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testLostReadHostRetriesOnTheSurvivingCandidate(): void
    {
        $this->compose();
        $connection = ClickHouse::connection('routing_failover');
        $selected = $this->selectedNode($connection->query());

        try {
            $this->stopHttpListener($selected);
            $result = $connection->query()->timeout(10)->selectRaw('hostName() AS host')->result();
            $this->assertSame($selected === 'clickhouse-1' ? 'clickhouse-2' : 'clickhouse-1', $result->rows()->sole()->host);
            $this->assertSame(1, $connection->getErrorCount());
        } finally {
            $this->startHttpListener($selected);
        }
    }

    public function testLostWriteHostDoesNotReplayButAFreshConnectionCanFailOver(): void
    {
        $this->compose();
        $schema = ClickHouse::connection()->getSchemaBuilder()->onCluster('replicated')->timeout(30);
        $table = 'write_loss_' . strtolower(Str::random(16));
        $connection = ClickHouse::connection('routing_failover');
        $selected = $this->selectedNode($connection->query()->useWritePdo());

        try {
            $schema->create($table, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });

            // Cleanup must not reuse the schema socket after its HTTP listener restarts.
            $schema->getConnection()->disconnect();

            try {
                $this->stopHttpListener($selected);

                try {
                    $connection->table($table)->timeout(10)->insertRows([['id' => 1]], options: InsertOptions::make()->synchronous());
                    $this->fail('Ordinary writes must not replay onto another host.');
                } catch (QueryException $exception) {
                    $this->assertFailedNode($selected, $exception);
                    $this->assertSame(1, $connection->getErrorCount());
                }

                DB::purge('routing_failover');
                $fresh = ClickHouse::connection('routing_failover');
                $result = $fresh->table($table)->timeout(10)->insertRows([['id' => 2]], options: InsertOptions::make()->synchronous());
                $this->assertTrue($result->waited());
                $this->assertFalse($result->retried());
                $this->assertSame(['2'], $fresh->table($table)->useWritePdo()->timeout(10)->pluck('id')->all());
                $this->assertSame($selected === 'clickhouse-1' ? 'clickhouse-2' : 'clickhouse-1', $fresh->query()->useWritePdo()->timeout(10)->selectRaw('hostName() AS host')->value('host'));
            } finally {
                $this->startHttpListener($selected);
            }
        } finally {
            $schema->dropIfExists($table);
        }
    }

    public function testSessionRefusesFailoverAndDetectsStateLostAfterRestart(): void
    {
        $this->compose();
        $connection = ClickHouse::connection('routing_failover');
        $options = QueryOptions::make()->timeout(10);

        $connection->session(function (Connection $connection) use ($options): void {
            $selected = $this->selectedNode($connection->query());
            $connection->statementResult('CREATE TEMPORARY TABLE session_rows (id UInt64) ENGINE = Memory', options: $options);

            try {
                $this->stopHttpListener($selected);

                try {
                    $connection->query()->timeout(10)->selectRaw('hostName() AS host')->value('host');
                    $this->fail('An established session must not move to another host.');
                } catch (QueryException $exception) {
                    $this->assertFailedNode($selected, $exception);
                    $this->assertSame(1, $connection->getErrorCount());
                }
            } finally {
                $this->compose(['stop', '--timeout', '10', $selected]);
                $this->startNode($selected);
            }

            try {
                $connection->table('session_rows')->timeout(10)->get();
                $this->fail('The restarted server must not silently create a replacement session.');
            } catch (QueryException $exception) {
                $this->assertInstanceOf(ClickHouseException::class, $exception->getPrevious());
                $this->assertStringContainsString('SESSION_NOT_FOUND', $exception->getMessage());
            }
        });

        $this->assertFalse($connection->inSession());
        $this->assertSame(1, $connection->query()->timeout(10)->selectRaw('1 AS value')->value('value'));
    }

    private function selectedNode(Builder $query): string
    {
        $node = $query->timeout(10)->selectRaw('hostName() AS host')->value('host');
        $this->assertTrue(in_array($node, ['clickhouse-1', 'clickhouse-2'], true), 'Expected a disposable ClickHouse node.');

        return $node;
    }

    private function stopHttpListener(string $node): void
    {
        // A stopped container can leave curl waiting on a cached IP. Timeouts never exercise failover.
        $this->compose(['exec', '-T', $node, 'clickhouse-client', '--query', 'SYSTEM STOP LISTEN HTTP']);
    }

    private function startHttpListener(string $node): void
    {
        $this->compose(['exec', '-T', $node, 'clickhouse-client', '--query', 'SYSTEM START LISTEN HTTP']);
    }

    private function assertFailedNode(string $node, QueryException $exception): void
    {
        $failure = $exception->getPrevious();
        $this->assertInstanceOf(ConnectionException::class, $failure);
        $this->assertGreaterThan(0, $failure->getCode());
        $this->assertNotSame(CURLE_OPERATION_TIMEDOUT, $failure->getCode());

        $configuration = config()->array('database.connections.' . ($node === 'clickhouse-1' ? 'clickhouse' : 'clickhouse_secondary'));
        $this->assertContains(parse_url($exception->endpoint, PHP_URL_HOST), (array) $configuration['host']);
        $this->assertSame($configuration['port'], parse_url($exception->endpoint, PHP_URL_PORT));
    }
}
