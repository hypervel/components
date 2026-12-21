<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;

#[WithConfig('database.default', 'testing')]
#[WithConfig('database.connections.secondary', ['driver' => 'sqlite', 'database' => ':memory:'])]
class DatabaseTruncationWithDefaultOverrideTest extends TestCase
{
    use DatabaseTruncation;

    protected array $exceptTables = ['testing' => ['messages'], 'secondary' => ['settings']];

    /**
     * Select the secondary database before the test traits run.
     */
    protected function setUp(): void
    {
        $this->afterApplicationRefreshed(function (): void {
            DB::setDefaultConnection('secondary');
        });

        parent::setUp();
    }

    public function testReloadRetainsTheSelectedDatabaseAndAppliesItsExclusions(): void
    {
        $connection = DB::connection('secondary');
        $pdo = $connection->getPdo();

        foreach (['settings', 'messages'] as $table) {
            $connection->statement("create table {$table} (id integer primary key autoincrement)");
            $connection->table($table)->insert(['id' => 1]);
        }

        $this->reloadApplication();

        $this->assertSame(1, DB::table('settings')->count());
        $this->assertSame(0, DB::table('messages')->count());
        $this->assertSame($pdo, RefreshDatabaseState::$inMemoryConnections['secondary']);
    }
}
