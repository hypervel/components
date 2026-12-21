<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Foundation\Testing\DatabaseTransactionsManager;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Throwable;

use function property_exists;

trait InteractsWithDatabaseTransactions
{
    private bool $databaseTransactionActive = false;

    /**
     * Track the test transaction only after all connections have started.
     */
    private function startTestTransaction(): void
    {
        $this->beginDatabaseTransactionWork();
        $this->databaseTransactionActive = true;
    }

    /**
     * Roll back once, even if setup fails or the test reloads the application.
     */
    private function rollbackActiveDatabaseTransaction(): void
    {
        if ($this->databaseTransactionActive) {
            $this->databaseTransactionActive = false;
            $this->rollbackDatabaseTransactionWork();
        }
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
     * Roll back every connection even if a rollback callback throws.
     */
    private function rollbackTestTransactions(bool $checkForImplicitCommit): void
    {
        $database = $this->app->make('db');
        $failure = null;

        foreach ($this->connectionsToTransact() as $name) {
            try {
                $this->rollbackTestTransaction($database->connection($name), $checkForImplicitCommit);
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * End the test transaction without dispatching application events.
     */
    private function rollbackTestTransaction(Connection $connection, bool $checkForImplicitCommit): void
    {
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            if ($checkForImplicitCommit && ! $connection->inTransaction()) {
                RefreshDatabaseState::$migrated = false;
            }

            $connection->forgetRecordModificationState();

            // Laravel disconnects after rolling back one level. Hypervel keeps the connection
            // open, so roll back every level, including transactions the test left open.
            $connection->rollBack(0);
        } finally {
            if ($dispatcher !== null) {
                $connection->setEventDispatcher($dispatcher);
            }
        }
    }

    /**
     * The database connections that should have transactions.
     *
     * @return array<int, null|string>
     */
    protected function connectionsToTransact(): array
    {
        return property_exists($this, 'connectionsToTransact')
            ? $this->connectionsToTransact
            : [null];
    }
}
