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

    /**
     * Define hooks to migrate the database before and after each test.
     */
    public function runDatabaseMigrations(): void
    {
        $this->ensureParallelDatabaseExists();

        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
    }

    /**
     * Refresh a conventional test database.
     */
    protected function refreshTestDatabase(): void
    {
        $options = $this->migrateFreshUsing();
        $connections = new FreshDatabaseConnections;

        // Run after package destroy hooks, even when Testbench prepends later callbacks.
        $this->beforeApplicationDestroyedCallbacks[] = function () use ($connections, $options): void {
            // A refresh can fail after wiping one database but before running migrations.
            RefreshDatabaseState::$migrated = false;
            RefreshDatabaseState::$parallelDatabaseMigrated = false;
            $failure = null;

            foreach ($connections->names() as $name) {
                try {
                    $connection = $connections->resolve($this->app->make('db'), $name);

                    if ($connection->transactionLevel() > 0) {
                        $connection->rollBack(0);
                    }

                    $schema = $connection->getSchemaBuilder();

                    if ($options['--drop-views'] ?? false) {
                        $schema->dropAllViews();
                    }

                    $schema->dropAllTables();

                    if ($options['--drop-types'] ?? false) {
                        $schema->dropAllTypes();
                    }
                } catch (Throwable $exception) {
                    $failure = Coroutine::preferCancellation($failure, $exception);
                }
            }

            if ($failure !== null) {
                throw $failure;
            }
        };

        if ($connections->capture(fn () => $this->realArtisan('migrate:fresh', $options)) !== 0) {
            throw new RuntimeException('Unable to refresh the test database.');
        }

        $this->app->make(Kernel::class)->setArtisan(null);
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
