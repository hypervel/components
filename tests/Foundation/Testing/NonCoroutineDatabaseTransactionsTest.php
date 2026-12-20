<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use LogicException;
use PDO;

#[WithConfig('database.default', 'testing')]
class NonCoroutineDatabaseTransactionsTest extends TestCase
{
    use DatabaseTransactions;

    protected bool $runTestsInCoroutine = false;

    private PDO $database;

    private bool $enablePool = false;

    /**
     * Enable pooling before the reloaded application boots.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.testing.pool.testing_enabled', $this->enablePool);
    }

    public function testRejectsAPooledTransactionBeforeTheTestCanWriteOutsideIt(): void
    {
        $this->enablePool = true;
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A test transaction on [testing] cannot outlive its setup coroutine.');

        $this->reloadApplication();
    }

    #[WithConfig('database.connections.secondary', ['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['testing_enabled' => true]])]
    public function testWritesAreRolledBackWithoutACoroutine(): void
    {
        $this->assertSame(1, DB::transactionLevel());

        $this->database = DB::connection()->getPdo();
        $this->database->exec('create table records (id integer)');
    }

    /**
     * Check the original database after the application's teardown callbacks.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        if (isset($this->database)) {
            $this->assertFalse($this->database->inTransaction());
            $this->assertSame(0, $this->database->query("select count(*) from sqlite_master where name = 'records'")->fetchColumn());
        }
    }
}
