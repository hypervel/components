<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseMigrationsTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * Isolate destructive migration lifecycle tests from other worker fixtures.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->clickHouseTestDatabase !== null) {
            $this->clickHouseTestDatabase .= '_migrations';
            $app->make('config')->set('database.connections.clickhouse.database', $this->clickHouseTestDatabase);
            $this->configureParallelDatabaseName($app);
        }
    }

    /**
     * Let the native trait own migration and rollback execution.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/Fixtures/NativeMigrations');
    }

    #[DataProvider('records')]
    public function testEachCaseStartsWithFreshNativeTables(int $id): void
    {
        $connection = ClickHouse::connection();
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertDatabaseEmpty('native_records', 'clickhouse');
        $this->assertDatabaseCount('migrations', 1, 'clickhouse');
        $connection->table('native_records')->insert(['id' => $id, 'label' => 'isolated']);
        $this->assertDatabaseHas('native_records', ['id' => $id, 'label' => 'isolated'], 'clickhouse');
        $this->assertDatabaseCount('native_records', 1, 'clickhouse');
    }

    /**
     * Exercise consecutive native setup and teardown cycles.
     */
    public static function records(): iterable
    {
        yield 'first cycle' => [1];
        yield 'second cycle' => [2];
    }
}
