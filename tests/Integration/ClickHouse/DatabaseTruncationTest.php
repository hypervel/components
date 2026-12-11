<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Tests\Integration\ClickHouse\Fixtures\NativeRecordSeeder;

#[ResetRefreshDatabaseState]
class DatabaseTruncationTest extends TestCase
{
    use DatabaseTruncation;

    protected array $exceptTables = ['native_preserved'];

    protected string $seeder = NativeRecordSeeder::class;

    protected int $truncated = 0;

    /**
     * Keep whole-schema resets separate from other native test fixtures.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase !== null) {
            $this->clickHouseTestDatabase .= '_truncation';
            $app->make('config')->set('database.connections.clickhouse.database', $this->clickHouseTestDatabase);
            $this->configureParallelDatabaseName($app);
        }
    }

    /**
     * Register migrations before the native reset trait runs.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/Fixtures/NativeMigrations');
    }

    /**
     * Observe the native after-truncation hook independently of initial migration.
     */
    protected function afterTruncatingDatabase(): void
    {
        ++$this->truncated;
    }

    /**
     * Remove this class's tables even when reset assertions fail.
     */
    protected function destroyDatabaseMigrations(): void
    {
        $this->runInCoroutine(function (): void {
            $schema = ClickHouse::connection()->getSchemaBuilder();

            foreach (['native_records', 'native_preserved', 'native_keys', 'migrations'] as $table) {
                $schema->dropIfExists($table);
            }
        });
    }

    public function testNativeTruncationRetainsSchemaLedgerExclusionsAndSeederHooks(): void
    {
        $connection = ClickHouse::connection();
        $dispatcher = $connection->getEventDispatcher();
        $identity = $connection->scalar("SELECT uuid FROM system.tables WHERE database = currentDatabase() AND name = 'native_records'", [], false);
        $this->assertDatabaseHas('native_records', ['id' => 1, 'label' => 'seeded'], 'clickhouse');
        $this->assertDatabaseCount('migrations', 1, 'clickhouse');
        $connection->table('native_preserved')->insert(['id' => 9, 'label' => 'fixture']);
        $connection->getSchemaBuilder()->create('native_keys', function (Blueprint $table): void {
            $table->uint64('id')->primary();
            $table->string('value');
            $table->engine('EmbeddedRocksDB');
        });

        foreach ([1, 2] as $round) {
            foreach (['original', 'replacement'] as $value) {
                $connection->table('native_keys')->insertRows([['id' => 1, 'value' => $value]], options: InsertOptions::make()->synchronous());
            }

            $this->assertDatabaseCount('native_keys', 1, 'clickhouse');
            $this->assertDatabaseHas('native_keys', ['id' => 1, 'value' => 'replacement'], 'clickhouse');
            $connection->table('native_records')->insert(['id' => 2, 'label' => 'test']);
            $this->assertDatabaseCount('native_records', 2, 'clickhouse');
            $this->truncateDatabaseTables();
            $this->assertSame($round, $this->truncated);
            $this->assertSame($dispatcher, $connection->getEventDispatcher());
            $this->assertSame(0, $connection->transactionLevel());
            $this->assertDatabaseCount('native_records', 1, 'clickhouse');
            $this->assertDatabaseMissing('native_records', ['id' => 2], 'clickhouse');
            $this->assertDatabaseHas('native_records', ['id' => 1, 'label' => 'seeded'], 'clickhouse');
            $this->assertDatabaseHas('native_preserved', ['id' => 9, 'label' => 'fixture'], 'clickhouse');
            $this->assertDatabaseCount('migrations', 1, 'clickhouse');
            $this->assertDatabaseCount('native_keys', 0, 'clickhouse');
            $this->assertSame($identity, $connection->scalar("SELECT uuid FROM system.tables WHERE database = currentDatabase() AND name = 'native_records'", [], false));
        }
    }
}
