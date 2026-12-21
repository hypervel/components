<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Foundation\Testing\Concerns\InteractsWithDatabaseTransactions;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;

trait DatabaseTransactions
{
    use InteractsWithDatabaseTransactions;
    use InteractsWithParallelDatabase;

    /**
     * Handle database transactions on the specified connections.
     *
     * For tests using RunTestsInCoroutine, this method does nothing - the actual
     * transaction work is done in setUpDatabaseTransactionsInCoroutine() to keep
     * all transaction state in the same coroutine.
     *
     * For non-coroutine tests, this starts the transaction immediately and
     * registers a rollback callback.
     */
    public function beginDatabaseTransaction(): void
    {
        $this->ensureParallelDatabaseExists();

        if ($this->runsTestsInCoroutine()) {
            return;
        }

        $this->startTestTransaction();
        $this->beforeApplicationDestroyed($this->rollbackActiveDatabaseTransaction(...));
    }

    /**
     * Start database transaction in the test coroutine.
     *
     * Called by RunTestsInCoroutine before the test runs. Keeps all transaction
     * state in the same coroutine, avoiding Context handoff issues.
     */
    protected function setUpDatabaseTransactionsInCoroutine(): void
    {
        $this->startTestTransaction();
    }

    /**
     * Rollback database transaction in the test coroutine.
     *
     * Called by RunTestsInCoroutine after the test runs.
     */
    protected function tearDownDatabaseTransactionsInCoroutine(): void
    {
        $this->rollbackActiveDatabaseTransaction();
    }

    /**
     * Rollback transactions on all connections.
     */
    protected function rollbackDatabaseTransactionWork(): void
    {
        $this->rollbackTestTransactions(checkForImplicitCommit: false);
    }
}
