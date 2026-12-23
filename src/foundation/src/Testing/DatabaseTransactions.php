<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use Hypervel\Foundation\Testing\Concerns\InteractsWithDatabaseTransactions;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use PDO;
use RuntimeException;

use function implode;
use function sprintf;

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
     *
     * @throws RuntimeException
     */
    protected function rollbackDatabaseTransactionWork(): void
    {
        $endedConnections = [];

        $this->rollbackTestTransactions(static function (Connection $connection) use (&$endedConnections): void {
            // A connection the test purged has no PDO until it is used again.
            if ($connection instanceof PdoConnection
                && $connection->transactionLevel() === 0
                && $connection->getRawPdo() instanceof PDO) {
                $endedConnections[] = $connection->getName();
            }
        });

        if ($endedConnections !== []) {
            throw new RuntimeException(sprintf(
                'The test transaction on the [%s] database connection was ended before the test finished, so anything the test wrote after that was not rolled back. This is usually caused by committing the transaction or by rolling back a transaction that was never started.',
                implode(', ', $endedConnections),
            ));
        }
    }
}
