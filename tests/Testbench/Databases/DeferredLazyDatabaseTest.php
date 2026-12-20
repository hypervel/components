<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\DefineDatabase;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;

use function Hypervel\Testbench\default_migration_path;
use function Hypervel\Testbench\workbench_path;

#[WithConfig('database.default', 'testing')]
class DeferredLazyDatabaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    private bool $reloading = false;

    /**
     * Load a second set of migrations after the first query has started the transaction.
     */
    protected function loadFixtures(): void
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));

        if ($this->runTestsInCoroutine || $this->reloading) {
            DB::table('testbench_users')->where('id', 1)->delete();
            $this->loadMigrationsFrom(default_migration_path('notifications'));
        }
    }

    /**
     * Use a fixed key so a repeated seed fails.
     */
    protected function defineDatabaseSeeders(): void
    {
        DB::table('testbench_users')->insert(['id' => 42, 'email' => 'seed@example.org', 'password' => 'secret']);
    }

    #[DefineDatabase('loadFixtures')]
    public function testDeferredDefinitionCanQueryAndLoadMoreMigrations(): void
    {
        $this->assertSame([42], DB::table('testbench_users')->pluck('id')->all());
        $this->assertTrue(Schema::hasTable('notifications'));
        $this->assertSame(1, DB::transactionLevel());
    }

    /**
     * Register lazy hooks during setup outside the test coroutine.
     */
    protected function useNonCoroutineSetup(): void
    {
        $this->runTestsInCoroutine = false;
    }

    #[DefineEnvironment('useNonCoroutineSetup')]
    #[DefineDatabase('loadFixtures')]
    public function testNonCoroutineReloadSeedsOnceWhenTheDefinitionTriggersRefresh(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('testbench_users')->where('id', 42)->count());
        $this->reloading = true;
        $this->reloadApplication();
        $this->assertSame([42], DB::table('testbench_users')->pluck('id')->all());
        $this->assertTrue(Schema::hasTable('notifications'));
        $this->assertSame(1, DB::transactionLevel());
    }
}
