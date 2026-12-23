<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Capsule\Manager as Capsule;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PDO;
use RuntimeException;

class DatabaseTransactionsTest extends TestCase
{
    use VerifiesDoubles;

    public function testBeginTransactionRestoresTheDispatcherWhenItFails(): void
    {
        $failure = new RuntimeException('Transaction begin failed.');
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('setTransactionManager');
        $connection->expects('getEventDispatcher')->returns($dispatcher);
        $connection->expects('unsetEventDispatcher')->ordered();
        $connection->expects('beginTransaction')->throws($failure)->ordered();
        $connection->expects('setEventDispatcher')->with(Argument::same($dispatcher))->ordered();
        $testCase = $this->createTestCase($connection);

        try {
            $testCase->beginDatabaseTransactionWork();
            $this->fail('Expected the transaction begin failure to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testTestTransactionIsRolledBack(): void
    {
        $testCase = $this->createTestCaseWithDatabases();
        $testCase->beginDatabaseTransactionWork();

        $connection = $testCase->app->make('db')->connection('first');
        $pdo = $connection->getPdo();

        $testCase->rollbackDatabaseTransactionWork();

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testExceptionIsThrownWhenTheTestCommitsItsTransaction(): void
    {
        $testCase = $this->createTestCaseWithDatabases();
        $testCase->beginDatabaseTransactionWork();

        $secondPdo = $testCase->app->make('db')->connection('second')->getPdo();
        $testCase->app->make('db')->connection('first')->commit();

        try {
            $testCase->rollbackDatabaseTransactionWork();
            $this->fail('Expected the ended transaction to be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'The test transaction on the [first] database connection was ended before the test finished, so anything the test wrote after that was not rolled back. This is usually caused by committing the transaction or by rolling back a transaction that was never started.',
                $exception->getMessage(),
            );
        }

        $this->assertFalse($secondPdo->inTransaction());
    }

    public function testExceptionIsThrownWhenTheTestRollsBackATransactionItNeverStarted(): void
    {
        $testCase = $this->createTestCaseWithDatabases();
        $testCase->beginDatabaseTransactionWork();

        $testCase->app->make('db')->connection('first')->rollBack();
        $testCase->app->make('db')->connection('second')->rollBack();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^The test transaction on the \[first, second\] database connection was ended/');

        $testCase->rollbackDatabaseTransactionWork();
    }

    public function testNoExceptionIsThrownWhenTheTestPurgesTheConnection(): void
    {
        $testCase = $this->createTestCaseWithDatabases();
        $testCase->beginDatabaseTransactionWork();

        $testCase->app->make('db')->purge('first');

        $testCase->rollbackDatabaseTransactionWork();

        $this->assertNotInstanceOf(PDO::class, $testCase->app->make('db')->connection('first')->getRawPdo());
    }

    public function testTestTransactionIsRolledBackWhenTheTestLeavesATransactionOpen(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo, ':memory:');
        $testCase = $this->createTestCase($connection);

        // The wrapper transaction, followed by one the test leaves open.
        $connection->beginTransaction();
        $connection->beginTransaction();

        $testCase->rollbackDatabaseTransactionWork();

        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testRollbackRestoresTheDispatcherWhenItFails(): void
    {
        $failure = new RuntimeException('Transaction rollback failed.');
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getEventDispatcher')->returns($dispatcher);
        $connection->expects('unsetEventDispatcher')->ordered();
        $connection->expects('forgetRecordModificationState')->ordered();
        $connection->expects('rollBack')->throws($failure)->ordered();
        $connection->expects('setEventDispatcher')->with(Argument::same($dispatcher))->ordered();
        $testCase = $this->createTestCase($connection);

        try {
            $testCase->rollbackDatabaseTransactionWork();
            $this->fail('Expected the transaction rollback failure to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testThrowingRollbackCallbackDoesNotStrandTheOtherTransaction(): void
    {
        $database = Double::for(DatabaseManager::class)->strict();
        $first = new SQLiteConnection(new PDO('sqlite::memory:'), config: ['name' => 'first']);
        $second = new SQLiteConnection(new PDO('sqlite::memory:'), config: ['name' => 'second']);
        $database->expects('connection')->with('first')->times(2)->returns($first);
        $database->expects('connection')->with('second')->times(2)->returns($second);
        $app = new Container;
        $app->instance('db', $database);
        $testCase = new DatabaseTransactionsTestCase($app);
        $testCase->connectionsToTransact = ['first', 'second'];
        $testCase->beginDatabaseTransactionWork();
        $first->beginTransaction();
        $failure = new RuntimeException('Rollback callback failed.');
        $first->afterRollBack(static fn () => throw $failure);

        try {
            $testCase->rollbackDatabaseTransactionWork();
            $this->fail('Expected the rollback callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse($second->inTransaction());
    }

    /**
     * Create a test case with two in-memory databases.
     */
    private function createTestCaseWithDatabases(): DatabaseTransactionsTestCase
    {
        $capsule = new Capsule($app = new Container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'first');
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'second');
        $app->instance('db', $capsule->getDatabaseManager());

        $testCase = new DatabaseTransactionsTestCase($app);
        $testCase->connectionsToTransact = ['first', 'second'];

        return $testCase;
    }

    /**
     * Create a test case for the given connection.
     */
    private function createTestCase(Connection $connection): DatabaseTransactionsTestCase
    {
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with(null)->returns($connection);
        $app = new Container;
        $app->instance('db', $database);

        return new DatabaseTransactionsTestCase($app);
    }
}

class DatabaseTransactionsTestCase
{
    use DatabaseTransactions {
        beginDatabaseTransactionWork as public;
        rollbackDatabaseTransactionWork as public;
    }

    public array $connectionsToTransact = [null];

    /**
     * Create a test case without automatic database lifecycle hooks.
     */
    public function __construct(public Container $app)
    {
    }
}
