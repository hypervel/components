<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Tests\Integration\ClickHouse\Fixtures\NativeRecordSeeder;

#[ResetRefreshDatabaseState]
class RefreshDatabaseWithTruncationTest extends TestCase
{
    use DatabaseTruncation;
    use RefreshDatabase;

    protected array $connectionsToTransact = ['testing'];

    protected array $connectionsToTruncate = ['clickhouse'];

    /**
     * Use SQLite as default and explicitly isolate the non-default native database.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'testing');
        $app->make('config')->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        $this->configureClickHouse($app);

        if ($this->clickHouseTestDatabase !== null) {
            $this->clickHouseTestDatabase .= '_hybrid_refresh';
            $database = $this->clickHouseTestDatabase;

            if (empty($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']) && ($token = env('TEST_TOKEN')) !== null) {
                $database = $this->parallelTestDatabase($database, (string) $token);
            }

            $app->make('config')->set('database.connections.clickhouse.database', $database);
        }
    }

    /**
     * Register both migration targets before the shared fresh command runs.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([__DIR__ . '/Fixtures/NativeMigrations', __DIR__ . '/Fixtures/RelationalMigrations']);
    }

    /**
     * Seed SQLite inside its transaction, independently of ClickHouse reset hooks.
     */
    protected function afterRefreshingDatabase(): void
    {
        DB::connection('testing')->table('transactional_records')->insert(['id' => 1, 'label' => 'relational seed']);
    }

    /**
     * Seed ClickHouse only after its own reset has completed.
     */
    protected function afterTruncatingDatabase(): void
    {
        $this->seed(NativeRecordSeeder::class);
    }

    /**
     * Remove the native tables after the hybrid lifecycle has finished.
     */
    protected function destroyDatabaseMigrations(): void
    {
        $this->runInCoroutine(function (): void {
            $schema = ClickHouse::connection()->getSchemaBuilder();
            $schema->dropIfExists('native_records');
            $schema->dropIfExists('native_preserved');
        });
    }

    public function testRefreshAndTruncationKeepTheirConnectionsAndSeedingSeparate(): void
    {
        $native = ClickHouse::connection();
        $relational = DB::connection('testing');
        $this->assertSame(1, $relational->transactionLevel());
        $this->assertSame(0, $native->transactionLevel());
        $this->assertDatabaseHas('transactional_records', ['id' => 1, 'label' => 'relational seed'], 'testing');
        $this->assertDatabaseHas('native_records', ['id' => 1, 'label' => 'seeded'], 'clickhouse');
        $this->assertDatabaseCount('migrations', 2, 'testing');
        $this->assertFalse($native->getSchemaBuilder()->hasTable('migrations'));

        $relational->table('transactional_records')->insert(['id' => 2, 'label' => 'keep in transaction']);
        $native->table('native_records')->insert(['id' => 2, 'label' => 'reset']);
        $this->truncateDatabaseTables();
        $this->assertSame(1, $relational->transactionLevel());
        $this->assertDatabaseCount('transactional_records', 2, 'testing');
        $this->assertDatabaseCount('native_records', 1, 'clickhouse');
        $this->assertDatabaseMissing('native_records', ['id' => 2], 'clickhouse');
        $this->assertSame($this->app->make('events'), $native->getEventDispatcher());
    }
}
