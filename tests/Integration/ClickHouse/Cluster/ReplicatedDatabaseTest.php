<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Cluster;

use Closure;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\MaterializedViewDefinition;
use Hypervel\ClickHouse\Schema\SqlSecurity;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\Group;

use function strtolower;

#[Group('clickhouse-cluster')]
class ReplicatedDatabaseTest extends TestCase
{
    protected string $database;

    /**
     * Configure both database replicas before resolving package services.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase === null || env('CLICKHOUSE_TEST_CLUSTER_SECONDARY_PORT') === null) {
            return;
        }

        $this->database = $this->clickHouseTestDatabase . '_replicated_' . strtolower(Str::random(12));
        $config = $app->make('config');

        foreach (['' => 'clickhouse', '_secondary' => 'clickhouse_secondary'] as $suffix => $source) {
            $configuration = $config->array('database.connections.' . $source);
            $configuration['database'] = $this->database;
            $configuration['cluster'] = null;
            $configuration['timeout'] = 30.0;
            $configuration['settings'] = [
                ...($configuration['settings'] ?? []),
                'database_replicated_enforce_synchronous_settings' => 0,
                'database_replicated_allow_heavy_create' => 0,
                'distributed_ddl_task_timeout' => 0,
                'lightweight_delete_mode' => 'lightweight_update',
                'lightweight_deletes_sync' => 0,
                'update_sequential_consistency' => 0,
            ];
            $config->set('database.connections.replicated_database' . $suffix, $configuration);
        }
    }

    public function testReplicaLocalUpdateAndAllReplicaDeletionAndTruncationWithoutAnExplicitClusterClause(): void
    {
        $this->withDatabase(function (Connection $primary, Connection $secondary): void {
            $schema = $primary->getSchemaBuilder()->timeout(30);
            $schema->create('events', function (Blueprint $table): void {
                $table->uint64('id');
                $table->string('label');
                $table->engine('ReplicatedMergeTree');
                $table->orderBy('id');
                $table->lightweightUpdates();
            });
            $primary->table('events')->insertRows([
                ['id' => 1, 'label' => 'first'], ['id' => 2, 'label' => 'second'],
            ], options: InsertOptions::make()->synchronous());
            $secondary->statement('SYSTEM SYNC REPLICA events');
            $secondary->statement('SYSTEM STOP FETCHES events');

            try {
                $this->assertSame(0, $primary->table('events')->where('id', 1)->timeout(30)->update(['label' => 'changed']));
                $this->assertSame('changed', $primary->table('events')->useWritePdo()->where('id', 1)->value('label'));
                $this->assertSame('first', $secondary->table('events')->where('id', 1)->value('label'));
            } finally {
                $secondary->statement('SYSTEM START FETCHES events');
            }

            $secondary->statement('SYSTEM SYNC REPLICA events');
            $this->assertSame('changed', $secondary->table('events')->where('id', 1)->value('label'));

            $this->assertSame(0, $primary->table('events')->where('id', 1)->timeout(30)
                ->settings(['lightweight_delete_mode' => 'lightweight_update_force', 'lightweight_deletes_sync' => 0])->delete());
            $this->assertSame(['2'], $primary->table('events')->pluck('id')->all());
            $this->assertSame(['2'], $secondary->table('events')->pluck('id')->all());
            $primary->table('events')->timeout(30)->truncate();
            $this->assertSame(0, $primary->table('events')->count());
            $this->assertSame(0, $secondary->table('events')->count());
        });
    }

    public function testPopulateRestrictionAppliesOnlyToOwnedReplicatedStorage(): void
    {
        $this->withDatabase(function (Connection $primary, Connection $secondary): void {
            $schema = $primary->getSchemaBuilder()->timeout(30);
            $schema->create('source', function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('ReplicatedMergeTree');
                $table->orderBy('id');
            });
            $primary->table('source')->insertRows([['id' => 1]], options: InsertOptions::make()->synchronous());
            $secondary->statement('SYSTEM SYNC REPLICA source');

            try {
                $schema->createMaterializedView('replicated_view', fn (MaterializedViewDefinition $view) => $view
                    ->engine('ReplicatedMergeTree')->orderBy('id')->populate()->sqlSecurity(SqlSecurity::Definer)
                    ->as(fn (Builder $query) => $query->from('source')->select('id')));
                $this->fail('Owned replicated POPULATE requires the explicit heavy-create policy.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('database_replicated_allow_heavy_create', $exception->getMessage());
            }

            $schema->createMaterializedView('local_view', fn (MaterializedViewDefinition $view) => $view
                ->engine('MergeTree')->orderBy('id')->populate()->sqlSecurity(SqlSecurity::Definer)
                ->as(fn (Builder $query) => $query->from('source')->select('id')));
            $schema->create('target', function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('MergeTree');
                $table->orderBy('id');
            });
            $schema->createMaterializedView('target_view', fn (MaterializedViewDefinition $view) => $view
                ->to('target')->populate()->sqlSecurity(SqlSecurity::Definer)
                ->as(fn (Builder $query) => $query->from('source')->select('id')));

            foreach ([$primary, $secondary] as $replica) {
                $this->assertSame(['1'], $replica->table('local_view')->pluck('id')->all());
                $this->assertSame(['1'], $replica->table('target')->pluck('id')->all());
            }
        });
    }

    public function testSchemaStateLoadAppliesDdlCompletionSettingsAcrossReplicas(): void
    {
        $this->withDatabase(function (Connection $primary, Connection $secondary): void {
            $files = new Filesystem;
            $directory = ParallelTesting::tempDir('ClickHouseClusterSchemaState');
            $files->deleteDirectory($directory);
            $files->makeDirectory($directory, 0755, true);
            $path = $directory . '/schema.sql';

            try {
                $schema = $primary->getSchemaBuilder()->timeout(30);
                $schema->create('events', function (Blueprint $table): void {
                    $table->uint64('id');
                    $table->string('label');
                    $table->engine('ReplicatedMergeTree');
                    $table->orderBy('id');
                });

                $primary->getSchemaState($files)->dump($primary, $path);
                $schema->drop('events');
                $this->assertFalse($secondary->getSchemaBuilder()->hasTable('events'));

                $primary->getSchemaState($files)->load($path);
                $this->assertTrue($primary->getSchemaBuilder()->hasTable('events'));
                $this->assertTrue($secondary->getSchemaBuilder()->hasTable('events'));
            } finally {
                $files->deleteDirectory($directory);
            }
        });
    }

    /**
     * Own the replicated database and all its tables for one test.
     *
     * @param Closure(Connection, Connection): void $callback
     */
    protected function withDatabase(Closure $callback): void
    {
        $bootstrap = ClickHouse::connection();
        $database = $bootstrap->getQueryGrammar()->wrapIdentifier($this->database);
        $path = $bootstrap->escape('/clickhouse/tests/databases/' . $this->database);
        $options = QueryOptions::make()->timeout(30)->settings(Connection::DDL_COMPLETION_SETTINGS);

        try {
            $bootstrap->statementResult("CREATE DATABASE {$database} ON CLUSTER replicated ENGINE = Replicated({$path}, 'shard-1', '{replica}')", options: $options);
            $callback(ClickHouse::connection('replicated_database'), ClickHouse::connection('replicated_database_secondary'));
        } finally {
            DB::purge('replicated_database');
            DB::purge('replicated_database_secondary');
            $bootstrap->statementResult('DROP DATABASE IF EXISTS ' . $database . ' ON CLUSTER replicated SYNC', options: $options);
        }
    }
}
