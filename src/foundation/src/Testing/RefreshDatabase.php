<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Closure;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use Hypervel\Foundation\Testing\Traits\CanConfigureMigrationCommands;
use LogicException;

use function property_exists;

trait RefreshDatabase
{
    use CanConfigureMigrationCommands;
    use InteractsWithParallelDatabase;

    /**
     * Seed fixtures that need the test's wrapper transaction.
     *
     * @var null|(Closure($this): void)
     */
    protected ?Closure $seedAfterRefresh = null;

    /**
     * Define hooks to migrate the database before and after each test.
     *
     * For tests using RunTestsInCoroutine, the transaction and post-refresh
     * hooks are deferred to setUpRefreshDatabaseInCoroutine() to keep all
     * transaction state in the same coroutine.
     */
    public function refreshDatabase(): void
    {
        $this->ensureParallelDatabaseExists();

        $this->beforeRefreshingDatabase();

        // Restore in-memory database BEFORE migrations for all tests.
        // This ensures the correct ordering: restore cached PDO → run migrations → begin transaction.
        // For in-memory SQLite, this avoids overwriting a freshly migrated schema later.
        if ($this->usingInMemoryDatabases()) {
            $this->restoreInMemoryDatabase();
        }

        $this->refreshTestDatabase();

        // For coroutine tests, this runs in setUpRefreshDatabaseInCoroutine()
        // to maintain correct ordering: transaction → afterRefreshing → test
        if (! $this->runsTestsInCoroutine()) {
            $this->finishDatabaseRefresh();
        }

        // Coroutine refresh hooks run after outer trait setup. Publish schema readiness now so
        // DatabaseTruncation can retain its PDOs before the per-test transaction begins.
        RefreshDatabaseState::$migrated = true;
    }

    /**
     * Restore the in-memory database between tests.
     */
    protected function restoreInMemoryDatabase(): void
    {
        $database = $this->app->make('db');
        $resolver = $this->app->bound('db.resolver') ? $this->app->make('db.resolver') : null;

        foreach ($this->connectionsToTransact() as $name) {
            $connectionName = $name ?? $this->getRefreshConnection();

            if (isset(RefreshDatabaseState::$inMemoryConnections[$connectionName])) {
                // A lease loses setPdo() on release; restore the pool's shared database instead.
                if ($resolver instanceof DatabaseConnectionResolver
                    && $resolver->restoreInMemoryPdoIfPooled($name, RefreshDatabaseState::$inMemoryConnections[$connectionName])) {
                    continue;
                }

                $connection = $database->connection($name);

                if (! $connection instanceof PdoConnection) {
                    throw new LogicException('In-memory SQLite database testing requires a PDO-backed connection.');
                }

                $connection
                    ->setPdo(RefreshDatabaseState::$inMemoryConnections[$connectionName])
                    ->setEventDispatcher($this->app->make(Dispatcher::class));
            }
        }
    }

    /**
     * Determine if any of the connections transacting is using in-memory databases.
     */
    protected function usingInMemoryDatabases(): bool
    {
        foreach ($this->connectionsToTransact() as $name) {
            if ($this->usingInMemoryDatabase($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a given database connection is an in-memory database.
     */
    protected function usingInMemoryDatabase(?string $name = null): bool
    {
        $config = $this->app->make('config');
        $name ??= $this->getRefreshConnection();
        $configuration = $config->nullableArray("database.connections.{$name}", null);

        return $configuration !== null
            && SQLiteDatabase::isInMemoryConfiguration($configuration);
    }

    /**
     * Refresh a conventional test database.
     *
     * Runs migrations if needed. For non-coroutine tests, also starts the
     * wrapper transaction. For coroutine tests, transaction handling is
     * deferred to setUpRefreshDatabaseInCoroutine().
     */
    protected function refreshTestDatabase(): void
    {
        $hasMockConsoleOutput = property_exists($this, 'mockConsoleOutput');
        $shouldMockOutput = $hasMockConsoleOutput ? $this->mockConsoleOutput : null;

        try {
            if ($hasMockConsoleOutput) {
                $this->mockConsoleOutput = false;
            }

            $migrateRefresh = property_exists($this, 'migrateRefresh') && (bool) $this->migrateRefresh;
            if (
                $migrateRefresh
                || ! RefreshDatabaseState::$migrated
                || $this->hasMissingInMemoryDatabaseForRefresh()
            ) {
                RefreshDatabaseState::$migrated = false;
                RefreshDatabaseState::$parallelDatabaseMigrated = false;

                if (isset(class_uses_recursive(static::class)[DatabaseTruncation::class])) {
                    static::$allTables = [];
                }

                if ($this->shouldDispatchMigrationEvents()) {
                    $this->migrateDatabases();
                } else {
                    $this->migrateDatabasesWithoutEvents();
                }

                $this->app->make(Kernel::class)->setArtisan(null);

                $this->updateLocalCacheOfInMemoryDatabases();

                if ($migrateRefresh) {
                    $this->migrateRefresh = false;
                }
            }
        } finally {
            if ($hasMockConsoleOutput) {
                $this->mockConsoleOutput = $shouldMockOutput;
            }
        }

        // For coroutine tests, transaction handling happens in setUpRefreshDatabaseInCoroutine()
        if (! $this->runsTestsInCoroutine()) {
            $this->beginDatabaseTransactionWork();

            $this->beforeApplicationDestroyed(function () {
                $this->rollbackDatabaseTransactionWork();
            });
        }
    }

    /**
     * Determine if a transacting in-memory database is missing its cached PDO.
     */
    protected function hasMissingInMemoryDatabaseForRefresh(): bool
    {
        foreach ($this->connectionsToTransact() as $name) {
            $connectionName = $name ?? $this->getRefreshConnection();

            if (
                $this->usingInMemoryDatabase($name)
                && ! isset(RefreshDatabaseState::$inMemoryConnections[$connectionName])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Update locally cached in-memory PDO connections after migration.
     */
    protected function updateLocalCacheOfInMemoryDatabases(): void
    {
        $database = null;

        foreach ($this->connectionsToTransact() as $name) {
            if (! $this->usingInMemoryDatabase($name)) {
                continue;
            }

            $database ??= $this->app->make('db');
            $connectionName = $name ?? $this->getRefreshConnection();
            $connection = $database->connection($name);

            if (! $connection instanceof PdoConnection) {
                throw new LogicException('In-memory SQLite database testing requires a PDO-backed connection.');
            }

            RefreshDatabaseState::$inMemoryConnections[$connectionName] = $connection->getPdo();
        }
    }

    /**
     * Migrate the database.
     */
    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
    }

    /**
     * Migrate the database without dispatching database events.
     */
    protected function migrateDatabasesWithoutEvents(): void
    {
        $database = $this->app->make('db');

        $dispatchers = [];

        foreach ($this->connectionsToTransact() as $name) {
            $connection = $database->connection($name);

            $dispatchers[] = [$connection, $connection->getEventDispatcher()];

            $connection->unsetEventDispatcher();
        }

        try {
            $this->migrateDatabases();
        } finally {
            foreach ($dispatchers as [$connection, $dispatcher]) {
                if ($dispatcher !== null) {
                    $connection->setEventDispatcher($dispatcher);
                }
            }
        }
    }

    /**
     * Start database transaction in the test coroutine.
     *
     * Called by RunTestsInCoroutine before the test runs. Maintains correct
     * ordering: transaction starts, then afterRefreshingDatabase runs, then
     * test executes. This keeps all transaction state in the same coroutine.
     *
     * Note: restoreInMemoryDatabase() runs earlier in refreshDatabase() before
     * migrations, which is the correct ordering for in-memory SQLite.
     */
    protected function setUpRefreshDatabaseInCoroutine(): void
    {
        $this->beginDatabaseTransactionWork();
        $this->finishDatabaseRefresh();
    }

    /**
     * Run per-test hooks once the wrapper transaction is active.
     */
    private function finishDatabaseRefresh(): void
    {
        $this->afterRefreshingDatabase();

        $seeder = $this->seedAfterRefresh;
        $this->seedAfterRefresh = null;

        if ($seeder !== null) {
            $seeder($this);
        }
    }

    /**
     * Rollback database transaction in the test coroutine.
     *
     * Called by RunTestsInCoroutine after the test runs.
     */
    protected function tearDownRefreshDatabaseInCoroutine(): void
    {
        $this->rollbackDatabaseTransactionWork();
    }

    /**
     * Start transactions on all connections.
     */
    protected function beginDatabaseTransactionWork(): void
    {
        $database = $this->app->make('db');
        $connections = $this->connectionsToTransact();

        // Create a testing-aware transaction manager that properly handles afterCommit callbacks
        $this->app->instance(
            'db.transactions',
            $transactionsManager = new DatabaseTransactionsManager($connections)
        );

        $transactionsManager->beginTransactions($database);
    }

    /**
     * Rollback transactions on all connections.
     */
    protected function rollbackDatabaseTransactionWork(): void
    {
        $database = $this->app->make('db');

        foreach ($this->connectionsToTransact() as $name) {
            $connection = $database->connection($name);
            $dispatcher = $connection->getEventDispatcher();

            $connection->unsetEventDispatcher();

            try {
                if (! $connection->inTransaction()) {
                    RefreshDatabaseState::$migrated = false;
                }

                $connection->forgetRecordModificationState();
                $connection->rollBack(0);
            } finally {
                if ($dispatcher !== null) {
                    $connection->setEventDispatcher($dispatcher);
                }
            }
        }
    }

    /**
     * The database connections that should have transactions.
     */
    protected function connectionsToTransact(): array
    {
        return property_exists($this, 'connectionsToTransact')
            ? $this->connectionsToTransact
            : [null];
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

    /**
     * Get the default database connection name.
     */
    protected function getRefreshConnection(): string
    {
        return $this->app
            ->make('config')
            ->string('database.default');
    }
}
