<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Exception;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Testing\ParallelTesting;
use RuntimeException;

use function touch;

class DatabaseTransactionsTest extends DatabaseTestCase
{
    protected static string $databaseDirectory;

    protected static string $readPath;

    protected static string $writePath;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $filesystem = new Filesystem;
        static::$databaseDirectory = ParallelTesting::tempDir('DatabaseTransactionsTest');
        $filesystem->deleteDirectory(static::$databaseDirectory);
        $filesystem->ensureDirectoryExists(static::$databaseDirectory);

        static::$readPath = static::$databaseDirectory . '/read.sqlite';
        static::$writePath = static::$databaseDirectory . '/write.sqlite';
        touch(static::$readPath);
        touch(static::$writePath);
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem)->deleteDirectory(static::$databaseDirectory);

        parent::tearDownAfterClass();
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'database.connections.second_connection' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
            'database.connections.transaction_readwrite' => [
                'driver' => 'sqlite',
                'read' => [
                    'database' => static::$readPath,
                ],
                'write' => [
                    'database' => static::$writePath,
                ],
            ],
        ]);
    }

    public function testTransactionCallbacks(): void
    {
        [$firstObject, $secondObject, $thirdObject] = [
            new TestObjectForTransactions,
            new TestObjectForTransactions,
            new TestObjectForTransactions,
        ];

        DB::transaction(function () use ($secondObject, $firstObject) {
            DB::afterCommit(fn () => $firstObject->handle());

            DB::transaction(function () use ($secondObject) {
                DB::afterCommit(fn () => $secondObject->handle());
            });
        });

        $this->assertTrue($firstObject->ran);
        $this->assertTrue($secondObject->ran);
        $this->assertEquals(1, $firstObject->runs);
        $this->assertEquals(1, $secondObject->runs);
        $this->assertFalse($thirdObject->ran);
    }

    public function testTransactionCallbacksDoNotInterfereWithOneAnother(): void
    {
        [$firstObject, $secondObject, $thirdObject] = [
            new TestObjectForTransactions,
            new TestObjectForTransactions,
            new TestObjectForTransactions,
        ];

        // The problem here is that we're initiating a base transaction, and then two nested transactions.
        // Although these two nested transactions are not the same, they share the same level (2).
        // Since they are not the same, the latter one failing should not affect the first one.
        DB::transaction(function () use ($thirdObject, $secondObject, $firstObject) { // Adds a transaction @ level 1
            DB::transaction(function () use ($firstObject) { // Adds a transaction @ level 2
                DB::afterCommit(fn () => $firstObject->handle()); // Adds a callback to be executed after transaction level 2 is committed
            });

            DB::afterCommit(fn () => $secondObject->handle()); // Adds a callback to be executed after transaction 1 @ lvl 1

            try {
                DB::transaction(function () use ($thirdObject) { // Adds a transaction 3 @ level 2
                    DB::afterCommit(fn () => $thirdObject->handle());
                    throw new Exception; // This should only affect callback 3, not 1, even though both share the same transaction level.
                });
            } catch (Exception) {
            }
        });

        $this->assertTrue($firstObject->ran);
        $this->assertTrue($secondObject->ran);
        $this->assertEquals(1, $firstObject->runs);
        $this->assertEquals(1, $secondObject->runs);
        $this->assertFalse($thirdObject->ran);
    }

    public function testTransactionsDoNotAffectDifferentConnections(): void
    {
        [$firstObject, $secondObject, $thirdObject] = [
            new TestObjectForTransactions,
            new TestObjectForTransactions,
            new TestObjectForTransactions,
        ];

        DB::transaction(function () use ($secondObject, $firstObject, $thirdObject) {
            DB::transaction(function () use ($secondObject) {
                DB::afterCommit(fn () => $secondObject->handle());
            });

            DB::afterCommit(fn () => $firstObject->handle());

            try {
                DB::connection('second_connection')->transaction(function () use ($thirdObject) {
                    // Register through the connection that owns this transaction.
                    DB::connection('second_connection')->afterCommit(fn () => $thirdObject->handle());

                    throw new Exception;
                });
            } catch (Exception) {
            }
        });

        $this->assertTrue($firstObject->ran);
        $this->assertTrue($secondObject->ran);
        $this->assertFalse($thirdObject->ran);
    }

    public function testAfterCommitCallbacksFollowTheirNamedConnection(): void
    {
        $calls = [];
        $default = DB::connection();
        $second = DB::connection('second_connection');

        $default->beginTransaction();
        $second->beginTransaction();

        $default->afterCommit(function () use (&$calls): void {
            $calls[] = 'default';
        });

        $second->commit();
        $this->assertSame([], $calls);

        $default->commit();
        $this->assertSame(['default'], $calls);
    }

    public function testAfterCommitCallbacksAreDiscardedWithTheirNamedConnectionRollback(): void
    {
        $calls = [];
        $default = DB::connection();
        $second = DB::connection('second_connection');

        $default->beginTransaction();
        $second->beginTransaction();

        $default->afterCommit(function () use (&$calls): void {
            $calls[] = 'default';
        });

        $default->rollBack();
        $second->commit();

        $this->assertSame([], $calls);
    }

    public function testAfterRollbackCallbacksFollowTheirNamedConnection(): void
    {
        $calls = [];
        $default = DB::connection();
        $second = DB::connection('second_connection');

        $default->beginTransaction();
        $second->beginTransaction();

        $default->afterRollBack(function () use (&$calls): void {
            $calls[] = 'default';
        });

        $second->rollBack();
        $this->assertSame([], $calls);

        $default->rollBack();
        $this->assertSame(['default'], $calls);
    }

    public function testAfterCommitRunsImmediatelyWhenOnlyAnotherConnectionHasATransaction(): void
    {
        $calls = [];
        $default = DB::connection();
        $second = DB::connection('second_connection');

        $second->beginTransaction();

        $default->afterCommit(function () use (&$calls): void {
            $calls[] = 'default';
        });

        $this->assertSame(['default'], $calls);

        $second->rollBack();
    }

    public function testAfterRollbackDoesNotFollowAnotherConnectionTransaction(): void
    {
        $calls = [];
        $default = DB::connection();
        $second = DB::connection('second_connection');

        $second->beginTransaction();

        $default->afterRollBack(function () use (&$calls): void {
            $calls[] = 'default';
        });

        $second->rollBack();

        $this->assertSame([], $calls);
    }

    public function testSuffixedConnectionsUseBaseNameForTransactionCallbacks(): void
    {
        $afterCommitRan = false;
        $write = DB::connection('transaction_readwrite::write');
        $read = DB::connection('transaction_readwrite::read');

        $this->assertSame('transaction_readwrite', $write->getName());
        $this->assertSame('transaction_readwrite', $read->getName());

        $write->transaction(function () use ($write, &$afterCommitRan) {
            DB::connection('transaction_readwrite::read')->select('select 1');

            $write->afterCommit(function () use (&$afterCommitRan) {
                $afterCommitRan = true;
            });
        });

        $this->assertTrue($afterCommitRan);
    }

    public function testAfterRollbackCallbacksAreExecuted(): void
    {
        $afterCommitRan = false;
        $afterRollbackRan = false;

        try {
            DB::transaction(function () use (&$afterCommitRan, &$afterRollbackRan) {
                DB::afterCommit(function () use (&$afterCommitRan) {
                    $afterCommitRan = true;
                });

                DB::afterRollBack(function () use (&$afterRollbackRan) {
                    $afterRollbackRan = true;
                });

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Ignore the expected rollback exception.
        }

        $this->assertFalse($afterCommitRan);
        $this->assertTrue($afterRollbackRan);
    }

    public function testSuffixedConnectionsUseBaseNameForRollbackCallbacks(): void
    {
        $afterCommitRan = false;
        $afterRollbackRan = false;
        $write = DB::connection('transaction_readwrite::write');

        try {
            $write->transaction(function () use ($write, &$afterCommitRan, &$afterRollbackRan) {
                DB::connection('transaction_readwrite::read')->select('select 1');

                $write->afterCommit(function () use (&$afterCommitRan) {
                    $afterCommitRan = true;
                });
                $write->afterRollBack(function () use (&$afterRollbackRan) {
                    $afterRollbackRan = true;
                });

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // Ignore the expected rollback exception.
        }

        $this->assertFalse($afterCommitRan);
        $this->assertTrue($afterRollbackRan);
    }
}

class TestObjectForTransactions
{
    public bool $ran = false;

    public int $runs = 0;

    public function handle(): void
    {
        $this->ran = true;
        ++$this->runs;
    }
}
