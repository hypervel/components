<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Console\Migrations\FreshDatabaseConnections;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use Hypervel\Foundation\Testing\Traits\CanConfigureMigrationCommands;
use RuntimeException;
use Throwable;

trait DatabaseMigrations
{
    use CanConfigureMigrationCommands;
    use InteractsWithParallelDatabase;

    private ?FreshDatabaseConnections $freshDatabaseConnections = null;

    /**
     * Define hooks to migrate the database before and after each test.
     */
    public function runDatabaseMigrations(): void
    {
        $this->ensureParallelDatabaseExists();

        $this->beforeRefreshingDatabase();
        $connections = $this->freshDatabaseConnections ??= new FreshDatabaseConnections;

        // Artisan would otherwise start a separate coroutine when called directly from setUp().
        $this->runInCoroutine(fn () => $connections->capture($this->refreshTestDatabase(...)));
        $this->afterRefreshingDatabase();
    }

    /**
     * Refresh a conventional test database.
     */
    protected function refreshTestDatabase(): void
    {
        // Run internal migrations unmocked so this trait works without Mockery.
        if ($this->realArtisan('migrate:fresh', $this->migrateFreshUsing()) !== 0) {
            throw new RuntimeException('Unable to refresh the test database.');
        }

        $this->app->make(Kernel::class)->setArtisan(null);
    }

    /**
     * Clean up every refreshed database even if one connection fails.
     */
    protected function wipeRefreshedDatabases(): void
    {
        $connections = $this->freshDatabaseConnections;
        $this->freshDatabaseConnections = null;

        if ($connections === null) {
            return;
        }

        // A refresh can fail after wiping one database but before running migrations.
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$parallelDatabaseMigrated = false;
        $failure = null;

        foreach ($connections->names() as $name) {
            try {
                $connections->wipe($this->app->make('db'), $name);
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Perform any work that should take place before the database has started refreshing.
     */
    protected function beforeRefreshingDatabase(): void
    {
        // ...
    }

    /**
     * Perform any work that should take place once the database has finished refreshing.
     */
    protected function afterRefreshingDatabase(): void
    {
        // ...
    }
}
