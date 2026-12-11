<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Migrations\DatabaseMigrationRepository;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function strtolower;

#[Group('clickhouse-cluster')]
class MigrationRepositoryTest extends TestCase
{
    protected string $database;

    /**
     * Configure each supported ledger topology before resolving its connections.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase === null || env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT') === null) {
            return;
        }

        $this->database = $this->clickHouseTestDatabase . '_ledger_' . strtolower(Str::random(12));
        $config = $app->make('config');

        foreach (['atomic', 'replicated', 'local'] as $topology) {
            foreach (['' => 'clickhouse', '_secondary' => 'clickhouse_secondary'] as $suffix => $source) {
                $configuration = $config->array('database.connections.' . $source);
                $configuration['database'] = $this->database;
                $configuration['cluster'] = $topology === 'atomic' ? 'replicated' : null;
                $configuration['timeout'] = 30.0;
                $configuration['migrations_engine'] = $topology === 'local' ? 'MergeTree' : 'ReplicatedMergeTree';
                $config->set('database.connections.ledger_' . $topology . $suffix, $configuration);
            }
        }
    }

    #[DataProvider('ledgerTopologies')]
    public function testLedgerMetadataAndDataFollowTheirSeparateReplicationPolicies(string $topology): void
    {
        $bootstrap = ClickHouse::connection();
        $database = $bootstrap->getQueryGrammar()->wrapIdentifier($this->database);
        $engine = $topology === 'atomic'
            ? 'Atomic'
            : 'Replicated(' . $bootstrap->escape('/clickhouse/tests/databases/' . $this->database) . ", 'shard-1', '{replica}')";
        $name = 'ledger_' . $topology;
        $options = QueryOptions::make()->timeout(30)->settings(Connection::DDL_COMPLETION_SETTINGS);

        try {
            $bootstrap->statementResult('CREATE DATABASE ' . $database . ' ON CLUSTER replicated ENGINE = ' . $engine, options: $options);
            $primary = ClickHouse::connection($name);
            $secondary = ClickHouse::connection($name . '_secondary');
            $repository = new DatabaseMigrationRepository($this->app->make('db'), 'migrations');
            $repository->setSource($name);
            $repository->createRepository();

            $this->assertTrue($repository->repositoryExists());
            $this->assertTrue($secondary->getSchemaBuilder()->hasTable('migrations'));
            $this->assertSame(['migration', 'batch'], $secondary->getSchemaBuilder()->getColumnListing('migrations'));
            $this->assertSame(0, $repository->getLastBatchNumber());
            $repository->log('create_events', 1);
            $repository->log('add_label', 2);
            $this->assertSame(['create_events', 'add_label'], $repository->getRan());
            $this->assertSame(3, $repository->getNextBatchNumber());

            if ($topology === 'local') {
                // A Replicated database copies definitions, not ordinary MergeTree rows.
                $this->assertSame(0, $secondary->table('migrations')->count());
            } else {
                $secondary->statement('SYSTEM SYNC REPLICA migrations');
                $this->assertSame(['create_events', 'add_label'], $secondary->table('migrations')->orderBy('batch')->pluck('migration')->all());
            }

            $repository->delete((object) ['migration' => 'add_label']);
            $this->assertSame(['create_events'], $repository->getRan());
            $this->assertSame(1, $repository->getLastBatchNumber());

            if ($topology !== 'local') {
                $this->assertSame(['create_events'], $secondary->table('migrations')->pluck('migration')->all());
            }

            $repository->deleteRepository();
            $this->assertFalse($primary->getSchemaBuilder()->hasTable('migrations'));
            $this->assertFalse($secondary->getSchemaBuilder()->hasTable('migrations'));
        } finally {
            DB::purge($name);
            DB::purge($name . '_secondary');
            $bootstrap->statementResult('DROP DATABASE IF EXISTS ' . $database . ' ON CLUSTER replicated SYNC', options: $options);
        }
    }

    /**
     * Distinguish clustered DDL, replicated metadata, and replicated ledger data.
     */
    public static function ledgerTopologies(): iterable
    {
        yield 'ON CLUSTER with replicated tables' => ['atomic'];
        yield 'Replicated database with replicated tables' => ['replicated'];
        yield 'Replicated database with local tables' => ['local'];
    }
}
