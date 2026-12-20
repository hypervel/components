<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;

#[WithConfig('database.default', 'testing')]
#[WithConfig('database.connections.testing.pool.testing_enabled', true)]
class NonCoroutineDatabaseMigrationsTest extends TestCase
{
    use DatabaseMigrations;

    protected bool $runTestsInCoroutine = false;

    /**
     * Run the migrations explicitly outside the setup coroutine.
     */
    protected function setUpDatabaseTraits(array $uses): void
    {
    }

    public function testReloadWipesTheOriginalDatabaseAndReleasesItsOnlySession(): void
    {
        $this->runDatabaseMigrations();
        $original = DB::connection()->getPdo();
        $original->exec('create table records (id integer)');

        $this->reloadApplication();

        $this->assertNotSame($original, DB::connection()->getPdo());
        $this->assertSame(0, $original->query("select count(*) from sqlite_master where name = 'records'")->fetchColumn());
    }
}
