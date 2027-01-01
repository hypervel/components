<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter;

use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteConnection;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\DatabaseStore;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\LimitResult;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO\Sqlite;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnexpectedValueException;

use function array_fill;
use function count;
use function implode;
use function str_replace;

class DatabaseStoreTest extends TestCase
{
    use VerifiesDoubles;

    public const string MYSQL_CLOCK = 'FLOOR(UNIX_TIMESTAMP(SYSDATE(6)) * 1000000)';

    private const string POSTGRES_CLOCK = 'FLOOR(EXTRACT(EPOCH FROM clock_timestamp()) * 1000000)::bigint';

    #[DataProvider('inspectedRows')]
    public function testInspectionReadsStateAndTheDatabaseClockInOneStatement(object $row, int $remaining): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('getDriverName')->returns('pgsql');
        $this->expectStateRead($connection, self::POSTGRES_CLOCK, ['physical-key'], [$row]);
        $connection->expects('table')->never();
        $connection->expects('scalar')->never();

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->inspect('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame($remaining, $result->remaining());
    }

    /**
     * @return array<string, array{object, int}>
     */
    public static function inspectedRows(): array
    {
        return [
            'missing' => [static::stateRow(null, null, null, null, '1000000'), 10],
            'stored' => [static::stateRow('physical-key', 3, 0, 61_000_000, '1000000'), 7],
        ];
    }

    #[DataProvider('plainWriteDrivers')]
    public function testMutationWritesOnlyIfTheRowIsUnchangedWithoutATransaction(string $driver): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $write = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns($driver);
        $this->expectSingleWrite($connection);
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['physical-key'], [
            static::stateRow('physical-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('table')->with('custom_rate_limits')->returns($write);
        $write->expects('where')->with('key', 'physical-key');
        $write->expects('where')->with('value', 1);
        $write->expects('where')->with('secondary_value', 0);
        $write->expects('where')->with('expires_at', 61_000_000);
        $write->expects('update')
            ->with([
                'value' => 2,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->returns(1);
        $connection->expects('transaction')->never();
        $connection->expects('scalar')->never();

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(8, $result->remaining());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plainWriteDrivers(): array
    {
        return [
            'MySQL' => ['mysql'],
            'MariaDB' => ['mariadb'],
        ];
    }

    #[TestWith(['consume'])]
    #[TestWith(['consumeMany'])]
    #[TestWith(['clear'])]
    #[TestWith(['pruneExpired'])]
    public function testLostReplyAfterAWriteDoesNotReplayIt(string $operation): void
    {
        $pdo = new Sqlite('sqlite::memory:');
        $pdo->exec('create table rate_limiter_clock (key text primary key, value integer, secondary_value integer, expires_at integer)');
        $pdo->exec("insert into rate_limiter_clock values ('key', 1, 0, 1)");
        $connection = new class($pdo, config: ['driver' => 'mysql']) extends SQLiteConnection {
            protected function runQueryCallback(string $query, array $bindings, Closure $callback): mixed
            {
                // Use the server-clock write path with a fixed timestamp on SQLite.
                $query = str_replace(DatabaseStoreTest::MYSQL_CLOCK, '100000000', $query);
                $result = parent::runQueryCallback($query, $bindings, $callback);

                if ($result === 1) {
                    throw $this->newQueryException($query, $bindings, new PDOException('Lost connection to MySQL server during query'));
                }

                return $result;
            }
        };
        $connection->setReconnector(static fn () => self::fail('Reconnected after a successful write.'));
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connections->allows('getDefaultConnection')->returns('limiter');
        $connections->expects('connection')->with('limiter')->returns($connection);
        $store = new DatabaseStore($connections, null, 'rate_limiter_clock');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Lost connection to MySQL server during query');
        match ($operation) {
            'consume' => $store->consume('key', Limit::perMinute(5)),
            'consumeMany' => $store->consumeMany([['key' => 'key', 'policy' => Limit::perMinute(5)]]),
            'clear' => $store->clear('key'),
            'pruneExpired' => $store->pruneExpired(),
        };
    }

    public function testPostgresWriteSkipsARowAnotherRequestHasLocked(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $write = Double::for(Builder::class)->strict();
        $locked = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('pgsql');
        $this->expectSingleWrite($connection);
        $connection->expects('getConfig')->with('isolation_level')->returns(null);
        $this->expectStateRead($connection, self::POSTGRES_CLOCK, ['physical-key'], [
            static::stateRow('physical-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('table')->with('custom_rate_limits')->returns($write);
        $write->expects('whereIn')
            ->with('key', Argument::type(Closure::class))
            ->resolves(static function (string $column, Closure $subquery) use ($write, $locked): Builder {
                $subquery($locked);

                return $write;
            });
        $locked->expects('select')->with('key');
        $locked->expects('from')->with('custom_rate_limits');
        $locked->expects('where')->with('key', 'physical-key');
        $locked->expects('where')->with('value', 1);
        $locked->expects('where')->with('secondary_value', 0);
        $locked->expects('where')->with('expires_at', 61_000_000);
        $locked->expects('lockForUpdate');
        $locked->expects('skipLocked');
        $write->expects('update')
            ->with([
                'value' => 2,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->returns(1);
        $connection->expects('transaction')->never();

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertSame(8, $result->remaining());
    }

    public function testMissingStateIsInsertedWithoutATransaction(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $insert = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectSingleWrite($connection);
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['physical-key'], [
            static::stateRow(null, null, null, null, '1000000'),
        ]);
        $connection->expects('table')->with('custom_rate_limits')->returns($insert);
        $insert->expects('insertOrIgnore')
            ->with([
                'key' => 'physical-key',
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->returns(1);
        $connection->expects('transaction')->never();
        $connection->expects('scalar')->never();

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(9, $result->remaining());
    }

    #[DataProvider('decisionsThatStoreNothing')]
    public function testDecisionThatStoresNothingOnlyReadsTheState(string $operation, object $row): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['physical-key'], [$row]);
        $connection->expects('table')->never();
        $connection->expects('transaction')->never();
        $connection->expects('beginTransaction')->never();
        $connection->expects('scalar')->never();

        $store = new DatabaseStore($connections, 'limiter', 'custom_rate_limits');

        $result = match ($operation) {
            'consume' => $store->consume('physical-key', Limit::perMinute(10)),
            'consumeMany' => $store->consumeMany([['key' => 'physical-key', 'policy' => Limit::perMinute(10)]])[0],
            'block' => $store->block('physical-key', 1_000_000),
        };

        $this->assertSame(60, $result->retryAfter());
    }

    /**
     * @return array<string, array{string, object}>
     */
    public static function decisionsThatStoreNothing(): array
    {
        return [
            'denied consume' => ['consume', static::stateRow('physical-key', 10, 0, 61_000_000, '1000000')],
            'denied group' => ['consumeMany', static::stateRow('physical-key', 10, 0, 61_000_000, '1000000')],
            'shorter block' => ['block', static::stateRow('physical-key', 0, 0, 61_000_000, '1000000')],
        ];
    }

    public function testGroupWritesEveryRowInOneTransactionInKeyOrder(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $update = Double::for(Builder::class)->strict();
        $insert = Double::for(Builder::class)->strict();
        $operations = [];

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['a-key', 'b-key'], [
            static::stateRow('a-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('beginTransaction')->resolves(static function () use (&$operations): void {
            $operations[] = 'begin';
        });
        $connection->expects('table')
            ->times(2)
            ->with('custom_rate_limits')
            ->returns($update, $insert);
        $update->expects('where')->with('key', 'a-key');
        $update->expects('where')->with('value', 1);
        $update->expects('where')->with('secondary_value', 0);
        $update->expects('where')->with('expires_at', 61_000_000);
        $update->expects('update')
            ->with([
                'value' => 2,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'a-key';

                return 1;
            });
        $insert->expects('insertOrIgnore')
            ->with([
                'key' => 'b-key',
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => 62_000_000,
            ])
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'b-key';

                return 1;
            });
        $connection->expects('commit')->resolves(static function () use (&$operations): void {
            $operations[] = 'commit';
        });
        $connection->expects('rollBack')->never();
        $connection->expects('transaction')->never();

        $results = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->consumeMany([
            ['key' => 'b-key', 'policy' => Limit::perMinute(10)],
            ['key' => 'a-key', 'policy' => Limit::perMinute(10)],
        ]);

        $this->assertSame([9, 8], [$results[0]->remaining(), $results[1]->remaining()]);
        $this->assertSame(['begin', 'a-key', 'b-key', 'commit'], $operations);
    }

    #[DataProvider('failedGroupWrites')]
    public function testFailedGroupWriteRollsBackAndKeepsTheRightException(
        Throwable $failure,
        ?Throwable $cleanup,
        Throwable $expected,
    ): void {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $update = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['a-key', 'b-key'], [
            static::stateRow('a-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('beginTransaction');
        $connection->expects('table')->with('custom_rate_limits')->returns($update);
        $update->expects('where')->times(4);
        $update->expects('update')->throws($failure);

        if ($cleanup !== null) {
            $connection->expects('rollBack')->throws($cleanup);
        } else {
            $connection->expects('rollBack');
        }

        $connection->expects('commit')->never();
        $connection->expects('transaction')->never();

        try {
            (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->consumeMany([
                ['key' => 'a-key', 'policy' => Limit::perMinute(10)],
                ['key' => 'b-key', 'policy' => Limit::perMinute(10)],
            ]);
        } catch (Throwable $thrown) {
            if ($thrown !== $failure && $thrown !== $cleanup) {
                throw $thrown;
            }
        }

        $this->assertSame($expected, $thrown ?? null);
    }

    /**
     * @return array<string, array{Throwable, null|Throwable, Throwable}>
     */
    public static function failedGroupWrites(): array
    {
        $write = new RuntimeException('The write failed.');
        $deadlock = new PDOException('Deadlock found when trying to get lock');
        $rollback = new RuntimeException('The rollback failed.');
        $canceledWrite = new CanceledException('The write was canceled.');
        $canceledDeadlock = new PDOException('Deadlock found when trying to get lock', 0, $canceledWrite);
        $canceledRollback = new CanceledException('The rollback was canceled.');

        return [
            'the write error survives a failed rollback' => [$write, $rollback, $write],
            'a deadlock does not retry when rollback fails' => [$deadlock, $rollback, $deadlock],
            'a canceled deadlock does not retry after rollback' => [$canceledDeadlock, null, $canceledDeadlock],
            'cancellation during the rollback wins over a write error' => [$write, $canceledRollback, $canceledRollback],
            'a canceled write survives a canceled rollback' => [$canceledWrite, $canceledRollback, $canceledWrite],
        ];
    }

    public function testGroupDeadlockFallsBackToTheLockedTransactionAfterCleanRollback(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $deadlocked = Double::for(Builder::class)->strict();
        $fallback = [new LimitResult(false, 10, 0, 59_000_000, 59_000_000)];

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->times(2)->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['a-key', 'b-key'], [
            static::stateRow('a-key', 1, 0, 61_000_000, '2000000'),
            static::stateRow('b-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('beginTransaction')->ordered();
        $connection->expects('table')->with('custom_rate_limits')->returns($deadlocked);
        $deadlocked->expects('where')->times(4);
        $deadlocked->expects('update')->throws(new PDOException('Deadlock found when trying to get lock'));
        $connection->expects('rollBack')->ordered();
        $connection->expects('commit')->never();
        $connection->expects('transaction')
            ->with(Argument::type(Closure::class), 3)
            ->returns($fallback)
            ->ordered();

        $results = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->consumeMany([
            ['key' => 'a-key', 'policy' => Limit::perMinute(10)],
            ['key' => 'b-key', 'policy' => Limit::perMinute(10)],
        ]);

        $this->assertSame($fallback, $results);
    }

    public function testGroupCommitConcurrencyErrorIsNotRetried(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $updateA = Double::for(Builder::class)->strict();
        $updateB = Double::for(Builder::class)->strict();
        $failure = new PDOException('Deadlock found when trying to get lock');

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['a-key', 'b-key'], [
            static::stateRow('a-key', 1, 0, 61_000_000, '2000000'),
            static::stateRow('b-key', 1, 0, 61_000_000, '2000000'),
        ]);
        $connection->expects('beginTransaction');
        $connection->expects('table')->times(2)->with('custom_rate_limits')->returns($updateA, $updateB);
        $updateA->expects('where')->times(4);
        $updateA->expects('update')->returns(1);
        $updateB->expects('where')->times(4);
        $updateB->expects('update')->returns(1);
        $connection->expects('commit')->throws($failure);
        $connection->expects('rollBack');
        $connection->expects('transaction')->never();

        try {
            (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->consumeMany([
                ['key' => 'a-key', 'policy' => Limit::perMinute(10)],
                ['key' => 'b-key', 'policy' => Limit::perMinute(10)],
            ]);
            $this->fail('Expected the commit error to propagate.');
        } catch (PDOException $thrown) {
            $this->assertSame($failure, $thrown);
        }
    }

    #[DataProvider('readingOperations')]
    public function testUnsupportedDriverIsRejectedBeforeAnyQuery(string $operation): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->allows('transactionLevel')->returns(0);
        $connection->allows('getDriverName')->returns('sqlsrv');
        $connection->expects('select')->never();
        $connection->expects('table')->never();
        $connection->expects('transaction')->never();

        $store = new DatabaseStore($connections, 'limiter', 'custom_rate_limits');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Database driver [sqlsrv] is not supported by the rate limiter.');

        match ($operation) {
            'consume' => $store->consume('physical-key', Limit::perMinute(10)),
            'inspect' => $store->inspect('physical-key', Limit::perMinute(10)),
        };
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readingOperations(): array
    {
        return [
            'consume' => ['consume'],
            'inspect' => ['inspect'],
        ];
    }

    /**
     * @param list<object> $rows
     */
    #[DataProvider('readsWithoutAClock')]
    public function testInvalidDatabaseClockFailsClosed(array $rows): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('getDriverName')->returns('mysql');
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['physical-key'], $rows);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('The database rate limiter clock returned an invalid timestamp.');

        (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->inspect('physical-key', Limit::perMinute(10));
    }

    /**
     * @return array<string, array{list<object>}>
     */
    public static function readsWithoutAClock(): array
    {
        return [
            'zero' => [[static::stateRow(null, null, null, null, '0')]],
            'no row' => [[]],
        ];
    }

    #[DataProvider('scalarWriteFallbacks')]
    public function testMutationThatLosesItsWriteLocksBeforeReadingServerTimeWithoutInserting(?Throwable $failure): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $lost = Double::for(Builder::class)->strict();
        $locked = Double::for(Builder::class)->strict();
        $update = Double::for(Builder::class)->strict();
        $operations = [];

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->times($failure === null ? 1 : 2)->returns(0);
        $connection->expects('transaction')
            ->with(Argument::type(Closure::class), 3)
            ->resolves(static fn (Closure $callback): mixed => $callback($connection));
        $connection->allows('getDriverName')->returns('mysql');
        $this->expectSingleWrite($connection);
        $this->expectStateRead($connection, self::MYSQL_CLOCK, ['physical-key'], [
            static::stateRow('physical-key', 0, 0, 0, '1000000'),
        ]);
        $connection->expects('table')
            ->times(3)
            ->with('custom_rate_limits')
            ->returns($lost, $locked, $update);
        $lost->expects('where')->times(4);
        $lost->expects('update')->resolves(static function () use (&$operations, $failure): int {
            $operations[] = 'lost-write';

            if ($failure !== null) {
                throw $failure;
            }

            return 0;
        });
        $locked->expects('where')->with('key', 'physical-key');
        $locked->expects('lockForUpdate');
        $locked->expects('first')->resolves(static function () use (&$operations): object {
            $operations[] = 'lock';

            return (object) [
                'value' => 0,
                'secondary_value' => 0,
                'expires_at' => 0,
            ];
        });
        $connection->expects('scalar')
            ->with(
                'SELECT ' . self::MYSQL_CLOCK,
                [],
                false,
            )
            ->resolves(static function () use (&$operations): string {
                $operations[] = 'clock';

                return '1000000';
            });
        $update->expects('where')->with('key', 'physical-key');
        $update->expects('update')
            ->with([
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'update';

                return 1;
            });

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(9, $result->remaining());
        $this->assertSame(['lost-write', 'lock', 'clock', 'update'], $operations);
    }

    /**
     * @return array<string, array{null|Throwable}>
     */
    public static function scalarWriteFallbacks(): array
    {
        return [
            'competing write' => [null],
            'lock wait timeout' => [new PDOException('Lock wait timeout exceeded; try restarting transaction')],
        ];
    }

    #[DataProvider('nonSqliteDrivers')]
    public function testStateRemovedBeforeItsWriteIsInitializedAndMutatedInASecondTransaction(
        string $driver,
        string $clock,
    ): void {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $lost = Double::for(Builder::class)->strict();
        $missing = Double::for(Builder::class)->strict();
        $initialize = Double::for(Builder::class)->strict();
        $locked = Double::for(Builder::class)->strict();
        $update = Double::for(Builder::class)->strict();
        $operations = [];
        $transaction = 0;

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('transaction')
            ->times(2)
            ->with(Argument::type(Closure::class), 3)
            ->resolves(static function (Closure $callback) use ($connection, &$operations, &$transaction): mixed {
                ++$transaction;
                $operations[] = "transaction-{$transaction}-begin";
                $result = $callback($connection);
                $operations[] = "transaction-{$transaction}-commit";

                return $result;
            });
        $connection->allows('getDriverName')->returns($driver);
        $this->expectSingleWrite($connection);
        $this->expectStateRead($connection, $clock, ['physical-key'], [
            static::stateRow('physical-key', 0, 0, 0, '1000000'),
        ]);

        if ($driver === 'pgsql') {
            $connection->expects('getConfig')
                ->with('isolation_level')
                ->returns('READ COMMITTED');
        } else {
            $connection->expects('getConfig')->never();
        }

        $connection->expects('table')
            ->times(5)
            ->with('custom_rate_limits')
            ->returns($lost, $missing, $initialize, $locked, $update);
        $driver === 'pgsql'
            ? $lost->expects('whereIn')->with('key', Argument::type(Closure::class))
            : $lost->expects('where')->times(4);
        $lost->expects('update')->resolves(static function () use (&$operations): int {
            $operations[] = 'lost-write';

            return 0;
        });
        $missing->expects('where')->with('key', 'physical-key');
        $missing->expects('lockForUpdate');
        $missing->expects('first')->resolves(static function () use (&$operations): null {
            $operations[] = 'missing-lock';

            return null;
        });
        $initialize->expects('upsert')
            ->with(
                [
                    'key' => 'physical-key',
                    'value' => 0,
                    'secondary_value' => 0,
                    'expires_at' => 0,
                ],
                'key',
                ['key' => 'physical-key'],
            )
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'upsert';

                return 0;
            });
        $locked->expects('where')->with('key', 'physical-key');
        $locked->expects('lockForUpdate');
        $locked->expects('first')->resolves(static function () use (&$operations): object {
            $operations[] = 'final-lock';

            return (object) [
                'value' => 0,
                'secondary_value' => 0,
                'expires_at' => 0,
            ];
        });
        $connection->expects('scalar')
            ->with(
                'SELECT ' . $clock,
                [],
                false,
            )
            ->resolves(static function () use (&$operations): string {
                $operations[] = 'clock';

                return '1000000';
            });
        $update->expects('where')->with('key', 'physical-key');
        $update->expects('update')
            ->with([
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => 61_000_000,
            ])
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'update';

                return 1;
            });

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(9, $result->remaining());
        $this->assertSame(
            [
                'lost-write',
                'transaction-1-begin',
                'missing-lock',
                'transaction-1-commit',
                'transaction-2-begin',
                'upsert',
                'final-lock',
                'clock',
                'update',
                'transaction-2-commit',
            ],
            $operations,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonSqliteDrivers(): array
    {
        return [
            'MySQL' => ['mysql', self::MYSQL_CLOCK],
            'MariaDB' => ['mariadb', self::MYSQL_CLOCK],
            'PostgreSQL' => ['pgsql', self::POSTGRES_CLOCK],
        ];
    }

    public function testSqliteMutationInsertsBeforeReadingTheLockedState(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $insert = Double::for(Builder::class)->strict();
        $locked = Double::for(Builder::class)->strict();
        $update = Double::for(Builder::class)->strict();
        $operations = [];

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('transaction')
            ->with(Argument::type(Closure::class), 3)
            ->resolves(static fn (Closure $callback): mixed => $callback($connection));
        $connection->allows('getDriverName')->returns('sqlite');
        $connection->expects('select')->never();
        $connection->expects('table')
            ->times(3)
            ->with('custom_rate_limits')
            ->returns($insert, $locked, $update);
        $insert->expects('insertOrIgnore')
            ->with([
                'key' => 'physical-key',
                'value' => 0,
                'secondary_value' => 0,
                'expires_at' => 0,
            ])
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'insert';

                return 1;
            });
        $locked->expects('where')->with('key', 'physical-key');
        $locked->expects('lockForUpdate');
        $locked->expects('first')->resolves(static function () use (&$operations): object {
            $operations[] = 'lock';

            return (object) [
                'value' => 0,
                'secondary_value' => 0,
                'expires_at' => 0,
            ];
        });
        $update->expects('where')->with('key', 'physical-key');
        $update->expects('update')
            ->with(Argument::satisfies(static fn (array $state): bool => $state['value'] === 1
                && $state['secondary_value'] === 0
                && $state['expires_at'] > 60_000_000))
            ->resolves(static function () use (&$operations): int {
                $operations[] = 'update';

                return 1;
            });

        $result = (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))
            ->consume('physical-key', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(9, $result->remaining());
        $this->assertSame(['insert', 'lock', 'update'], $operations);
    }

    #[DataProvider('mutatingOperations')]
    public function testMutatingOperationsRejectUnsupportedPostgresIsolation(string $operation): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('getDriverName')->returns('pgsql');
        $connection->expects('getConfig')
            ->with('isolation_level')
            ->returns('repeatable read');
        $connection->expects('getName')->returns('limiter');
        $connection->expects('transaction')->never();
        $connection->expects('table')->never();
        $connection->expects('scalar')->never();

        $store = new DatabaseStore($connections, 'limiter', 'custom_rate_limits');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'PostgreSQL database rate limiter connection [limiter] must use READ COMMITTED transaction isolation.'
        );

        match ($operation) {
            'consume' => $store->consume('physical-key', Limit::perMinute(10)),
            'consumeMany' => $store->consumeMany([['key' => 'physical-key', 'policy' => Limit::perMinute(10)]]),
            'block' => $store->block('physical-key', 1_000_000),
            'recordFailure' => $store->recordFailure('physical-key', Backoff::exponential()),
            'clear' => $store->clear('physical-key'),
            'pruneExpired' => $store->pruneExpired(),
        };
    }

    public function testMutationRejectsNonStringPostgresIsolation(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('getDriverName')->returns('pgsql');
        $connection->expects('getConfig')->with('isolation_level')->returns(1);
        $connection->expects('getName')->returns('limiter');
        $connection->expects('table')->never();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'PostgreSQL database rate limiter connection [limiter] must use READ COMMITTED transaction isolation.'
        );

        (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->clear('physical-key');
    }

    public function testPostgresMutationAllowsDefaultIsolation(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $query = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('getDriverName')->returns('pgsql');
        $connection->expects('getConfig')->with('isolation_level')->returns(null);
        $connection->expects('getName')->never();
        $this->expectSingleWrite($connection);
        $connection->expects('table')->with('custom_rate_limits')->returns($query);
        $query->expects('where')->with('key', 'physical-key');
        $query->expects('delete')->returns(1);

        $this->assertTrue(
            (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->clear('physical-key')
        );
    }

    public function testMysqlMutationDoesNotInspectPostgresIsolationConfiguration(): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $query = Double::for(Builder::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(0);
        $connection->expects('getDriverName')->returns('mysql');
        $connection->expects('getConfig')->never();
        $this->expectSingleWrite($connection);
        $connection->expects('table')->with('custom_rate_limits')->returns($query);
        $query->expects('where')->with('key', 'physical-key');
        $query->expects('delete')->returns(1);

        $this->assertTrue(
            (new DatabaseStore($connections, 'limiter', 'custom_rate_limits'))->clear('physical-key')
        );
    }

    #[DataProvider('mutatingOperations')]
    public function testMutatingOperationsRejectAnActiveTransactionBeforeLimiterSql(string $operation): void
    {
        $connections = Double::for(ConnectionResolverInterface::class)->strict();
        $connection = Double::for(Connection::class)->strict();

        $connections->expects('connection')->with('limiter')->returns($connection);
        $connection->expects('transactionLevel')->returns(1);
        $connection->expects('transaction')->never();
        $connection->expects('table')->never();
        $connection->expects('getDriverName')->never();
        $connection->expects('scalar')->never();

        $store = new DatabaseStore($connections, 'limiter', 'custom_rate_limits');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            'Database rate limiter mutations cannot run inside an active transaction on the selected connection.'
        );

        match ($operation) {
            'consume' => $store->consume('physical-key', Limit::perMinute(10)),
            'consumeMany' => $store->consumeMany([['key' => 'physical-key', 'policy' => Limit::perMinute(10)]]),
            'block' => $store->block('physical-key', 1_000_000),
            'recordFailure' => $store->recordFailure('physical-key', Backoff::exponential()),
            'clear' => $store->clear('physical-key'),
            'pruneExpired' => $store->pruneExpired(),
        };
    }

    public static function mutatingOperations(): array
    {
        return [
            'consume' => ['consume'],
            'consume group' => ['consumeMany'],
            'block' => ['block'],
            'record failure' => ['recordFailure'],
            'clear' => ['clear'],
            'prune expired' => ['pruneExpired'],
        ];
    }

    /**
     * Run the write with automatic reconnect disabled.
     */
    private function expectSingleWrite(object $connection): void
    {
        $connection->expects('withPinnedSession')
            ->with(Argument::type(Closure::class), false)
            ->resolves(static fn (Closure $callback): mixed => $callback());
    }

    /**
     * Expect the lock-free read of the given keys with the clock, and return the given rows from it.
     *
     * @param list<string> $keys
     * @param list<object> $rows
     */
    private function expectStateRead(object $connection, string $clock, array $keys, array $rows): void
    {
        $grammar = Double::for(Grammar::class)->strict();

        $connection->expects('getQueryGrammar')->returns($grammar);
        $grammar->expects('wrapTable')->with('custom_rate_limits')->returns('"custom_rate_limits"');
        $grammar->expects('wrap')->with('key')->returns('"key"');
        $connection->expects('select')
            ->with(
                'select rate_limiter_state."key", rate_limiter_state.value, rate_limiter_state.secondary_value,'
                    . " rate_limiter_state.expires_at, {$clock} as database_time"
                    . ' from (select 1) as rate_limiter_clock left join "custom_rate_limits" as rate_limiter_state'
                    . ' on rate_limiter_state."key" in (' . implode(', ', array_fill(0, count($keys), '?')) . ')',
                $keys,
                false,
            )
            ->returns($rows);
    }

    /**
     * Create a row as the lock-free read returns it. A key that is not stored comes back as nulls.
     */
    private static function stateRow(?string $key, ?int $value, ?int $secondaryValue, ?int $expiresAt, string $databaseTime): object
    {
        return (object) [
            'key' => $key,
            'value' => $value,
            'secondary_value' => $secondaryValue,
            'expires_at' => $expiresAt,
            'database_time' => $databaseTime,
        ];
    }
}
