<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Throwable;

use function method_exists;
use function property_exists;

trait LazilyRefreshDatabase
{
    use RefreshDatabase {
        refreshDatabase as baseRefreshDatabase;
        setUpRefreshDatabaseInCoroutine as baseSetUpRefreshDatabaseInCoroutine;
        tearDownRefreshDatabaseInCoroutine as baseTearDownRefreshDatabaseInCoroutine;
    }

    /**
     * Define hooks to migrate the database before and after each test.
     */
    public function refreshDatabase(): void
    {
        if (! $this->runsTestsInCoroutine()) {
            $this->setUpLazilyRefreshDatabaseInCoroutine();
        }

        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$lazilyRefreshed = false;
        });
    }

    /**
     * Register lazy database refresh hooks in the test coroutine.
     */
    protected function setUpLazilyRefreshDatabaseInCoroutine(): void
    {
        // Restore before registering callbacks: the first query already pins its pooled session.
        if ($this->usingInMemoryDatabases()) {
            $this->restoreInMemoryDatabase();
        }

        $database = $this->app->make('db');

        // Teardown can reset the shared schema state before its own queries finish.
        $refreshed = false;
        $callback = function () use (&$refreshed): void {
            if ($refreshed || RefreshDatabaseState::$lazilyRefreshed) {
                return;
            }

            $refreshed = true;
            RefreshDatabaseState::$lazilyRefreshed = true;
            $hasMockConsoleOutput = property_exists($this, 'mockConsoleOutput');
            $shouldMockOutput = $hasMockConsoleOutput ? $this->mockConsoleOutput : null;

            try {
                if ($hasMockConsoleOutput) {
                    $this->mockConsoleOutput = false;
                }

                $this->baseRefreshDatabase();

                if ($this->runsTestsInCoroutine()) {
                    $this->baseSetUpRefreshDatabaseInCoroutine();
                }
            } catch (Throwable $throwable) {
                $refreshed = false;
                RefreshDatabaseState::$lazilyRefreshed = false;

                throw $throwable;
            } finally {
                if ($hasMockConsoleOutput) {
                    $this->mockConsoleOutput = $shouldMockOutput;
                }
            }
        };

        foreach ($this->connectionsToTransact() as $connection) {
            $database->connection($connection)->beforeStartingTransaction($callback);
            $database->connection($connection)->beforeExecuting($callback);
        }

        if (method_exists($this, 'afterRegisteringLazyDatabaseRefresh')) {
            $this->afterRegisteringLazyDatabaseRefresh();
        }
    }

    /**
     * Roll back a lazily started transaction in the test coroutine.
     */
    protected function tearDownLazilyRefreshDatabaseInCoroutine(): void
    {
        if (RefreshDatabaseState::$lazilyRefreshed) {
            $this->baseTearDownRefreshDatabaseInCoroutine();
        }
    }

    /**
     * Defer eager refresh setup to the lazy trait hook.
     */
    protected function setUpRefreshDatabaseInCoroutine(): void
    {
    }

    /**
     * Defer eager refresh teardown to the lazy trait hook.
     */
    protected function tearDownRefreshDatabaseInCoroutine(): void
    {
    }
}
