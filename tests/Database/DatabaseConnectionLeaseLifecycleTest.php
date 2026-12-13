<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Closure;
use Hypervel\ConnectionPool\Events\ConnectionReleasing;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WeakReference;

use function array_key_exists;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function str_ends_with;
use function str_starts_with;

class DatabaseConnectionLeaseLifecycleTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    /**
     * Configure the production resolver for non-coroutine execution.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('app.stdout_log.level', []);
        $app->make('config')->set('database.connections.leases', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => [
                'testing_enabled' => true,
                'max_connections' => 1,
                'wait_timeout' => 0.1,
                'events' => [ConnectionReleasing::class],
            ],
        ]);
    }

    #[DataProvider('terminalReleases')]
    public function testTerminalCallbacksResolveTheirOwningConnection(bool $coroutine, bool $listenerFails): void
    {
        $resolver = $this->app->make('db.resolver');
        $pool = $this->app->make(PoolManager::class)->pool('leases');
        $connection = null;
        $builder = null;
        $callbacks = [];
        $registeredAfterCleanup = null;
        Event::listen(ConnectionReleasing::class, static function (ConnectionReleasing $event) use (&$callbacks, $listenerFails): void {
            $resolved = DB::connection();
            $callbacks[] = ['release', $resolved, $resolved->selectOne('select 2 as value')->value];

            if ($listenerFails) {
                throw new RuntimeException('Release listener failed after querying its owner.');
            }
        });
        $execute = static function () use (&$connection, &$builder, &$callbacks): void {
            DB::setDefaultConnection('leases');
            $connection = DB::connection();
            $builder = $connection->query()->selectRaw('1 as value');
            $connection->beginTransaction();
            $connection->afterRollBack(static function () use (&$callbacks): void {
                $resolved = DB::connection();
                $callbacks[] = ['rollback', $resolved, $resolved->selectOne('select 1 as value')->value];
            });
        };

        try {
            if ($coroutine) {
                $this->runInCoroutine(static function () use ($execute, &$registeredAfterCleanup): void {
                    Coroutine::defer(static function () use (&$registeredAfterCleanup): void {
                        $registeredAfterCleanup = array_key_exists('leases', DB::getConnections());
                    });
                    $execute();
                });
            } else {
                $execute();
                $resolver->releaseConnections();
                $registeredAfterCleanup = array_key_exists('leases', DB::getConnections());
                $this->assertSame(config('database.default'), DB::getDefaultConnection());
            }

            $this->assertSame([['rollback', $connection, 1], ['release', $connection, 2]], $callbacks);
            $this->assertFalse($registeredAfterCleanup);
            $this->assertSame(0, $connection->transactionLevel());
            $this->assertSame(0, $pool->getBorrowedCount());
            $this->assertSame(1, $pool->getIdleCount());

            try {
                $builder->first();
                $this->fail('Expected the finished connection owner to reject a new borrow.');
            } catch (QueryException $exception) {
                $this->assertInstanceOf(LogicException::class, $exception->getPrevious());
                $this->assertStringContainsString('coroutine or task that resolved it has finished', $exception->getMessage());
            }

            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $resolver->discardConnections();
            $pool->close();
        }
    }

    /**
     * Provide terminal cleanup triggers and a failed release callback.
     */
    public static function terminalReleases(): array
    {
        return [
            'coroutine end' => [true, false],
            'task end' => [false, false],
            'failed task release listener' => [false, true],
        ];
    }

    public function testTaskCleanupSettlesTheCurrentLeaseAfterRepeatedEarlyReleases(): void
    {
        $resolver = $this->app->make('db.resolver');
        $connection = DB::connection('leases');
        $pool = $this->app->make(PoolManager::class)->pool('leases');

        try {
            foreach ([1, 2] as $value) {
                $this->assertSame($value, $connection->selectOne('select ? as value', [$value])->value);
                DB::releaseIdleConnections();
                $this->assertSame(1, $pool->getIdleCount());
            }

            $connection->selectOne('select 1');
            $resolver->releaseConnections();
            $resolver->releaseConnections();

            $this->assertSame(1, $pool->getIdleCount());
            $replacement = DB::connection('leases');
            $this->assertNotSame($connection, $replacement);
            $resolver->discardConnections();
            $this->assertSame(0, $pool->getManagedCount());

            try {
                $replacement->selectOne('select 1');
                $this->fail('Expected the discarded connection owner to reject a new borrow.');
            } catch (QueryException $exception) {
                $this->assertInstanceOf(LogicException::class, $exception->getPrevious());
                $this->assertStringContainsString('coroutine or task that resolved it has finished', $exception->getMessage());
            }

            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $resolver->discardConnections();
            $pool->close();
        }
    }

    #[DataProvider('rawTransactionOwners')]
    public function testTerminalCleanupRollsBackRawTransactions(bool $coroutine, bool $releaseListener): void
    {
        $resolver = $this->app->make('db.resolver');
        $pool = $this->app->make(PoolManager::class)->pool('leases');
        $pdo = $pool->getSharedInMemorySqlitePdo();
        $pdo->exec('create table messages (value integer)');
        $pdo->exec('insert into messages values (1)');
        $begin = static function () use ($pdo): void {
            $pdo->beginTransaction();
            $pdo->exec('insert into messages values (2)');
        };

        if ($releaseListener) {
            Event::listen(ConnectionReleasing::class, $begin);
        }

        $execute = static function () use ($begin, $releaseListener): void {
            DB::connection('leases')->selectOne('select 1');

            if (! $releaseListener) {
                $begin();
            }
        };

        try {
            if ($coroutine) {
                $this->runInCoroutine($execute);
            } else {
                $execute();
                $resolver->releaseConnections();
            }

            $this->assertFalse($pdo->inTransaction());
            $this->assertSame(0, $pool->getManagedCount());
            $this->assertSame([1], DB::connection('leases')->table('messages')->pluck('value')->all());
            $this->assertSame($pdo, $pool->getSharedInMemorySqlitePdo());
        } finally {
            $resolver->discardConnections();
            $pool->close();
        }
    }

    /**
     * Provide raw transactions started by application code or release callbacks.
     */
    public static function rawTransactionOwners(): array
    {
        return [
            'coroutine' => [true, false],
            'task' => [false, false],
            'release listener' => [false, true],
        ];
    }

    #[TestWith(['coroutine end'])]
    #[TestWith(['task end after an early release'])]
    #[TestWith(['discard'])]
    #[TestWith(['discard after an early release'])]
    public function testAnEndedConnectionIsFreedWithoutTheCycleCollector(string $ending): void
    {
        $resolver = $this->app->make('db.resolver');
        $pool = $this->app->make(PoolManager::class)->pool('leases');
        $use = static function (): WeakReference {
            $connection = DB::connection('leases');
            $connection->selectOne('select 1');
            $connection->getSchemaBuilder();

            return WeakReference::create($connection);
        };

        $reference = null;
        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            if ($ending === 'coroutine end') {
                $this->runInCoroutine(static function () use ($use, &$reference): void {
                    $reference = $use();
                });
            } else {
                $reference = $use();

                if (str_ends_with($ending, 'after an early release')) {
                    DB::releaseIdleConnections();
                }

                str_starts_with($ending, 'discard') ? $resolver->discardConnections() : $resolver->releaseConnections();
            }

            $this->assertNull($reference->get());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }

            $resolver->discardConnections();
            $pool->close();
        }
    }

    public function testAnEndedConnectionStillCompilesQueries(): void
    {
        $resolver = $this->app->make('db.resolver');
        $connection = DB::connection('leases');
        $connection->selectOne('select 1');
        $pool = $this->app->make(PoolManager::class)->pool('leases');

        try {
            $resolver->releaseConnections();

            $this->assertSame('select * from "users" where "id" = ?', $connection->table('users')->where('id', 1)->toSql());
        } finally {
            $resolver->discardConnections();
            $pool->close();
        }
    }

    public function testAResolverKeptFromAnEarlyReleaseCannotBorrowOnceItsOwnerHasEnded(): void
    {
        $resolver = $this->app->make('db.resolver');
        $connection = DB::connection('leases');
        $connection->selectOne('select 1');
        $pool = $this->app->make(PoolManager::class)->pool('leases');

        try {
            DB::releaseIdleConnections();
            $borrow = $connection->getRawPdo();
            $this->assertInstanceOf(Closure::class, $borrow);

            $resolver->releaseConnections();

            try {
                $borrow();
                $this->fail('Expected the finished connection owner to reject a new borrow.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('coroutine or task that resolved it has finished', $exception->getMessage());
            }

            $this->assertSame(0, $pool->getBorrowedCount());
        } finally {
            $resolver->discardConnections();
            $pool->close();
        }
    }

    public function testPurgingAndReplacingAConnectionDoesNotLoseItsPreviousOwner(): void
    {
        $resolver = $this->app->make('db.resolver');
        $pools = $this->app->make(PoolManager::class);
        $connection = DB::connection('leases');
        $connection->selectOne('select 1');
        $previousPool = $pools->pool('leases');

        try {
            DB::purge('leases');
            $replacement = DB::connection('leases');
            $replacement->selectOne('select 2');
            $resolver->releaseConnections();

            $this->assertNotSame($connection, $replacement);
            $this->assertTrue($previousPool->isClosed());
            $this->assertSame(0, $previousPool->getManagedCount());
            $this->assertSame(1, $pools->pool('leases')->getIdleCount());
        } finally {
            $resolver->discardConnections();
            $pools->purgeAll();
        }
    }

    public function testReleaseListenerPurgingAndReplacingSameConnectionKeepsReplacementLookupAndLease(): void
    {
        $resolver = $this->app->make('db.resolver');
        $pools = $this->app->make(PoolManager::class);
        $connection = DB::connection('leases');
        $connection->selectOne('select 1');
        $previousPool = $pools->pool('leases');
        $replacement = null;
        $replaced = false;

        Event::listen(ConnectionReleasing::class, static function () use (&$replacement, &$replaced): void {
            if ($replaced) {
                return;
            }

            $replaced = true;
            DB::purge('leases');
            $replacement = DB::connection('leases');
            $replacement->selectOne('select 2');
        });

        try {
            $resolver->releaseConnections();

            $this->assertNotNull($replacement);
            $this->assertNotSame($connection, $replacement);
            $this->assertSame($replacement, $resolver->getHeldConnection('leases'));
            $this->assertSame($replacement, DB::connection('leases'));

            $replacementPool = $pools->pool('leases');
            $this->assertSame(1, $replacementPool->getBorrowedCount());

            DB::releaseIdleConnections();

            $this->assertSame(0, $replacementPool->getBorrowedCount());
            $this->assertSame(1, $replacementPool->getIdleCount());

            $resolver->releaseConnections();

            $this->assertNull($resolver->getHeldConnection('leases'));
            $this->assertSame(0, $replacementPool->getBorrowedCount());
            $this->assertSame(1, $replacementPool->getIdleCount());
            $this->assertTrue($previousPool->isClosed());
        } finally {
            $resolver->discardConnections();
            $pools->purgeAll();
        }
    }
}
