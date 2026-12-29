<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseConnectionTest;

use Closure;
use DateTime;
use ErrorException;
use Exception;
use Generator;
use Hypervel\Contracts\Database\ShouldRetryTransaction;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\DeadlockException;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionCommitting;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Database\LostConnectionException;
use Hypervel\Database\MariaDbConnection;
use Hypervel\Database\MultipleColumnsSelectedException;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Builder;
use Hypervel\Database\Schema\Grammars\Grammar as SchemaGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Database\StreamClosedException;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function array_column;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function iterator_to_array;
use function time;
use function usleep;

class DatabaseConnectionTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * How early a coroutine sleep can return, since Swoole timers count whole milliseconds.
     */
    protected const float SLEEP_TOLERANCE_MILLISECONDS = 1.0;

    public function testDriverNameFallsBackToTheConnectionIdentity(): void
    {
        $pdo = new PDOStub;

        foreach ([
            'pdo' => new PdoConnection($pdo),
            'mysql' => new MySqlConnection($pdo),
            'mariadb' => new MariaDbConnection($pdo),
            'pgsql' => new PostgresConnection($pdo),
            'sqlite' => new SQLiteConnection($pdo),
            'http' => new NeutralConnectionForTest,
        ] as $driver => $connection) {
            $this->assertSame($driver, $connection->getDriverName());
        }
    }

    public function testConfiguredDriverNameOverridesTheConnectionIdentity(): void
    {
        $connection = new SQLiteConnection(
            new PDO('sqlite::memory:'),
            config: ['driver' => 'custom-sqlite'],
        );

        $this->assertSame('custom-sqlite', $connection->getDriverName());
    }

    public function testDefaultPdoDriverNameDoesNotResolveTheLazyConnection(): void
    {
        $connection = new PdoConnection(
            static fn (): never => throw new RuntimeException('The lazy PDO should not be resolved.'),
        );

        $this->assertSame('pdo', $connection->getDriverName());
    }

    public function testConfiglessQueryFailureRetainsTheOriginalDatabaseException(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $exception = null;

        try {
            $connection->statement('invalid sql');
        } catch (QueryException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertNull($exception->getConnectionName());
        $this->assertInstanceOf(PDOException::class, $exception->getPrevious());
    }

    public function testConfiglessDatabaseEventsRetainTheNullableConnectionName(): void
    {
        $queryConnection = new PdoConnection(new PDO('sqlite::memory:'));
        $queryConnection->setEventDispatcher($queryEvents = Double::for(Dispatcher::class)->strict());
        $queryEvents->expects('hasListeners')->with(QueryExecuted::class)->returns(true);
        $queryEvents->expects('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof QueryExecuted
                && $event->connectionName === null
        ));

        $queryConnection->logQuery('select 1', [], 0.0);

        $transactionConnection = new PdoConnection(new PDO('sqlite::memory:'));
        $transactionConnection->setEventDispatcher($transactionEvents = Double::for(Dispatcher::class)->strict());
        $transactionEvents->expects('hasListeners')->with(TransactionBeginning::class)->returns(true);
        $transactionEvents->expects('dispatch')->with(Argument::satisfies(
            static fn (object $event): bool => $event instanceof TransactionBeginning
                && $event->connectionName === null
        ));

        $transactionConnection->beginTransaction();
        $transactionConnection->unsetEventDispatcher();
        $transactionConnection->rollBack();
    }

    public function testConfiglessTransactionManagerUsesTheDefaultConnectionKey(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);

        $connection->beginTransaction();

        $this->assertSame('', $manager->getPendingTransactions()->first()->connection);

        $connection->disconnect();

        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
        $this->assertNull($connection->getRawPdo());
    }

    public function testConfiglessCommitCallbacksRemainScopedToTheirConnection(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);

        $connection->beginTransaction();
        $manager->begin('named', 1);

        $committed = false;
        $connection->afterCommit(function () use (&$committed): void {
            $committed = true;
        });

        $connection->commit();

        $this->assertTrue($committed);

        $executedImmediately = false;
        $connection->afterCommit(function () use (&$executedImmediately): void {
            $executedImmediately = true;
        });

        $this->assertTrue($executedImmediately);

        $manager->rollback('named', 0);
    }

    public function testConfiglessRollbackCallbacksRemainScopedToTheirConnection(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);

        $connection->beginTransaction();
        $manager->begin('named', 1);

        $rolledBack = false;
        $connection->afterRollBack(function () use (&$rolledBack): void {
            $rolledBack = true;
        });

        $connection->rollBack();

        $this->assertTrue($rolledBack);

        $calledWithoutOwnTransaction = false;
        $connection->afterRollBack(function () use (&$calledWithoutOwnTransaction): void {
            $calledWithoutOwnTransaction = true;
        });

        $manager->rollback('named', 0);

        $this->assertFalse($calledWithoutOwnTransaction);
    }

    public function testFlushStateClearsResolversAndMacros(): void
    {
        Connection::resolverFor('custom', fn (): null => null);
        Connection::macro('stateTest', fn (): string => 'state');

        $this->assertNotNull(Connection::getResolver('custom'));
        $this->assertTrue(Connection::hasMacro('stateTest'));

        Connection::flushState();

        $this->assertNull(Connection::getResolver('custom'));
        $this->assertFalse(Connection::hasMacro('stateTest'));
    }

    public function testNeutralConnectionDoesNotExposePdoResourceMethods(): void
    {
        $connection = new ReflectionClass(Connection::class);

        foreach (['getPdo', 'getRawPdo', 'getReadPdo', 'getRawReadPdo', 'setPdo', 'setReadPdo'] as $method) {
            $this->assertFalse($connection->hasMethod($method));
        }
    }

    public function testNeutralConnectionProvidesPreciseUnsupportedCapabilityErrors(): void
    {
        $connection = new NeutralConnectionForTest(
            'analytics',
            '',
            ['name' => 'analytics', 'driver' => 'http']
        );

        foreach ([
            [
                static fn () => $connection->selectResultSets('select 1'),
                LogicException::class,
                'Database driver [http] does not support multiple result sets.',
            ],
            [
                static fn () => $connection->getLastInsertId(),
                LogicException::class,
                'Database driver [http] does not support retrieving last insert IDs.',
            ],
            [
                static fn () => $connection->getSchemaState(),
                RuntimeException::class,
                'This database driver does not support schema state.',
            ],
            [
                static fn () => $connection->executeSessionStatement('set state'),
                LogicException::class,
                'Database driver [http] does not support physical session statements.',
            ],
            [
                static fn () => $connection->beginTransaction(),
                LogicException::class,
                'Database driver [http] does not support transactions.',
            ],
        ] as [$operation, $exceptionClass, $message]) {
            $exception = null;

            try {
                $operation();
            } catch (LogicException|RuntimeException $thrown) {
                $exception = $thrown;
            }

            $this->assertInstanceOf($exceptionClass, $exception);
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function testNeutralConnectionOwnsEscapingAndLifecycleHooks(): void
    {
        $connection = new NeutralConnectionForTest(
            'analytics',
            '',
            ['name' => 'analytics', 'driver' => 'http']
        );

        $this->assertSame('HTTP_STRING[value]', $connection->escape('value'));
        $this->assertSame('null', $connection->escape(null));
        $this->assertSame('1', $connection->escape(true));
        $this->assertTrue($connection->ping());
        $this->assertTrue($connection->isReusable());

        $connection->disconnect();

        $this->assertSame(1, $connection->disconnectCalls);
        $this->assertSame(1, $connection->forgetCalls);
        $this->assertFalse($connection->driverResourcesPresent);

        $reconnects = 0;
        $connection->setReconnector(function (NeutralConnectionForTest $connection) use (&$reconnects): void {
            ++$reconnects;
            $connection->driverResourcesPresent = true;
        });
        $connection->reconnectIfMissingConnection();

        $this->assertSame(1, $reconnects);
        $this->assertTrue($connection->driverResourcesPresent);
    }

    public function testNeutralConnectionRefreshesOnlyFromTheSameConfiguredType(): void
    {
        $connection = new NeutralConnectionForTest(
            'analytics',
            'analytics_',
            ['name' => 'analytics', 'driver' => 'http']
        );
        $fresh = new NeutralConnectionForTest(
            'fresh_analytics',
            'fresh_',
            ['name' => 'analytics', 'driver' => 'http']
        );
        $fresh->driverGeneration = 'fresh';
        $connection->setReadWriteType('write');

        $connection->refreshFrom($fresh);

        $this->assertSame(1, $connection->replaceCalls);
        $this->assertSame(1, $connection->disconnectCalls);
        $this->assertSame(1, $connection->forgetCalls);
        $this->assertTrue($connection->driverResourcesPresent);
        $this->assertSame('fresh', $connection->driverGeneration);
        $this->assertSame('analytics::write', $connection->getNameWithReadWriteType());

        $connection->setDatabaseName('tenant_analytics');
        $connection->setTablePrefix('tenant_');
        $connection->resetForPool();

        $this->assertSame('fresh_analytics', $connection->getDatabaseName());
        $this->assertSame('fresh_', $connection->getTablePrefix());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            'Cannot refresh connection [analytics] of type [' . NeutralConnectionForTest::class
            . '] from connection [analytics] of type [' . NeutralTransactionConnectionForTest::class . '].'
        );

        $connection->refreshFrom(new NeutralTransactionConnectionForTest(
            'analytics',
            '',
            ['name' => 'analytics', 'driver' => 'http']
        ));
    }

    public function testNeutralPoolResetRestoresConfiguredMetadataAndRouting(): void
    {
        $connection = new NeutralConnectionForTest(
            'derived_analytics',
            'derived_',
            ['name' => 'analytics', 'driver' => 'http']
        );
        $connection->setDatabaseName('tenant_analytics');
        $connection->setTablePrefix('tenant_');
        $connection->setLatestReadWriteTypeForTest('write');
        $connection->setReadWriteType('write');

        $connection->resetForPool();

        $this->assertSame('derived_analytics', $connection->getDatabaseName());
        $this->assertSame('derived_', $connection->getTablePrefix());
        $this->assertNull($connection->latestReadWriteTypeForTest());
        $this->assertSame('analytics', $connection->getNameWithReadWriteType());

        $writeConnection = new NeutralConnectionForTest(
            'analytics',
            '',
            [
                'name' => 'analytics',
                'driver' => 'http',
                Connection::READ_WRITE_TYPE_CONFIG_KEY => 'write',
            ]
        );
        $writeConnection->setLatestReadWriteTypeForTest('read');
        $writeConnection->setReadWriteType('read');

        $writeConnection->resetForPool();

        $this->assertSame('write', $writeConnection->latestReadWriteTypeForTest());
        $this->assertSame('analytics::write', $writeConnection->getNameWithReadWriteType());
    }

    public function testNeutralNestedConcurrencyFailureRollsBackOnlyTheSavepoint(): void
    {
        $connection = new NeutralTransactionConnectionForTest(
            'analytics',
            '',
            ['name' => 'analytics', 'driver' => 'http']
        );
        $connection->beginTransaction();
        $failure = new QueryException(
            'analytics',
            '',
            [],
            new RuntimeException('Deadlock found when trying to get lock')
        );

        try {
            $connection->transaction(static fn () => throw $failure);
            $this->fail('Expected the nested transaction to deadlock.');
        } catch (DeadlockException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertSame(1, $connection->rollBackCalls);
        $this->assertSame(1, $connection->transactionLevel());
        $this->assertTrue($connection->inTransaction());

        $connection->rollBack();
    }

    public function testNeutralNestedConcurrencyFailureRetriesTheOuterTransaction(): void
    {
        $connection = new NeutralTransactionConnectionForTest;
        $failure = new QueryException('analytics', 'update records set value = 1', [], new RuntimeException('Deadlock found when trying to get lock'));
        $attempts = 0;

        $result = $connection->transaction(function () use ($connection, $failure, &$attempts): string {
            ++$attempts;

            return $connection->transaction(static function () use ($failure, $attempts): string {
                if ($attempts === 1) {
                    throw $failure;
                }

                return 'success';
            });
        }, 2);

        $this->assertSame('success', $result);
        $this->assertSame(2, $attempts);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testSettingDefaultCallsGetDefaultGrammar(): void
    {
        $connection = $this->getMockConnection(['getDefaultQueryGrammar']);
        $mock = new Grammar($connection);
        $connection->expects($this->once())->method('getDefaultQueryGrammar')->willReturn($mock);
        $connection->useDefaultQueryGrammar();
        $this->assertEquals($mock, $connection->getQueryGrammar());
    }

    public function testSettingDefaultCallsGetDefaultPostProcessor(): void
    {
        $connection = $this->getMockConnection(['getDefaultPostProcessor']);
        $mock = new Processor;
        $connection->expects($this->once())->method('getDefaultPostProcessor')->willReturn($mock);
        $connection->useDefaultPostProcessor();
        $this->assertEquals($mock, $connection->getPostProcessor());
    }

    public function testSelectOneCallsSelectAndReturnsSingleResult(): void
    {
        $connection = $this->getMockConnection(['select']);
        $connection->expects($this->once())->method('select')->with('foo', ['bar' => 'baz'])->willReturn(['foo']);
        $this->assertSame('foo', $connection->selectOne('foo', ['bar' => 'baz']));
    }

    public function testScalarCallsSelectOneAndReturnsSingleResult(): void
    {
        $connection = $this->getMockConnection(['selectOne']);
        $connection->expects($this->once())->method('selectOne')->with('select count(*) from tbl')->willReturn((object) ['count(*)' => 5]);
        $this->assertSame(5, $connection->scalar('select count(*) from tbl'));
    }

    public function testScalarThrowsExceptionIfMultipleColumnsAreSelected(): void
    {
        $connection = $this->getMockConnection(['selectOne']);
        $connection->expects($this->once())->method('selectOne')->with('select a, b from tbl')->willReturn((object) ['a' => 'a', 'b' => 'b']);
        $this->expectException(MultipleColumnsSelectedException::class);
        $connection->scalar('select a, b from tbl');
    }

    public function testScalarReturnsNullIfUnderlyingSelectReturnsNoRows(): void
    {
        $connection = $this->getMockConnection(['selectOne']);
        $connection->expects($this->once())->method('selectOne')->with('select foo from tbl where 0=1')->willReturn(null);
        $this->assertNull($connection->scalar('select foo from tbl where 0=1'));
    }

    public function testInsertCallsTheStatementMethod(): void
    {
        $connection = $this->getMockConnection(['statement']);
        $connection->expects($this->once())->method('statement')->with('foo', ['bar'])->willReturn(true);
        $results = $connection->insert('foo', ['bar']);
        $this->assertTrue($results);
    }

    public function testUpdateCallsTheAffectingStatementMethod(): void
    {
        $connection = $this->getMockConnection(['affectingStatement']);
        $connection->expects($this->once())->method('affectingStatement')->with('foo', ['bar'])->willReturn(42);
        $results = $connection->update('foo', ['bar']);
        $this->assertSame(42, $results);
    }

    public function testDeleteCallsTheAffectingStatementMethod(): void
    {
        $connection = $this->getMockConnection(['affectingStatement']);
        $connection->expects($this->once())->method('affectingStatement')->with('foo', ['bar'])->willReturn(1);
        $results = $connection->delete('foo', ['bar']);
        $this->assertSame(1, $results);
    }

    public function testTransactionLevelNotIncrementedOnTransactionException(): void
    {
        $pdo = $this->createMock(PDOStub::class);
        $pdo->expects($this->once())->method('beginTransaction')->willThrowException(new Exception);
        $connection = $this->getMockConnection([], $pdo);
        try {
            $connection->beginTransaction();
        } catch (Exception) {
            $this->assertEquals(0, $connection->transactionLevel());
        }
    }

    public function testBeginTransactionMethodRetriesOnFailure(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $pdo->method('beginTransaction')
            ->willReturnOnConsecutiveCalls($this->throwException(new ErrorException('Error while sending QUERY packet. PID=1234')), true);
        $connection = $this->getMockConnection(['reconnect'], $pdo);
        $connection->expects($this->once())->method('reconnect');
        $connection->beginTransaction();
        $this->assertEquals(1, $connection->transactionLevel());
    }

    public function testBeginTransactionMethodReconnectsMissingConnection(): void
    {
        $connection = $this->getMockConnection([], new PDO('sqlite::memory:'));
        $connection->setReconnector(function ($connection) {
            $connection->setPdo($this->createStub(PDOStub::class));
        });
        $connection->disconnect();
        $connection->beginTransaction();
        $this->assertEquals(1, $connection->transactionLevel());
    }

    public function testConnectionIsReestablishedAfterTheConnectionIsLostDuringRollBack(): void
    {
        $pdo = $this->createMock(PDOStub::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('rollBack')->willThrowException(new PDOException('server has gone away'));

        $newPdo = $this->createMock(PDOStub::class);
        $newPdo->expects($this->once())->method('beginTransaction');

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReconnector(fn ($connection) => $connection->setPdo($newPdo));

        $connection->beginTransaction();

        try {
            $connection->rollBack();

            $this->fail('A PDOException was not thrown.');
        } catch (PDOException) {
            $this->assertSame(0, $connection->transactionLevel());
        }

        $connection->beginTransaction();

        $this->assertSame(1, $connection->transactionLevel());
        $this->assertSame($newPdo, $connection->getPdo());
    }

    public function testNestedTransactionIsRolledBackToItsSavepointOnConcurrencyError(): void
    {
        $pdo = $this->createMock(PDOStub::class);
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->exactly(2))->method('exec')->willReturnCallback(function (string $sql): int {
            static $calls = [];
            $calls[] = $sql;
            $this->assertSame(['SAVEPOINT trans2', 'ROLLBACK TO SAVEPOINT trans2'][count($calls) - 1], $sql);

            return 0;
        });

        $connection = $this->getMockConnection([], $pdo);
        $connection->setQueryGrammar(new Grammar($connection));
        $connection->beginTransaction();

        try {
            $connection->transaction(function () {
                throw new QueryException('conn', '', [], new PDOException('Lock wait timeout exceeded; try restarting transaction'));
            });

            $this->fail('A DeadlockException was not thrown.');
        } catch (DeadlockException) {
            $this->assertSame(1, $connection->transactionLevel());
        }
    }

    public function testBeginTransactionMethodNeverRetriesIfWithinTransaction(): void
    {
        $pdo = $this->createMock(PDOStub::class);
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('exec')->willThrowException(new Exception);
        $connection = $this->getMockConnection(['reconnect'], $pdo);
        $queryGrammar = $this->createMock(Grammar::class);
        $queryGrammar->expects($this->once())->method('compileSavepoint')->willReturn('trans1');
        $queryGrammar->expects($this->once())->method('supportsSavepoints')->willReturn(true);
        $connection->setQueryGrammar($queryGrammar);
        $connection->expects($this->never())->method('reconnect');
        $connection->beginTransaction();
        $this->assertEquals(1, $connection->transactionLevel());
        try {
            $connection->beginTransaction();
        } catch (Exception) {
            $this->assertEquals(1, $connection->transactionLevel());
        }
    }

    public function testDisconnectClearsTransactionManagerState(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $manager->begin('default', 1);
        $manager->begin('default', 2);
        $manager->stageTransactions('default', 2);

        $this->assertCount(1, $manager->getCommittedTransactions());
        $this->assertCount(1, $manager->getPendingTransactions());

        $connection->disconnect();

        $this->assertCount(0, $manager->getCommittedTransactions());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertNull($connection->getRawPdo());
    }

    public function testBeganTransactionFiresEventsIfSet(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->beginTransaction();
        $events->assertDispatchedOnce(TransactionBeginning::class);
    }

    public function testCommittedFiresEventsIfSet(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->commit();
        $events->assertDispatchedOnce(TransactionCommitted::class);
    }

    public function testCommittingFiresEventsIfSet(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $connection->beginTransaction();
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->commit();
        $events->assertDispatchedOnce(TransactionCommitting::class);
        $events->assertDispatchedOnce(TransactionCommitted::class);
    }

    public function testRollBackedFiresEventsIfSet(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $connection->beginTransaction();
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->rollBack();
        $events->assertDispatchedOnce(TransactionRolledBack::class);
    }

    public function testBeganTransactionSkipsDispatchWhenNoListenersAreRegistered(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $events = Double::for(Dispatcher::class)->strict();
        $connection->setEventDispatcher($events);
        $events->expects('hasListeners')->with(TransactionBeginning::class)->returns(false);
        $events->expects('dispatch')->never();
        $connection->beginTransaction();
    }

    public function testRedundantRollBackFiresNoEvent(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->rollBack();
        $events->assertNothingDispatched();
    }

    public function testWhenTransactionRunsLongerThan(): void
    {
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection([], $pdo);
        $connection->setQueryGrammar(new Grammar($connection));
        $connection->setEventDispatcher(new EventsDispatcher);
        $called = 0;
        $connection->whenTransactionRunsLongerThan(10, function () use (&$called) {
            ++$called;
        });

        $connection->transaction(fn () => null);
        $this->assertSame(0, $called);

        $connection->transaction(function ($connection) {
            $connection->transaction(fn () => usleep(20000));
        });
        $this->assertSame(1, $called);
    }

    public function testTransactionDurationHandlersRunWithoutAnEventDispatcher(): void
    {
        $connection = $this->getMockConnection([], $this->createStub(PDOStub::class));
        $connection->unsetEventDispatcher();
        $calls = [];
        $handler = function (Connection $connection, TransactionCommitted|TransactionRolledBack $event, float $duration) use (&$calls): void {
            $calls[] = [$connection, $event, $duration];
        };

        $connection->beginTransaction();
        $connection->whenTransactionRunsLongerThan(1, $handler);
        usleep(5000);
        $connection->rollBack();

        $this->assertSame([], $calls);

        $connection->beginTransaction();
        usleep(5000);
        $connection->rollBack();

        $this->assertCount(1, $calls);
        $this->assertSame($connection, $calls[0][0]);
        $this->assertInstanceOf(TransactionRolledBack::class, $calls[0][1]);
        $this->assertSame($connection, $calls[0][1]->connection);
        $this->assertGreaterThan(1, $calls[0][2]);
    }

    public function testTransactionDurationHandlersTimeTransactionsBegunByCompletionListeners(): void
    {
        $connection = $this->getMockConnection([], $this->createStub(PDOStub::class));
        $events = new EventsDispatcher;
        $connection->setEventDispatcher($events);
        $calls = 0;
        $connection->whenTransactionRunsLongerThan(10, function () use (&$calls): void {
            ++$calls;
        });
        $listenerBegan = false;
        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$listenerBegan): void {
            if (! $listenerBegan) {
                $listenerBegan = true;
                $event->connection->beginTransaction();
            }
        });

        $connection->transaction(fn () => null);
        usleep(20000);
        $connection->commit();

        $this->assertSame(1, $calls);
    }

    public function testTransactionDurationHandlersTimeTransactionsRunByTransactionCallbacks(): void
    {
        $connection = new class(new PDO('sqlite::memory:')) extends SQLiteConnection {
            public array $firedEvents = [];

            protected bool $ranTransactionBeforeCommitted = false;

            protected function fireConnectionEvent(string $event): void
            {
                $this->firedEvents[] = $event;

                if ($event === 'committed' && ! $this->ranTransactionBeforeCommitted) {
                    $this->ranTransactionBeforeCommitted = true;
                    $this->transaction(fn () => null);
                }

                parent::fireConnectionEvent($event);
            }
        };
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $completions = [];
        $connection->whenTransactionRunsLongerThan(-1, function (Connection $connection, TransactionCommitted|TransactionRolledBack $event, float $duration) use (&$completions): void {
            $completions[] = [$event::class, $duration];
        });

        $connection->transaction(function (Connection $connection): void {
            $connection->afterCommit(function () use ($connection): void {
                usleep(20000);
                $connection->transaction(fn () => null);
            });
        });

        $connection->beginTransaction();
        $connection->afterRollBack(fn () => $connection->transaction(fn () => null));
        $connection->rollBack();

        $this->assertSame(
            [TransactionCommitted::class, TransactionCommitted::class, TransactionCommitted::class, TransactionCommitted::class, TransactionRolledBack::class],
            array_column($completions, 0)
        );
        $this->assertGreaterThanOrEqual(20 - self::SLEEP_TOLERANCE_MILLISECONDS, $completions[2][1]);
        $this->assertSame([
            'beganTransaction', 'committing', 'beganTransaction', 'committing', 'committed',
            'beganTransaction', 'committing', 'committed', 'committed',
            'beganTransaction', 'beganTransaction', 'committing', 'committed', 'rollingBack',
        ], $connection->firedEvents);
    }

    public function testTransactionDurationHandlersAreClearedWithTheConnectionState(): void
    {
        $connection = $this->getMockConnection([], $this->createStub(PDOStub::class));
        $calls = 0;
        $handler = function () use (&$calls): void {
            ++$calls;
        };

        $connection->whenTransactionRunsLongerThan(1, $handler);
        $connection->resetForPool();
        $connection->transaction(fn () => usleep(5000));

        $this->assertSame(0, $calls);

        $connection->whenTransactionRunsLongerThan(1, $handler);
        $connection->beginTransaction();
        usleep(5000);
        $connection->resetForPool();
        $connection->whenTransactionRunsLongerThan(1, $handler);
        $connection->rollBack();

        $this->assertSame(0, $calls);

        $connection->whenTransactionRunsLongerThan(1, $handler);
        $connection->beginTransaction();
        usleep(5000);
        $connection->disconnect();
        $connection->commit();

        $this->assertSame(0, $calls);

        $connection = $this->getMockConnection([], $this->createStub(PDOStub::class));
        $events = new EventsDispatcher;
        $connection->setEventDispatcher($events);
        $retainedEvents = [];
        $events->listen([TransactionBeginning::class, TransactionCommitted::class], function (object $event) use (&$retainedEvents): void {
            $retainedEvents[] = $event;
        });
        $completedHandler = fn () => null;
        $completedHandlerReference = WeakReference::create($completedHandler);

        $connection->whenTransactionRunsLongerThan(1, $completedHandler);
        $connection->transaction(fn () => null);
        $connection->resetForPool();
        unset($completedHandler);

        $this->assertCount(2, $retainedEvents);
        $this->assertNull($completedHandlerReference->get());

        $disconnectedHandler = fn () => null;
        $disconnectedHandlerReference = WeakReference::create($disconnectedHandler);

        $connection->whenTransactionRunsLongerThan(1, $disconnectedHandler);
        $connection->beginTransaction();
        $connection->disconnect();
        $connection->resetForPool();
        unset($disconnectedHandler);

        $this->assertCount(3, $retainedEvents);
        $this->assertNull($disconnectedHandlerReference->get());
    }

    public function testTransactionMethodRunsSuccessfully(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['beginTransaction', 'commit'])->getMock();
        $mock = $this->getMockConnection([], $pdo);
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit');
        $result = $mock->transaction(function ($db) {
            return $db;
        });
        $this->assertEquals($mock, $result);
    }

    public function testTransactionRetriesOnCommitDeadlockWhenPDOHasActiveTransaction(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'beginTransaction', 'commit', 'rollBack'])->getMock();
        $connection = $this->getMockConnection([], $pdo);
        $pdo->expects($this->exactly(2))->method('beginTransaction');
        $pdo->expects($this->exactly(2))->method('commit')->willReturnOnConsecutiveCalls(
            $this->throwException(new PDOExceptionStub('Serialization failure', '40001')),
            true
        );
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack');

        $result = $connection->transaction(static fn (): string => 'success', 2);

        $this->assertSame('success', $result);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTransactionRetriesOnSerializationFailure(bool $transactionIsActive): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessageIsOrContains('Serialization failure');

        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'beginTransaction', 'commit', 'rollBack'])->getMock();
        $mock = $this->getMockConnection([], $pdo);
        $pdo->expects($this->exactly(3))->method('inTransaction')->willReturn($transactionIsActive);
        $pdo->expects($this->exactly(3))->method('commit')->willThrowException(new PDOExceptionStub('Serialization failure', '40001'));
        $pdo->expects($this->exactly(3))->method('beginTransaction');
        $pdo->expects($this->exactly($transactionIsActive ? 3 : 0))->method('rollBack');
        $mock->transaction(function (): void {
        }, 3);
    }

    public function testTransactionMethodRetriesOnDeadlock(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageIsOrContains('Deadlock found when trying to get lock (Connection: conn, SQL: )');

        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'beginTransaction', 'commit', 'rollBack'])->getMock();
        $mock = $this->getMockConnection([], $pdo);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects($this->exactly(3))->method('beginTransaction');
        $pdo->expects($this->exactly(3))->method('rollBack');
        $pdo->expects($this->never())->method('commit');
        $mock->transaction(function (): never {
            throw new QueryException('conn', '', [], new PDOException('Deadlock found when trying to get lock'));
        }, 3);
    }

    #[TestWith(['40001'])]
    #[TestWith(['55P03'])]
    public function testTransactionRetriesNestedConcurrencyFailuresWithDriverMetadata(string $sqlState): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $previous = new PDOExceptionStub('Concurrent update could not complete.', $sqlState);
        $previous->errorInfo = [$sqlState, 7, $previous->getMessage()];
        $failure = new QueryException('test', 'update records set value = 1', [], $previous);
        $attempts = 0;
        $wrappedExceptions = 0;

        $result = $connection->transaction(function () use ($connection, $failure, &$attempts, &$wrappedExceptions): string {
            ++$attempts;

            try {
                return $connection->transaction(static function () use ($failure, $attempts): string {
                    if ($attempts === 1) {
                        throw $failure;
                    }

                    return 'success';
                });
            } catch (DeadlockException $exception) {
                ++$wrappedExceptions;

                $this->assertSame($failure->getCode(), $exception->getCode());
                $this->assertSame($failure->errorInfo, $exception->errorInfo);
                $this->assertSame($failure, $exception->getPrevious());

                throw $exception;
            }
        }, 2);

        $this->assertSame('success', $result);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $wrappedExceptions);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testMarkedExceptionsShareTheOuterTransactionAttemptLimitWithDeadlocks(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $conflict = new class extends RuntimeException implements ShouldRetryTransaction {};
        $outer = $inner = 0;

        try {
            $connection->transaction(function () use ($connection, $conflict, &$outer, &$inner): void {
                ++$outer;
                $connection->transaction(static function () use ($conflict, &$inner): never {
                    if (++$inner === 2) {
                        throw new PDOException('Deadlock found when trying to get lock');
                    }

                    throw $conflict;
                }, 3);
            }, 3);
            $this->fail('Expected the last snapshot conflict to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($conflict, $exception);
        }

        $this->assertSame(3, $outer);
        $this->assertSame($outer, $inner);
        $this->assertFalse($connection->inTransaction());
    }

    public function testTransactionMethodRollsbackAndThrows(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'beginTransaction', 'commit', 'rollBack'])->getMock();
        $mock = $this->getMockConnection([], $pdo);
        // $pdo->expects($this->once())->method('inTransaction');
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('rollBack');
        $pdo->expects($this->never())->method('commit');
        try {
            $mock->transaction(function () {
                throw new Exception('foo');
            });
        } catch (Exception $e) {
            $this->assertSame('foo', $e->getMessage());
        }
    }

    public function testRunMethodRetriesOnFailure(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');

        $pdo = $this->createStub(PDOStub::class);
        $mock = $this->getMockConnection(['tryAgainIfCausedByLostConnection'], $pdo);
        $mock->expects($this->once())->method('tryAgainIfCausedByLostConnection');

        $method->invokeArgs($mock, ['', [], function () {
            throw new QueryException('', '', [], new Exception);
        }]);
    }

    #[DataProvider('cancellations')]
    public function testRunMethodPreservesQueryCancellationWithoutRetryOrLogging(Throwable $cancellation): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $pdo = $this->createStub(PDOStub::class);
        $connection = $this->getMockConnection(['tryAgainIfCausedByLostConnection'], $pdo);
        $connection->expects($this->never())->method('tryAgainIfCausedByLostConnection');
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('hasListeners')->never()->with(QueryFailed::class);
        $events->expects('dispatch')->never()->with(Argument::type(QueryFailed::class));

        try {
            $method->invokeArgs($connection, ['select 1', [], fn () => throw $cancellation]);
            $this->fail('Expected the query cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    /**
     * Supply direct cancellation and a cleanup exception carrying it.
     */
    public static function cancellations(): iterable
    {
        yield 'direct' => [new CanceledException('Operation canceled.')];
        yield 'chained cleanup' => [new RuntimeException('Cleanup failed.', previous: new CanceledException('Operation canceled.'))];
    }

    public function testRunDispatchesQueryFailedWithTheFinalLogicalFailure(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = new PdoConnection(
            new PDOStub,
            'analytics',
            config: [
                'name' => 'analytics',
                'driver' => 'mysql',
                Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read',
            ],
        );
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $event = null;
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $exception = null;

        try {
            $method->invokeArgs($connection, [
                'select * from users where id = ?',
                [1],
                static fn (): never => throw new PDOException('Query failed.'),
            ]);
        } catch (QueryException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame('select * from users where id = ?', $event->sql);
        $this->assertSame([1], $event->bindings);
        $this->assertGreaterThanOrEqual(0.0, $event->time);
        $this->assertSame($connection, $event->connection);
        $this->assertSame('analytics', $event->connectionName);
        $this->assertSame('read', $event->readWriteType);
        $this->assertSame($exception, $event->exception);
    }

    public function testRunDispatchesTheReconnectorThrowableAsTheFinalFailure(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $reconnectorException = new RuntimeException('Unable to reconnect.');
        $connection->setReconnector(static function (Connection $connection) use ($reconnectorException): never {
            throw $reconnectorException;
        });
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $event = null;
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $exception = null;

        try {
            $method->invokeArgs($connection, [
                'select 1',
                [],
                static fn (): never => throw new PDOException('server has gone away'),
            ]);
        } catch (RuntimeException $thrown) {
            $exception = $thrown;
        }

        $this->assertSame($reconnectorException, $exception);
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($reconnectorException, $event->exception);
    }

    public function testRunDispatchesLostConnectionExceptionWhenNoReconnectorExists(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $event = null;
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $exception = null;

        try {
            $method->invokeArgs($connection, [
                'select 1',
                [],
                static fn (): never => throw new PDOException('server has gone away'),
            ]);
        } catch (LostConnectionException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(LostConnectionException::class, $exception);
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($exception, $event->exception);
    }

    public function testRunReportsAMissingConnectionDriverFailureAsTheQueryFailure(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setPdo(null);
        $driverFailure = new PDOException('SQLSTATE[HY000] [14] unable to open database file');
        $connection->setReconnector(static function () use ($driverFailure): never {
            throw $driverFailure;
        });
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $event = null;
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $exception = null;

        try {
            $method->invokeArgs($connection, [
                'select ?',
                [1],
                fn (): never => $this->fail('The query must not run without a connection.'),
            ]);
        } catch (QueryException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertSame($driverFailure, $exception->getPrevious());
        $this->assertSame('select ?', $exception->getSql());
        $this->assertSame([1], $exception->getBindings());
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($exception, $event->exception);
        $this->assertSame(1, $connection->getErrorCount());
    }

    public function testRunReportsAFailedLostConnectionReconnectAsTheQueryFailure(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $driverFailure = new PDOException('SQLSTATE[HY000] [2002] Connection refused');
        $connection->setReconnector(static function () use ($driverFailure): never {
            throw $driverFailure;
        });
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $event = null;
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $exception = null;

        try {
            $method->invokeArgs($connection, [
                'select 1',
                [],
                static fn (): never => throw new PDOException('server has gone away'),
            ]);
        } catch (QueryException $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertSame($driverFailure, $exception->getPrevious());
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($exception, $event->exception);
        $this->assertSame(2, $connection->getErrorCount());
    }

    public function testRunRethrowsAReconnectQueryExceptionWithoutCountingItAgain(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setPdo(null);
        // A ConnectionEstablished listener's query has already reported its own failure.
        $listenerFailure = new QueryException('test', 'select 2', [], new PDOException('Listener query failed.'));
        $connection->setReconnector(static function () use ($listenerFailure): never {
            throw $listenerFailure;
        });

        try {
            $method->invokeArgs($connection, [
                'select 1',
                [],
                fn (): never => $this->fail('The query must not run without a connection.'),
            ]);
            $this->fail('Expected the listener query failure to be rethrown.');
        } catch (QueryException $exception) {
            $this->assertSame($listenerFailure, $exception);
        }

        $this->assertSame(0, $connection->getErrorCount());
    }

    #[DataProvider('driverCancellations')]
    public function testRunPreservesCancellationDuringAQueryReconnect(Throwable $cancellation): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setPdo(null);
        $connection->setReconnector(static function () use ($cancellation): never {
            throw $cancellation;
        });
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('hasListeners')->never()->with(QueryFailed::class);
        $events->expects('dispatch')->never()->with(Argument::type(QueryFailed::class));

        try {
            $method->invokeArgs($connection, [
                'select 1',
                [],
                fn (): never => $this->fail('The query must not run without a connection.'),
            ]);
            $this->fail('Expected the reconnect cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->getErrorCount());
    }

    /**
     * Supply direct cancellation and a driver failure carrying it.
     */
    public static function driverCancellations(): iterable
    {
        yield 'direct' => [new CanceledException('Operation canceled.')];
        yield 'chained driver failure' => [new PDOException('Connect failed.', previous: new CanceledException('Operation canceled.'))];
    }

    #[DataProvider('pdoDriverErrors')]
    public function testPdoConnectionClassifiesNativeDriverErrors(Exception $exception, bool $expected): void
    {
        $connection = $this->getMockConnection();

        $this->assertSame(
            $expected,
            (new ReflectionClass(PdoConnection::class))->getMethod('isDriverError')->invoke($connection, $exception),
        );
    }

    /**
     * Supply PDO driver failures and unrelated exceptions.
     */
    public static function pdoDriverErrors(): iterable
    {
        yield 'pdo exception' => [new PDOException('SQLSTATE[HY000] [1045] Access denied for user'), true];
        yield 'pdo warning' => [new ErrorException('PDO::__construct(): SSL operation failed with code 1.'), true];
        yield 'mysqlnd warning' => [new ErrorException('Packets out of order. Expected 1 received 0. Packet size=23'), true];
        yield 'unrelated warning' => [new ErrorException('Undefined array key "host"'), false];
        yield 'reconnector failure' => [new RuntimeException('Unable to reconnect.'), false];
    }

    public function testRunEmitsOnlyQueryExecutedWhenLostConnectionRetrySucceeds(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setReconnector(static function (Connection $connection): void {
        });
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(QueryExecuted::class));
        $events->expects('dispatch')->never()->with(Argument::type(QueryFailed::class));
        $attempts = 0;

        $result = $method->invokeArgs($connection, [
            'select 1',
            [],
            static function () use (&$attempts): string {
                if (++$attempts === 1) {
                    throw new PDOException('server has gone away');
                }

                return 'retried';
            },
        ]);

        $this->assertSame('retried', $result);
        $this->assertSame(2, $attempts);
    }

    public function testRunSkipsQueryFailedDispatchWhenNoListenersAreRegistered(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('run');
        $connection = $this->getMockConnection();
        $connection->setEventDispatcher($events = Double::for(Dispatcher::class)->strict());
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(false);
        $events->expects('dispatch')->never();

        $this->expectException(QueryException::class);

        $method->invokeArgs($connection, [
            'select 1',
            [],
            static fn (): never => throw new PDOException('Query failed.'),
        ]);
    }

    public function testStreamingRunsLazilyAndLogsOnlyAfterExhaustion(): void
    {
        $connection = new NeutralConnectionForTest(config: ['name' => 'analytics']);
        $connection->enableQueryLog();
        $received = null;
        $event = null;
        $connection->beforeExecuting(static function (string &$query, array &$bindings): void {
            $query = 'select ? as modified';
            $bindings = [2];
        });
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(true);
        $events->expects('dispatch')->resolves(
            static function (QueryExecuted $dispatched) use (&$event): void {
                $event = $dispatched;
            },
        );
        $connection->setEventDispatcher($events);

        $stream = $this->runStreamingQuery($connection, function (string $query, array $bindings) use ($connection, &$received): Generator {
            $received = [$query, $bindings];
            $connection->setLatestReadWriteTypeForTest('read');

            yield 'first' => 2;
            yield 'second' => 3;
        });

        $this->assertNull($received);
        $this->assertNull($event);
        $this->assertSame([], $connection->getQueryLog());

        $stream->rewind();

        $this->assertSame(['select ? as modified', [2]], $received);
        $this->assertSame('first', $stream->key());
        $this->assertSame(2, $stream->current());
        $this->assertNull($event);
        $this->assertSame([], $connection->getQueryLog());

        usleep(3000);
        $connection->setLatestReadWriteTypeForTest('write');
        $stream->next();

        $this->assertSame('second', $stream->key());
        $this->assertSame(3, $stream->current());
        $this->assertNull($event);

        $connection->setLatestReadWriteTypeForTest('write');
        $stream->next();

        $this->assertFalse($stream->valid());
        $this->assertInstanceOf(QueryExecuted::class, $event);
        $this->assertSame('select ? as modified', $event->sql);
        $this->assertSame([2], $event->bindings);
        $this->assertSame('read', $event->readWriteType);
        $this->assertSame('analytics', $event->connectionName);
        $this->assertGreaterThanOrEqual(3 - self::SLEEP_TOLERANCE_MILLISECONDS, $event->time);
        $this->assertSame($event->time, $connection->totalQueryDuration());
        $this->assertSame([[
            'query' => 'select ? as modified',
            'bindings' => [2],
            'time' => $event->time,
            'readWriteType' => 'read',
        ]], $connection->getQueryLog());
    }

    public function testStreamingReconnectsMissingResourcesOnlyWhenAdvanced(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->driverResourcesPresent = false;
        $reconnects = 0;
        $connection->setReconnector(static function (NeutralConnectionForTest $connection) use (&$reconnects): void {
            ++$reconnects;
            $connection->driverResourcesPresent = true;
        });

        $stream = $this->runStreamingQuery($connection, static fn (): array => [1]);

        $this->assertSame(0, $reconnects);
        $this->assertSame([1], iterator_to_array($stream));
        $this->assertSame(1, $reconnects);
    }

    public function testStreamingReportsAMissingConnectionDriverFailureAsTheQueryFailure(): void
    {
        $connection = $this->getMockConnection();
        $connection->setPdo(null);
        $reconnects = 0;
        $driverFailure = new PDOException('SQLSTATE[HY000] [14] unable to open database file');
        $connection->setReconnector(static function () use (&$reconnects, $driverFailure): never {
            ++$reconnects;

            throw $driverFailure;
        });
        $event = null;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->resolves(
            static function (QueryFailed $dispatched) use (&$event): void {
                $event = $dispatched;
            },
        );
        $connection->setEventDispatcher($events);

        $stream = $this->runStreamingQuery($connection, fn (): never => $this->fail('The query must not run without a connection.'));

        $this->assertSame(0, $reconnects);

        try {
            iterator_to_array($stream);
            $this->fail('Expected the reconnect failure to be reported.');
        } catch (QueryException $exception) {
            $this->assertSame($driverFailure, $exception->getPrevious());
            $this->assertSame('select ?', $exception->getSql());
            $this->assertInstanceOf(QueryFailed::class, $event);
            $this->assertSame($exception, $event->exception);
        }

        $this->assertSame(1, $reconnects);
        $this->assertSame(1, $connection->getErrorCount());
    }

    public function testStreamingEmptyAndPretendResultsStillLogCompletion(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();

        $this->assertSame([], iterator_to_array($this->runStreamingQuery($connection, static fn (): array => [])));
        $this->assertCount(1, $connection->getQueryLog());

        $queries = $connection->pretend(function () use ($connection): void {
            $stream = $this->runStreamingQuery($connection, function () use ($connection): array {
                $this->assertTrue($connection->pretending());

                return [];
            });

            $this->assertSame([], iterator_to_array($stream));
        });

        $this->assertSame('select 1', $queries[0]['query']);
    }

    public function testStreamingRetriesALostConnectionBeforeTheFirstValue(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $reconnects = 0;
        $attempts = 0;
        $connection->setReconnector(static function () use (&$reconnects): void {
            ++$reconnects;
        });
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(QueryExecuted::class));
        $connection->setEventDispatcher($events);

        $stream = $this->runStreamingQuery($connection, static function () use ($connection, &$attempts): Generator {
            $connection->setLatestReadWriteTypeForTest('read');

            if (++$attempts === 1) {
                throw new RuntimeException('server has gone away');
            }

            yield 1;
        });

        $this->assertSame([1], iterator_to_array($stream));
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $reconnects);
        $this->assertSame(1, $connection->getErrorCount());
        $this->assertCount(1, $connection->getQueryLog());
    }

    public function testStreamingReportsOneFinalFailureWhenTheRetryAlsoFails(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $reconnects = 0;
        $attempts = 0;
        $failure = new RuntimeException('server has gone away');
        $connection->setReconnector(static function () use (&$reconnects): void {
            ++$reconnects;
        });
        $event = null;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->resolves(
            static function (QueryFailed $dispatched) use (&$event): void {
                $event = $dispatched;
            },
        );
        $connection->setEventDispatcher($events);
        $thrown = null;

        try {
            iterator_to_array($this->runStreamingQuery($connection, static function () use (&$attempts, $failure): never {
                ++$attempts;

                throw $failure;
            }));
        } catch (QueryException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $thrown);
        $this->assertSame($failure, $thrown->getPrevious());
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($thrown, $event->exception);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $reconnects);
        $this->assertSame(2, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    public function testStreamingLateFailureRetainsItsRoleAndNeverRetries(): void
    {
        $connection = new NeutralConnectionForTest(config: ['name' => 'analytics', 'host' => 'analytics.internal']);
        $connection->enableQueryLog();
        $connection->setReconnector(static fn (): never => throw new LogicException('Unexpected retry.'));
        $failure = new RuntimeException('server has gone away');
        $event = null;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->resolves(
            static function (QueryFailed $dispatched) use (&$event): void {
                $event = $dispatched;
            },
        );
        $connection->setEventDispatcher($events);
        $stream = $this->runStreamingQuery($connection, static function () use ($connection, $failure): Generator {
            $connection->setLatestReadWriteTypeForTest('read');

            yield 1;

            throw $failure;
        });
        $stream->rewind();
        $connection->setLatestReadWriteTypeForTest('write');
        $thrown = null;

        try {
            $stream->next();
        } catch (QueryException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $thrown);
        $this->assertSame($failure, $thrown->getPrevious());
        $this->assertSame('read', $thrown->readWriteType);
        $this->assertSame('analytics.internal', $thrown->getConnectionDetails()['host']);
        $this->assertSame('select ?', $thrown->getSql());
        $this->assertSame([1], $thrown->getBindings());
        $this->assertInstanceOf(QueryFailed::class, $event);
        $this->assertSame($thrown, $event->exception);
        $this->assertSame('read', $event->readWriteType);
        $this->assertSame(1, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    public function testAbandonedStreamingCleansUpWithoutSuccess(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never();
        $events->expects('dispatch')->never();
        $connection->setEventDispatcher($events);
        $cleaned = false;

        foreach ($this->runStreamingQuery($connection, static function () use (&$cleaned): Generator {
            try {
                yield 1;
                yield 2;
            } finally {
                $cleaned = true;
            }
        }) as $value) {
            $this->assertSame(1, $value);
            break;
        }

        $this->assertTrue($cleaned);
        $this->assertSame([], $connection->getQueryLog());
        $this->assertSame(0.0, $connection->totalQueryDuration());
        $this->assertSame(0, $connection->getErrorCount());
    }

    public function testStreamingConsumerExceptionsCleanUpWithoutQueryEvents(): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never();
        $events->expects('dispatch')->never();
        $connection->setEventDispatcher($events);
        $failure = new RuntimeException('consumer failed');
        $cleaned = false;
        $thrown = null;

        try {
            foreach ($this->runStreamingQuery($connection, static function () use (&$cleaned): Generator {
                try {
                    yield 1;
                } finally {
                    $cleaned = true;
                }
            }) as $value) {
                throw $failure;
            }
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($failure, $thrown);
        $this->assertTrue($cleaned);
        $this->assertSame(0, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    #[DataProvider('cancellations')]
    public function testStreamingCancellationCleansUpWithoutWrappingOrEvents(Throwable $cancellation): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never();
        $events->expects('dispatch')->never();
        $connection->setEventDispatcher($events);
        $cleaned = false;
        $thrown = null;

        try {
            iterator_to_array($this->runStreamingQuery($connection, static function () use ($cancellation, &$cleaned): Generator {
                try {
                    yield 1;

                    throw $cancellation;
                } finally {
                    $cleaned = true;
                }
            }));
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $this->assertSame($cancellation, $thrown);
        $this->assertTrue($cleaned);
        $this->assertSame(0, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    #[DataProvider('closedStreamProvider')]
    public function testClosedStreamingCleansUpWithoutWrappingOrEvents(bool $yieldFirst): void
    {
        $connection = new NeutralConnectionForTest;
        $connection->enableQueryLog();
        $connection->setReconnector(static fn (): never => throw new LogicException('Unexpected retry.'));
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never();
        $events->expects('dispatch')->never();
        $connection->setEventDispatcher($events);
        $closed = new StreamClosedException('The stream is closed.');
        $cleaned = false;
        $thrown = null;
        $values = [];

        try {
            foreach ($this->runStreamingQuery($connection, static function () use ($yieldFirst, $closed, &$cleaned): Generator {
                try {
                    if ($yieldFirst) {
                        yield 1;
                    }

                    throw $closed;
                } finally {
                    $cleaned = true;
                }
            }) as $value) {
                $values[] = $value;
            }
        } catch (StreamClosedException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($closed, $thrown);
        $this->assertSame($yieldFirst ? [1] : [], $values);
        $this->assertTrue($cleaned);
        $this->assertSame(0, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
        $this->assertSame(0.0, $connection->totalQueryDuration());
    }

    /**
     * Provide closure before and after the first streamed value.
     */
    public static function closedStreamProvider(): array
    {
        return [
            'before first value' => [false],
            'after first value' => [true],
        ];
    }

    public function testStreamingUsesTheDriverRetryPolicyBeforeAnyValue(): void
    {
        $connection = new class extends NeutralConnectionForTest {
            public int $retryDecisions = 0;

            /**
             * Reject retries through the driver's retry policy.
             */
            protected function tryAgainIfCausedByLostConnection(QueryException $e, string $query, array $bindings, Closure $callback): mixed
            {
                ++$this->retryDecisions;

                throw $e;
            }
        };
        $failure = new RuntimeException('server has gone away');
        $thrown = null;

        try {
            iterator_to_array($this->runStreamingQuery($connection, static fn (): never => throw $failure));
        } catch (QueryException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $thrown);
        $this->assertSame($failure, $thrown->getPrevious());
        $this->assertSame(1, $connection->retryDecisions);
    }

    public function testStreamingNeverRetriesWithinATransaction(): void
    {
        $connection = new NeutralTransactionConnectionForTest;
        $connection->setReconnector(static fn (): never => throw new LogicException('Unexpected retry.'));
        $connection->beginTransaction();
        $failure = new RuntimeException('server has gone away');
        $thrown = null;

        try {
            iterator_to_array($this->runStreamingQuery($connection, static fn (): never => throw $failure));
        } catch (QueryException $exception) {
            $thrown = $exception;
        } finally {
            $connection->rollBack();
        }

        $this->assertInstanceOf(QueryException::class, $thrown);
        $this->assertSame($failure, $thrown->getPrevious());
        $this->assertSame(1, $connection->getErrorCount());
    }

    public function testQueryExceptionConstructionCanBeOverriddenForBufferedAndStreamingQueries(): void
    {
        $connection = new class extends NeutralConnectionForTest {
            public int $exceptionsCreated = 0;

            /**
             * Create a query exception with driver-specific context.
             */
            protected function newQueryException(string $query, array $bindings, Exception $previous): QueryException
            {
                ++$this->exceptionsCreated;

                return new QueryException('custom', $query, $bindings, $previous);
            }
        };
        $failure = new RuntimeException('query failed');

        foreach (['run', 'runStreaming'] as $methodName) {
            $method = (new ReflectionClass(Connection::class))->getMethod($methodName);
            $thrown = null;

            try {
                $result = $method->invoke($connection, 'select ?', [1], static fn (): never => throw $failure);

                if ($result instanceof Generator) {
                    iterator_to_array($result);
                }
            } catch (QueryException $exception) {
                $thrown = $exception;
            }

            $this->assertInstanceOf(QueryException::class, $thrown);
            $this->assertSame('custom', $thrown->getConnectionName());
            $this->assertSame($failure, $thrown->getPrevious());
        }

        $this->assertSame(2, $connection->exceptionsCreated);
        $this->assertSame(2, $connection->getErrorCount());
    }

    public function testStreamingQueryExceptionsHonorBindingMasking(): void
    {
        foreach ([false, true] as $maskBindings) {
            $connection = new NeutralConnectionForTest(config: [
                'mask_bindings_in_exception_messages' => $maskBindings,
            ]);
            $failure = new RuntimeException('query failed');
            $thrown = null;

            try {
                iterator_to_array($this->runStreamingQuery($connection, static fn (): never => throw $failure));
            } catch (QueryException $exception) {
                $thrown = $exception;
            }

            $this->assertInstanceOf(QueryException::class, $thrown);
            $this->assertStringContainsString('SQL: select ' . ($maskBindings ? '?' : '1') . ')', $thrown->getMessage());
            $this->assertSame([1], $thrown->getBindings());
            $this->assertSame($failure, $thrown->getPrevious());
        }
    }

    public function testDriversCanPropagateNonDatabaseExceptionsWithoutWrapping(): void
    {
        $connection = new class extends NeutralConnectionForTest {
            /**
             * Preserve failures outside the database exception boundary.
             */
            protected function newQueryException(string $query, array $bindings, Exception $previous): QueryException
            {
                throw $previous;
            }
        };
        $connection->enableQueryLog();
        $failure = new InvalidArgumentException('Invalid query parameters.');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->times(2)->with(QueryFailed::class)->returns(true);
        $events->expects('dispatch')->times(2)->with(Argument::satisfies(
            static fn (QueryFailed $event): bool => $event->exception === $failure,
        ));
        $connection->setEventDispatcher($events);

        foreach (['run', 'runStreaming'] as $methodName) {
            $method = (new ReflectionClass(Connection::class))->getMethod($methodName);
            $thrown = null;

            try {
                $result = $method->invoke($connection, 'select ?', [1], static fn (): never => throw $failure);

                if ($result instanceof Generator) {
                    iterator_to_array($result);
                }
            } catch (InvalidArgumentException $exception) {
                $thrown = $exception;
            }

            $this->assertSame($failure, $thrown);
        }

        $this->assertSame(2, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    public function testStreamingPreservesUniqueConstraintEnrichment(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $failure = new PDOException('UNIQUE constraint failed: users.email, users.team_id');
        $thrown = null;

        try {
            iterator_to_array($this->runStreamingQuery($connection, static fn (): never => throw $failure));
        } catch (UniqueConstraintViolationException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(UniqueConstraintViolationException::class, $thrown);
        $this->assertSame(['email', 'team_id'], $thrown->columns);
        $this->assertNull($thrown->index);
        $this->assertSame($failure, $thrown->getPrevious());
    }

    public function testRunMethodNeverRetriesIfWithinTransaction(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageIsOrContains('(Connection: conn, SQL: ) (Connection: test, Host: , Port: , Database: , SQL: )');

        $method = (new ReflectionClass(Connection::class))->getMethod('run');

        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['beginTransaction'])->getMock();
        $mock = $this->getMockConnection(['tryAgainIfCausedByLostConnection'], $pdo);
        $pdo->expects($this->once())->method('beginTransaction');
        $mock->expects($this->never())->method('tryAgainIfCausedByLostConnection');
        $mock->beginTransaction();

        $method->invokeArgs($mock, ['', [], function (): never {
            throw new QueryException('conn', '', [], new Exception);
        }]);
    }

    public function testTableNormalizesIntegerBackedEnumName(): void
    {
        $connection = $this->getMockConnection();
        $connection->setQueryGrammar(Double::for(Grammar::class)->strict());
        $connection->setPostProcessor(Double::for(Processor::class)->strict());

        $builder = $connection->table(DatabaseTableName::Zero);

        $this->assertSame('0', $builder->from);
    }

    public function testPrepareBindings(): void
    {
        $date = Double::for(DateTime::class)->strict();
        $date->expects('format')->with('foo')->returns('bar');
        $bindings = ['test' => $date];
        $conn = $this->getMockConnection();
        $grammar = Double::for(Grammar::class)->strict();
        $grammar->expects('getDateFormat')->returns('foo');
        $conn->setQueryGrammar($grammar);
        $result = $conn->prepareBindings($bindings);
        $this->assertEquals(['test' => 'bar'], $result);
    }

    public function testLogQueryFiresEventsIfSet(): void
    {
        $connection = $this->getMockConnection();
        $connection->logQuery('foo', [], time());
        $events = new EventFake(new EventsDispatcher);
        $connection->setEventDispatcher($events);
        $connection->logQuery('foo', [], null);
        $events->assertDispatchedOnce(QueryExecuted::class);
    }

    public function testLogQuerySkipsDispatchWhenNoListenersAreRegistered(): void
    {
        $connection = $this->getMockConnection();
        $events = Double::for(Dispatcher::class)->strict();
        $connection->setEventDispatcher($events);
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(false);
        $events->expects('dispatch')->never();
        $connection->logQuery('foo', [], null);
    }

    public function testBeforeExecutingHooksCanBeRegistered(): void
    {
        $this->expectExceptionObject(new Exception('The callback was fired'));

        $connection = $this->getMockConnection();
        $connection->beforeExecuting(function (): never {
            throw new Exception('The callback was fired');
        });
        $connection->select('foo bar', ['baz']);
    }

    public function testBeforeStartingTransactionHooksCanBeRegistered(): void
    {
        $this->expectExceptionObject(new Exception('The callback was fired'));

        $connection = $this->getMockConnection();
        $connection->beforeStartingTransaction(function (): never {
            throw new Exception('The callback was fired');
        });
        $connection->beginTransaction();
    }

    public function testBeginPublicationFailureRollsBackAndPreservesTheOriginalFailure(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $publicationFailure = new RuntimeException('manager begin failure');
        $cleanupFailure = new RuntimeException('manager rollback failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1)->throws($publicationFailure);
        $manager->expects('rollback')->with('default', 0)->throws($cleanupFailure);
        $connection->setTransactionManager($manager);

        try {
            $connection->beginTransaction();
            $this->fail('Expected transaction publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationFailure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testBeginPublicationCleanupPreservesCancellation(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $publicationFailure = new RuntimeException('manager begin failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1)->throws($publicationFailure);
        $manager->expects('rollback')->with('default', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->beginTransaction();
            $this->fail('Expected rollback cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testBeginPublicationCancellationRemainsPrimaryOverCleanupCancellation(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $cleanupCancellation = new CanceledException('manager rollback canceled');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1)->throws($cancellation);
        $manager->expects('rollback')->with('default', 0)->throws($cleanupCancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->beginTransaction();
            $this->fail('Expected transaction publication cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function testBeganEventFailureRollsBackPublishedTransactionState(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $failure = new RuntimeException('began listener failure');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionBeginning::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionBeginning::class))->throws($failure);
        $events->expects('hasListeners')->with(TransactionRolledBack::class)->returns(false);
        $connection->setEventDispatcher($events);

        try {
            $connection->beginTransaction();
            $this->fail('Expected the transaction event to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $this->assertCount(0, $manager->getPendingTransactions());
    }

    public function testCommittingEventFailureRollsBackManagedTransaction(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $failure = new RuntimeException('committing listener failure');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionBeginning::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionCommitting::class))->throws($failure);
        $events->expects('hasListeners')->with(TransactionRolledBack::class)->returns(false);
        $connection->setEventDispatcher($events);

        try {
            $connection->transaction(static fn (): null => null);
            $this->fail('Expected the committing event to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $this->assertCount(0, $manager->getPendingTransactions());
    }

    public function testManagedTransactionFailureRemainsPrimaryWhenRollbackCleanupFails(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $failure = new RuntimeException('transaction callback failure');
        $cleanupFailure = new RuntimeException('rollback callback failure');
        $cleanupCalls = 0;

        try {
            $connection->transaction(function (Connection $connection) use (
                $failure,
                $cleanupFailure,
                &$cleanupCalls
            ): never {
                $connection->afterRollBack(function () use ($cleanupFailure, &$cleanupCalls): never {
                    ++$cleanupCalls;

                    throw $cleanupFailure;
                });

                throw $failure;
            });
            $this->fail('Expected the transaction callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $cleanupCalls);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
    }

    public function testManagedTransactionDoesNotRetryWhenRollbackCleanupFails(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $failure = new QueryException(
            'default',
            '',
            [],
            new PDOException('Deadlock found when trying to get lock')
        );
        $cleanupFailure = new RuntimeException('rollback callback failure');
        $callbackCalls = 0;

        try {
            $connection->transaction(function (Connection $connection) use (
                $failure,
                $cleanupFailure,
                &$callbackCalls
            ): never {
                ++$callbackCalls;

                $connection->afterRollBack(static function () use ($cleanupFailure): never {
                    throw $cleanupFailure;
                });

                throw $failure;
            }, 2);
            $this->fail('Expected the transaction callback to fail.');
        } catch (QueryException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $callbackCalls);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
    }

    #[DataProvider('cancellations')]
    public function testManagedTransactionRollbackCleanupPreservesCancellation(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $failure = new RuntimeException('transaction callback failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('rollback')->with('default', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->transaction(static fn (): never => throw $failure);
            $this->fail('Expected rollback cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testManagedTransactionCancellationRemainsPrimaryOverRollbackCancellation(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $cleanupCancellation = new CanceledException('rollback cleanup canceled');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('rollback')->with('default', 0)->throws($cleanupCancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->transaction(static fn (): never => throw $cancellation);
            $this->fail('Expected transaction callback cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationIsNotRetriedOrWrappedWhenItsCleanupErrorMentionsDeadlock(bool $nested): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $failure = new RuntimeException('Deadlock found when trying to get lock', previous: new CanceledException('Callback canceled.'));
        $calls = 0;
        if ($nested) {
            $connection->beginTransaction();
        }

        try {
            $connection->transaction(static function () use ($failure, &$calls): never {
                ++$calls;
                throw $failure;
            }, attempts: 2);
            $this->fail('Cancellation must stop the transaction without reclassification.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        } finally {
            if ($nested) {
                $connection->rollBack();
            }
        }

        $this->assertSame(1, $calls);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testNestedDeadlockFailureRemainsPrimaryWhenRollbackCleanupFails(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $failure = new QueryException(
            'default',
            '',
            [],
            new PDOException('Deadlock found when trying to get lock')
        );
        $cleanupFailure = new RuntimeException('rollback callback failure');
        $cleanupCalls = 0;

        try {
            $connection->transaction(function (Connection $connection) use (
                $failure,
                $cleanupFailure,
                &$cleanupCalls
            ): never {
                $connection->afterRollBack(function () use ($cleanupFailure, &$cleanupCalls): never {
                    ++$cleanupCalls;

                    throw $cleanupFailure;
                });

                throw $failure;
            });
            $this->fail('Expected the nested transaction to deadlock.');
        } catch (DeadlockException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertSame(1, $cleanupCalls);
        $this->assertSame(1, $connection->transactionLevel());
        $this->assertTrue($connection->getPdo()->inTransaction());
        $this->assertCount(1, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());

        $connection->rollBack();
    }

    #[DataProvider('cancellations')]
    public function testNestedDeadlockRollbackCleanupPreservesCancellation(Throwable $cancellation): void
    {
        $connection = new NeutralTransactionConnectionForTest(
            'analytics',
            '',
            ['name' => 'analytics', 'driver' => 'http']
        );
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->times(2);
        $manager->expects('rollback')->with('analytics', 1)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $failure = new QueryException(
            'analytics',
            '',
            [],
            new RuntimeException('Deadlock found when trying to get lock')
        );

        try {
            $connection->transaction(static fn (): never => throw $failure);
            $this->fail('Expected nested rollback cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(1, $connection->transactionLevel());
        $this->assertTrue($connection->inTransaction());

        $connection->unsetTransactionManager();
        $connection->rollBack();
    }

    public function testExplicitCommittingEventFailureLeavesTheTransactionCallerOwned(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $connection->beginTransaction();
        $failure = new RuntimeException('committing listener failure');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionCommitting::class))->throws($failure);
        $connection->setEventDispatcher($events);

        try {
            $connection->commit();
            $this->fail('Expected the committing event to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $connection->transactionLevel());
        $this->assertTrue($connection->getPdo()->inTransaction());

        $connection->unsetEventDispatcher();
        $connection->rollBack();
    }

    public function testManagerCommitFailureStillDispatchesCommittedEventAfterPhysicalCommit(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $failure = new RuntimeException('after commit callback failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('commit')->with('default', 1, 0)->throws($failure);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();

        $eventDispatched = false;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitted::class)->returns(true);
        $events->expects('dispatch')
            ->with(Argument::type(TransactionCommitted::class))
            ->resolves(function () use (&$eventDispatched): void {
                $eventDispatched = true;
            });
        $connection->setEventDispatcher($events);

        try {
            $connection->commit();
            $this->fail('Expected transaction-manager commit to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($eventDispatched);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testManagedTransactionManagerCancellationSkipsCommittedEvent(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('commit')->with('default', 1, 0)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionBeginning::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(false);
        $events->expects('hasListeners')->never()->with(TransactionCommitted::class);
        $connection->setEventDispatcher($events);

        try {
            $connection->transaction(static fn (): null => null);
            $this->fail('Expected manager commit cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testManagedTransactionEventCancellationSupersedesManagerFailure(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $managerFailure = new RuntimeException('manager commit failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('commit')->with('default', 1, 0)->throws($managerFailure);
        $connection->setTransactionManager($manager);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionBeginning::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionCommitted::class))->throws($cancellation);
        $connection->setEventDispatcher($events);

        try {
            $connection->transaction(static fn (): null => null);
            $this->fail('Expected committed event cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testExplicitCommitManagerCancellationSkipsCommittedEvent(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('commit')->with('default', 1, 0)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(false);
        $events->expects('hasListeners')->never()->with(TransactionCommitted::class);
        $connection->setEventDispatcher($events);

        try {
            $connection->commit();
            $this->fail('Expected manager commit cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testExplicitCommitEventCancellationSupersedesManagerFailure(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $managerFailure = new RuntimeException('manager commit failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('commit')->with('default', 1, 0)->throws($managerFailure);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionCommitting::class)->returns(false);
        $events->expects('hasListeners')->with(TransactionCommitted::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionCommitted::class))->throws($cancellation);
        $connection->setEventDispatcher($events);

        try {
            $connection->commit();
            $this->fail('Expected committed event cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function testCommitFailureDoesNotRetryWhenRollbackCleanupFails(): void
    {
        $commitFailure = new PDOExceptionStub('Serialization failure', '40001');
        $cleanupFailure = new RuntimeException('rollback callback failure');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException($commitFailure);
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack');

        $connection = $this->getMockConnection([], $pdo);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $cleanupCalls = 0;

        try {
            $connection->transaction(function (Connection $connection) use (&$cleanupCalls, $cleanupFailure): void {
                $connection->afterRollBack(function () use (&$cleanupCalls, $cleanupFailure): never {
                    ++$cleanupCalls;

                    throw $cleanupFailure;
                });
            }, 2);
            $this->fail('Expected the physical commit to fail.');
        } catch (PDOException $exception) {
            $this->assertSame($commitFailure, $exception);
        }

        $this->assertSame(1, $cleanupCalls);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
    }

    #[DataProvider('cancellations')]
    public function testLostConnectionCommitCleanupPreservesCancellation(Throwable $cancellation): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException(
            new PDOException('server has gone away')
        );
        $connection = $this->getMockConnection([], $pdo);
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('test', 1);
        $manager->expects('rollback')->with('test', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->transaction(static fn (): null => null);
            $this->fail('Expected lost connection cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
    }

    #[DataProvider('cancellations')]
    public function testCommitRollbackCleanupPreservesCancellationWithoutRetry(Throwable $cancellation): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException(
            new PDOExceptionStub('Serialization failure', '40001')
        );
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack');
        $connection = $this->getMockConnection([], $pdo);
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('test', 1);
        $manager->expects('rollback')->with('test', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $callbackCalls = 0;

        try {
            $connection->transaction(static function () use (&$callbackCalls): void {
                ++$callbackCalls;
            }, 2);
            $this->fail('Expected commit rollback cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(1, $callbackCalls);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testCommitCancellationRemainsPrimaryOverRollbackCancellation(): void
    {
        $cancellation = new CanceledException('physical commit canceled');
        $cleanupCancellation = new CanceledException('commit rollback cleanup canceled');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException($cancellation);
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack');
        $connection = $this->getMockConnection([], $pdo);
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('test', 1);
        $manager->expects('rollback')->with('test', 0)->throws($cleanupCancellation);
        $connection->setTransactionManager($manager);

        try {
            $connection->transaction(static fn (): null => null);
            $this->fail('Expected physical commit cancellation to be thrown.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testManagerRollbackFailureStillDispatchesRolledBackEvent(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $failure = new RuntimeException('manager rollback failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('rollback')->with('default', 0)->throws($failure);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();

        $eventDispatched = false;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionRolledBack::class)->returns(true);
        $events->expects('dispatch')
            ->with(Argument::type(TransactionRolledBack::class))
            ->resolves(function () use (&$eventDispatched): void {
                $eventDispatched = true;
            });
        $connection->setEventDispatcher($events);

        try {
            $connection->rollBack();
            $this->fail('Expected transaction-manager rollback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($eventDispatched);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testExplicitRollbackManagerCancellationSkipsRolledBackEvent(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('rollback')->with('default', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->never()->with(TransactionRolledBack::class);
        $connection->setEventDispatcher($events);

        try {
            $connection->rollBack();
            $this->fail('Expected manager rollback cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testExplicitRollbackEventCancellationSupersedesManagerFailure(Throwable $cancellation): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $managerFailure = new RuntimeException('manager rollback failure');
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('default', 1);
        $manager->expects('rollback')->with('default', 0)->throws($managerFailure);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionRolledBack::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionRolledBack::class))->throws($cancellation);
        $connection->setEventDispatcher($events);

        try {
            $connection->rollBack();
            $this->fail('Expected rolled back event cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    public function testRolledBackEventFailureOccursAfterManagerCleanup(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $failure = new RuntimeException('rolled back listener failure');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(TransactionRolledBack::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(TransactionRolledBack::class))->throws($failure);
        $connection->setEventDispatcher($events);

        try {
            $connection->rollBack();
            $this->fail('Expected the rolled back event to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertFalse($connection->getPdo()->inTransaction());
    }

    #[DataProvider('cancellations')]
    public function testLostConnectionRollbackCleanupPreservesCancellation(Throwable $cancellation): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException(
            new PDOException('server has gone away')
        );
        $connection = $this->getMockConnection([], $pdo);
        $manager = Double::for(DatabaseTransactionsManager::class)->strict();
        $manager->expects('begin')->with('test', 1);
        $manager->expects('rollback')->with('test', 0)->throws($cancellation);
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();

        try {
            $connection->rollBack();
            $this->fail('Expected lost rollback cleanup cancellation to be thrown.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
    }

    public function testPretendOnlyLogsQueries(): void
    {
        $connection = $this->getMockConnection();
        $grammar = Double::for(Grammar::class)->strict();
        $grammar->allows('substituteBindingsIntoRawSql')->resolves(fn ($query) => $query);
        $connection->setQueryGrammar($grammar);
        $queries = $connection->pretend(function ($connection) {
            $connection->select('foo bar', ['baz']);
        });
        $this->assertSame('foo bar', $queries[0]['query']);
        $this->assertEquals(['baz'], $queries[0]['bindings']);
    }

    public function testPretendPreparesBindingsBeforeRenderingSql(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $date = new DateTime('2000-01-01 00:00:00');
        $bindings = [$date, true, null];

        $queries = $connection->pretend(function (Connection $connection) use ($bindings): void {
            $connection->select('select ?, ?, ?', $bindings);
        });

        $this->assertSame("select '2000-01-01 00:00:00', 1, null", $queries[0]['query']);
        $this->assertSame($bindings, $queries[0]['bindings']);
    }

    public function testPretendRestoresThePreviousQueryLoggingState(): void
    {
        $connection = $this->getMockConnection();
        $connection->disableQueryLog();

        $connection->pretend(static function (): void {
        });

        $this->assertFalse($connection->logging());

        $connection->enableQueryLog();
        $connection->pretend(static function (): void {
        });

        $this->assertTrue($connection->logging());
    }

    public function testPretendRestoresQueryLoggingWhenTheCallbackFails(): void
    {
        $connection = $this->getMockConnection();
        $connection->disableQueryLog();
        $failure = new RuntimeException('pretend failure');

        try {
            $connection->pretend(static function () use ($failure): never {
                throw $failure;
            });
            $this->fail('Expected the pretend callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse($connection->logging());
        $this->assertFalse($connection->pretending());
    }

    public function testOlapRunsCallbackUsingOlapWorkloadOnVitess(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['getAttribute'])->getMock();
        $pdo->expects($this->once())->method('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->willReturn('8.0.34-PlanetScale');

        $queries = (new MySqlConnection($pdo))->pretend(function ($connection) {
            $connection->olap(fn ($connection) => $connection->select('foo bar'));
        });

        $this->assertSame([
            "set workload = 'olap'",
            'foo bar',
            "set workload = 'oltp'",
        ], array_column($queries, 'query'));
    }

    public function testOlapSetsWorkloadOnReadAndWriteConnections(): void
    {
        $writePdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['getAttribute', 'exec'])->getMock();
        $writePdo->expects($this->once())->method('getAttribute')->willReturn('8.0.34-PlanetScale');
        $writePdo->expects($this->exactly(2))->method('exec');

        $readPdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['exec'])->getMock();
        $readPdo->expects($this->exactly(2))->method('exec');

        $connection = (new MySqlConnection($writePdo, config: ['sticky' => true]))->setReadPdo($readPdo);
        $connection->recordsHaveBeenModified();

        $this->assertSame('foo', $connection->olap(function () use ($connection): string {
            $this->assertTrue($connection->hasPinnedSession());

            return 'foo';
        }));
    }

    public function testOlapLeavesOtherMySqlServersUnchanged(): void
    {
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34');
        $pdo->expects('exec')->never();
        $connection = new MySqlConnection($pdo);

        $this->assertSame($connection, $connection->olap(static fn ($connection) => $connection));
    }

    public function testNestedOlapScopesRestoreTheWorkloadOnlyAfterTheOuterCallback(): void
    {
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34-vitess');
        $connection = new MySqlConnection($pdo);

        $queries = $connection->pretend(function () use ($connection): void {
            $connection->olap(function () use ($connection): void {
                $connection->olap(fn () => $connection->select('inner query'));
                $connection->select('outer query');
            });
        });

        $this->assertSame([
            "set workload = 'olap'",
            'inner query',
            'outer query',
            "set workload = 'oltp'",
        ], array_column($queries, 'query'));
    }

    public function testOlapReappliesTheWorkloadBeforeRetryingALostConnection(): void
    {
        $original = Double::for(PDO::class)->strict();
        $original->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34-vitess');
        $original->expects('exec')->with("set workload = 'olap'")->returns(0);
        $original->expects('prepare')->with('select total')->throws(new PDOException('server has gone away'));
        $replacement = Double::for(PDO::class)->strict();
        $replacement->expects('exec')->with("set workload = 'olap'")->returns(0)->ordered();
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->expects('setFetchMode')->with(PDO::FETCH_OBJ)->returns(true);
        $statement->expects('execute')->returns(true);
        $statement->expects('fetchAll')->returns([42]);
        $replacement->expects('prepare')->with('select total')->returns($statement)->ordered();
        $replacement->expects('exec')->with("set workload = 'oltp'")->returns(0)->ordered();
        $connection = new MySqlConnection($original);
        $reconnects = 0;
        $connection->setReconnector(static function (MySqlConnection $connection) use ($replacement, &$reconnects): void {
            ++$reconnects;
            $connection->setPdo($replacement);
        });

        $this->assertSame([42], $connection->olap(fn () => $connection->select('select total')));
        $this->assertSame(1, $reconnects);
    }

    #[TestWith([false], 'raw writer')]
    #[TestWith([true], 'read query')]
    public function testOlapRecoversItsWorkloadAndEndpointAfterAFailedReconnect(bool $read): void
    {
        $calls = [];
        $original = Double::for(PDO::class)->strict();
        $original->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34-vitess');
        $original->expects('exec')->with("set workload = 'olap'")->returns(0);
        $originalRead = Double::for(PDO::class)->strict();
        $originalRead->expects('exec')->with("set workload = 'olap'")->returns(0);
        $replacement = Double::for(PDO::class)->strict();
        $replacement->expects('exec')->with("set workload = 'olap'")->resolves(function () use (&$calls): int {
            $calls[] = 'write:olap';

            return 0;
        });
        $replacementRead = Double::for(PDO::class)->strict();
        $replacementRead->expects('exec')->with("set workload = 'olap'")->resolves(function () use (&$calls): int {
            $calls[] = 'read:olap';

            return 0;
        });

        if ($read) {
            $statement = Double::for(PDOStatement::class)->strict();
            $statement->expects('setFetchMode')->with(PDO::FETCH_OBJ)->returns(true);
            $statement->expects('execute')->returns(true);
            $statement->expects('fetchAll')->returns([42]);
            $replacementRead->expects('prepare')->with('select total')->resolves(function () use (&$calls, $statement): PDOStatement {
                $calls[] = 'read:query';

                return $statement;
            });
            $replacement->expects('prepare')->never();
        }

        $replacement->expects('exec')->with("set workload = 'oltp'")->resolves(function () use (&$calls): int {
            $calls[] = 'write:oltp';

            return 0;
        });
        $replacementRead->expects('exec')->with("set workload = 'oltp'")->resolves(function () use (&$calls): int {
            $calls[] = 'read:oltp';

            return 0;
        });
        $connection = (new MySqlConnection($original))->setReadPdo($originalRead);
        $failure = new RuntimeException('Database unavailable.');
        $reconnects = 0;
        $connection->setReconnector(static function (MySqlConnection $connection) use ($replacement, $replacementRead, $failure, &$reconnects): void {
            $connection->setPdo(static fn (): PDO => $replacement)
                ->setReadPdo(static fn (): PDO => $replacementRead);

            if (++$reconnects === 1) {
                throw $failure;
            }
        });

        $connection->olap(function () use ($connection, $failure, $replacement, $read): void {
            try {
                $connection->reconnect();
                $this->fail('Expected the reconnect to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            if ($read) {
                $this->assertSame([42], $connection->select('select total'));
            } else {
                $this->assertSame($replacement, $connection->getPdo());
            }
        });

        $this->assertSame([
            'write:olap',
            'read:olap',
            ...($read ? ['read:query'] : []),
            'write:oltp',
            'read:oltp',
        ], $calls);
        $this->assertSame(2, $reconnects);
        $this->assertSame($replacementRead, $connection->getReadPdo());
    }

    public function testPartialOlapSetupPreventsReusingEitherSession(): void
    {
        $writePdo = Double::for(PDO::class)->strict();
        $writePdo->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34-vitess');
        $writePdo->expects('exec')->with("set workload = 'olap'")->returns(0);
        $readPdo = Double::for(PDO::class)->strict();
        $failure = new PDOException('Workload change refused.');
        $readPdo->expects('exec')->with("set workload = 'olap'")->throws($failure);
        $connection = (new MySqlConnection($writePdo))->setReadPdo($readPdo);

        try {
            $connection->olap(fn () => $this->fail('A partially configured callback must not run.'));
            $this->fail('Expected the workload change to fail.');
        } catch (QueryException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertFalse((new MySqlConnection($writePdo))->isReusable());
        $this->assertFalse((new MySqlConnection($readPdo))->isReusable());
    }

    public function testOlapRestorationFailurePreservesCancellationAndDiscardsTheSession(): void
    {
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('8.0.34-vitess');
        $pdo->expects('exec')->with("set workload = 'olap'")->returns(0);
        $connection = new MySqlConnection($pdo);
        $cancellation = new CanceledException('Analytics canceled.');
        $failure = new RuntimeException('Restore hook failed.');
        $connection->beforeExecuting(static function (string $query) use ($failure): void {
            if ($query === "set workload = 'oltp'") {
                throw $failure;
            }
        });

        try {
            $connection->olap(static fn (): never => throw $cancellation);
            $this->fail('Expected the restoration failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertTrue(Coroutine::causedByCancellation($exception));
        }

        $this->assertFalse($connection->isReusable());
    }

    public function testSchemaBuilderCanBeCreated(): void
    {
        $connection = $this->getMockConnection();
        $schema = $connection->getSchemaBuilder();
        $this->assertInstanceOf(Builder::class, $schema);
        $this->assertSame($connection, $schema->getConnection());
    }

    public function testGetRawQueryLog(): void
    {
        $mock = $this->getMockConnection(['getQueryLog']);
        $mock->expects($this->once())->method('getQueryLog')->willReturn([
            [
                'query' => 'select * from tbl where col = ?',
                'bindings' => [
                    0 => 'foo',
                ],
                'time' => 1.23,
            ],
        ]);

        $queryGrammar = $this->createMock(Grammar::class);
        $queryGrammar->expects($this->once())
            ->method('substituteBindingsIntoRawSql')
            ->with('select * from tbl where col = ?', ['foo'])
            ->willReturn("select * from tbl where col = 'foo'");
        $mock->setQueryGrammar($queryGrammar);

        $log = $mock->getRawQueryLog();

        $this->assertSame("select * from tbl where col = 'foo'", $log[0]['raw_query']);
        $this->assertSame(1.23, $log[0]['time']);
    }

    #[DataProvider('readWriteRoutingProvider')]
    public function testNeutralConnectionsResolveAndRecordReadWriteRouting(
        bool $read,
        bool $sticky,
        bool $modified,
        bool $forceWrite,
        bool $transaction,
        string $expected,
    ): void {
        $connection = new NeutralTransactionConnectionForTest(config: ['sticky' => $sticky]);
        $connection->setRecordModificationState($modified);
        $connection->useWriteConnectionWhenReading($forceWrite);

        if ($transaction) {
            $connection->beginTransaction();
        }

        try {
            $method = (new ReflectionClass(Connection::class))->getMethod('resolveReadWriteType');

            $this->assertSame($expected, $method->invoke($connection, $read));
            $this->assertSame($expected, $connection->latestReadWriteTypeForTest());
        } finally {
            if ($transaction) {
                $connection->rollBack();
            }
        }
    }

    /**
     * Provide the connection's read / write routing states.
     */
    public static function readWriteRoutingProvider(): array
    {
        return [
            'ordinary read' => [true, false, false, false, false, 'read'],
            'explicit write' => [false, false, false, false, false, 'write'],
            'sticky before modification' => [true, true, false, false, false, 'read'],
            'sticky after modification' => [true, true, true, false, false, 'write'],
            'non-sticky after modification' => [true, false, true, false, false, 'read'],
            'forced write' => [true, false, false, true, false, 'write'],
            'active transaction' => [true, false, false, false, true, 'write'],
        ];
    }

    public function testNeutralRoutingRetainsTheConfiguredRoleForDerivedConnectionDiagnostics(): void
    {
        $method = (new ReflectionClass(Connection::class))->getMethod('resolveReadWriteType');

        foreach (['read', 'write'] as $role) {
            $connection = new NeutralConnectionForTest(config: [Connection::READ_WRITE_TYPE_CONFIG_KEY => $role]);
            $connection->enableQueryLog();

            foreach ([true, false] as $read) {
                $this->assertSame($read ? 'read' : 'write', $method->invoke($connection, $read));
                $this->assertSame($role, $connection->latestReadWriteTypeForTest());

                $connection->logQuery('select 1', []);
            }

            $this->assertSame([$role, $role], array_column($connection->getQueryLog(), 'readWriteType'));
        }
    }

    public function testPoolResetClearsNeutralRoutingDecisions(): void
    {
        $connection = new NeutralConnectionForTest(config: ['sticky' => true]);
        $method = (new ReflectionClass(Connection::class))->getMethod('resolveReadWriteType');
        $connection->recordsHaveBeenModified();
        $connection->useWriteConnectionWhenReading();

        $this->assertSame('write', $method->invoke($connection));

        $connection->resetForPool();

        $this->assertNull($connection->latestReadWriteTypeForTest());
        $this->assertSame('read', $method->invoke($connection));
        $this->assertSame('read', $connection->latestReadWriteTypeForTest());
    }

    public function testPdoReadsUseTheWriteConnectionDuringATransaction(): void
    {
        $writePdo = new PDO('sqlite::memory:');
        $readPdo = new PDO('sqlite::memory:');
        $connection = new PdoConnection($writePdo);
        $connection->setReadPdo($readPdo);
        $connection->beginTransaction();

        try {
            $this->assertSame($writePdo, $connection->getReadPdo());
        } finally {
            $connection->rollBack();
        }

        $this->assertSame($readPdo, $connection->getReadPdo());
    }

    public function testPdoReadsHonorAndReleaseForcedWriteRouting(): void
    {
        [$connection, $writePdo, $readPdo] = $this->getReadWriteConnection(sticky: false);
        $connection->useWriteConnectionWhenReading();

        $this->assertSame($writePdo, $connection->getReadPdo());

        $connection->useWriteConnectionWhenReading(false);

        $this->assertSame($readPdo, $connection->getReadPdo());
    }

    public function testPdoReadsRecordWriteRoleWhenNoReadResourceIsConfigured(): void
    {
        $writePdo = new PDOStub;
        $connection = new PdoConnection($writePdo);
        $connection->enableQueryLog();

        $this->assertSame($writePdo, $connection->getReadPdo());

        $connection->logQuery('select 1', []);

        $this->assertSame('write', $connection->getQueryLog()[0]['readWriteType']);
    }

    public function testStickyReadConnectionsUseWritePdoAfterRecordsModified(): void
    {
        [$connection, $writePdo, $readPdo] = $this->getReadWriteConnection(sticky: true);

        $this->assertSame($readPdo, $connection->getReadPdo());

        $connection->recordsHaveBeenModified();

        $this->assertSame($writePdo, $connection->getReadPdo());
    }

    public function testNonStickyReadConnectionsKeepUsingReadPdoAfterRecordsModified(): void
    {
        [$connection, $writePdo, $readPdo] = $this->getReadWriteConnection(sticky: false);

        $this->assertSame($readPdo, $connection->getReadPdo());

        $connection->recordsHaveBeenModified();

        $actualReadPdo = $connection->getReadPdo();

        $this->assertSame($readPdo, $actualReadPdo);
        $this->assertNotSame($writePdo, $actualReadPdo);
    }

    public function testRecordModificationStateCanBeReplacedFluently(): void
    {
        $connection = $this->getMockConnection();

        $this->assertSame($connection, $connection->setRecordModificationState(true));
        $this->assertTrue($connection->hasModifiedRecords());

        $this->assertSame($connection, $connection->setRecordModificationState(false));
        $this->assertFalse($connection->hasModifiedRecords());
    }

    public function testResetForPoolClearsStickyReadRoutingState(): void
    {
        [$connection, $writePdo, $readPdo] = $this->getReadWriteConnection(sticky: true);

        $connection->recordsHaveBeenModified();
        $this->assertSame($writePdo, $connection->getReadPdo());

        $connection->resetForPool();

        $this->assertSame($readPdo, $connection->getReadPdo());
    }

    public function testForeignKeyConstraintSuppressionDepthIsConnectionOwned(): void
    {
        $connection = $this->getMockConnection();

        $this->assertTrue($connection->beginForeignKeyConstraintSuppression());
        $this->assertFalse($connection->beginForeignKeyConstraintSuppression());

        $connection->endForeignKeyConstraintSuppression();
        $connection->endForeignKeyConstraintSuppression();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('No foreign key constraint suppression scope is active.');

        $connection->endForeignKeyConstraintSuppression();
    }

    public function testQueryExceptionContainsReadConnectionDetailsWhenUsingReadPdo(): void
    {
        // Create write PDO mock that will NOT be used for this query
        $writePdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $writePdo->expects($this->never())->method('prepare');

        // Create read PDO mock that throws an exception
        $readPdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $readPdo->expects($this->once())
            ->method('prepare')
            ->willThrowException(new PDOException('Connection refused'));

        // Write configuration (passed to constructor)
        $writeConfig = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'host' => '192.168.1.10',
            'port' => '3306',
            'database' => 'write_db',
        ];

        // Create connection with write config
        $connection = new PdoConnection($writePdo, 'write_db', '', $writeConfig);
        $connection->useDefaultQueryGrammar();
        $connection->useDefaultPostProcessor();

        // Read configuration (different from write)
        $readConfig = [
            'host' => '192.168.1.20',
            'port' => '3307',
            'database' => 'read_db',
        ];

        // Set read PDO and its config
        $connection->setReadPdo($readPdo);
        $connection->setReadPdoConfig($readConfig);

        try {
            $connection->select('SELECT * FROM users', useReadPdo: true);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            // Verify the readWriteType is correctly set to 'read'
            $this->assertSame('read', $e->readWriteType);

            // Verify connection details show READ config, not write config
            $connectionDetails = $e->getConnectionDetails();
            $this->assertSame('192.168.1.20', $connectionDetails['host']);
            $this->assertSame('3307', $connectionDetails['port']);
            $this->assertSame('read_db', $connectionDetails['database']);
        }
    }

    public function testQueryExceptionContainsReadConnectionDetailsWhenReadPdoConnectionFails(): void
    {
        // Write PDO (won't be used)
        $writePdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $writePdo->expects($this->never())->method('prepare');

        // Write configuration
        $writeConfig = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'host' => '192.168.1.10',
            'port' => '3306',
            'database' => 'write_db',
        ];

        $connection = new PdoConnection($writePdo, 'write_db', '', $writeConfig);
        $connection->useDefaultQueryGrammar();
        $connection->useDefaultPostProcessor();

        // Read config (different host)
        $readConfig = [
            'host' => '192.168.1.20',
            'port' => '3307',
            'database' => 'read_db',
        ];

        // Simulate lazy PDO that fails during connection (e.g., SET NAMES fails)
        $connection->setReadPdo(function () {
            throw new PDOException('SQLSTATE[HY000] SET NAMES failed');
        });
        $connection->setReadPdoConfig($readConfig);

        try {
            $connection->select('SELECT * FROM users', useReadPdo: true);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            $this->assertSame('read', $e->readWriteType);

            // Verify connection details show READ config even for connection-time failures
            $connectionDetails = $e->getConnectionDetails();
            $this->assertSame('192.168.1.20', $connectionDetails['host']);
            $this->assertSame('3307', $connectionDetails['port']);
            $this->assertSame('read_db', $connectionDetails['database']);
        }
    }

    public function testQueryExceptionContainsDerivedReadConnectionDetails(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $pdo->expects($this->once())
            ->method('prepare')
            ->willThrowException(new PDOException('Connection refused'));

        $connection = new PdoConnection($pdo, 'read_db', '', [
            'driver' => 'mysql',
            'name' => 'mysql',
            'host' => '192.168.1.20',
            'port' => '3307',
            'database' => 'read_db',
            Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read',
        ]);
        $connection->useDefaultQueryGrammar();
        $connection->useDefaultPostProcessor();

        try {
            $connection->select('SELECT * FROM users', useReadPdo: true);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            $this->assertSame('read', $e->readWriteType);
            $this->assertSame('mysql::read', $e->getConnectionName());

            $connectionDetails = $e->getConnectionDetails();
            $this->assertSame('mysql::read', $connectionDetails['name']);
            $this->assertSame('192.168.1.20', $connectionDetails['host']);
            $this->assertSame('3307', $connectionDetails['port']);
            $this->assertSame('read_db', $connectionDetails['database']);
        }
    }

    public function testQueryExceptionContainsWriteConnectionDetailsWhenUsingWritePdo(): void
    {
        // Create write PDO mock that throws an exception
        $writePdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $writePdo->expects($this->once())
            ->method('prepare')
            ->willThrowException(new PDOException('Connection refused'));

        // Create read PDO mock that will NOT be used
        $readPdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare'])
            ->getMock();
        $readPdo->expects($this->never())->method('prepare');

        // Write configuration (passed to constructor)
        $writeConfig = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'host' => '192.168.1.10',
            'port' => '3306',
            'database' => 'write_db',
        ];

        $connection = new PdoConnection($writePdo, 'write_db', '', $writeConfig);
        $connection->useDefaultQueryGrammar();
        $connection->useDefaultPostProcessor();

        // Read configuration (different from write)
        $readConfig = [
            'host' => '192.168.1.20',
            'port' => '3307',
            'database' => 'read_db',
        ];

        $connection->setReadPdo($readPdo);
        $connection->setReadPdoConfig($readConfig);

        try {
            $connection->select('SELECT * FROM users', useReadPdo: false);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            // Verify the readWriteType is correctly set to 'write'
            $this->assertSame('write', $e->readWriteType);

            // Verify connection details show WRITE config, not read config
            $connectionDetails = $e->getConnectionDetails();
            $this->assertSame('192.168.1.10', $connectionDetails['host']);
            $this->assertSame('3306', $connectionDetails['port']);
            $this->assertSame('write_db', $connectionDetails['database']);
        }
    }

    public function testQueryExceptionContainsWriteConnectionDetailsWhenWritePdoConnectionFails(): void
    {
        // Write configuration
        $writeConfig = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'host' => '192.168.1.10',
            'port' => '3306',
            'database' => 'write_db',
        ];

        // Simulate lazy write PDO that fails during connection (e.g., SET NAMES fails)
        $connection = new PdoConnection(function () {
            throw new PDOException('SQLSTATE[HY000] SET NAMES failed');
        }, 'write_db', '', $writeConfig);
        $connection->useDefaultQueryGrammar();
        $connection->useDefaultPostProcessor();

        // Read config (different host)
        $readConfig = [
            'host' => '192.168.1.20',
            'port' => '3307',
            'database' => 'read_db',
        ];

        $connection->setReadPdo(new PDOStub);
        $connection->setReadPdoConfig($readConfig);

        try {
            $connection->select('SELECT * FROM users', useReadPdo: false);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            $this->assertSame('write', $e->readWriteType);

            // Verify connection details show WRITE config even for connection-time failures
            $connectionDetails = $e->getConnectionDetails();
            $this->assertSame('192.168.1.10', $connectionDetails['host']);
            $this->assertSame('3306', $connectionDetails['port']);
            $this->assertSame('write_db', $connectionDetails['database']);
        }
    }

    // REMOVED: Direct PDO configuration, resolution, cleanup and exception details.
    // Configure that endpoint as a separate named connection instead.

    #[TestWith([null, null, null])]
    #[TestWith(['0', null, '0'])]
    #[TestWith(['pgsql', null, 'pgsql'])]
    #[TestWith(['pgsql', 'read', 'pgsql::read'])]
    #[TestWith(['pgsql', 'write', 'pgsql::write'])]
    public function testNameWithReadWriteTypeIncludesRequestedType(?string $name, ?string $role, ?string $expected): void
    {
        $connection = new PdoConnection(new PDOStub, 'database', '', ['name' => $name]);

        $this->assertSame($connection, $connection->setReadWriteType($role));
        $this->assertSame($expected, $connection->getNameWithReadWriteType());
        $this->assertSame($name, $connection->getName());
    }

    /**
     * Invoke a driver's streaming execution boundary.
     */
    protected function runStreamingQuery(Connection $connection, Closure $callback): Generator
    {
        return (new ReflectionClass(Connection::class))->getMethod('runStreaming')
            ->invoke($connection, 'select ?', [1], $callback);
    }

    protected function getSqliteTransactionConnection(): PdoConnection
    {
        return new PdoConnection(
            new PDO('sqlite::memory:'),
            ':memory:',
            '',
            ['name' => 'default', 'driver' => 'sqlite']
        );
    }

    /**
     * Create a read / write connection for sticky routing assertions.
     *
     * @return array{0: PdoConnection, 1: PDOStub, 2: PDOStub}
     */
    protected function getReadWriteConnection(bool $sticky): array
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;

        $connection = new PdoConnection($writePdo, 'test_db', '', [
            'name' => 'test',
            'driver' => 'mysql',
            'sticky' => $sticky,
        ]);
        $connection->setReadPdo($readPdo);

        return [$connection, $writePdo, $readPdo];
    }

    protected function getMockConnection($methods = [], $pdo = null)
    {
        $pdo = $pdo ?: new PDOStub;

        if ($methods === []) {
            $connection = new PdoConnection($pdo, 'test_db', '', ['name' => 'test', 'driver' => 'mysql']);
            $connection->setSchemaGrammar(Double::for(SchemaGrammar::class)->strict());
            $connection->enableQueryLog();

            return $connection;
        }

        $defaults = ['getDefaultQueryGrammar', 'getDefaultPostProcessor', 'getDefaultSchemaGrammar'];
        $connection = $this->getMockBuilder(PdoConnection::class)->onlyMethods(array_values(array_unique(array_merge($defaults, $methods))))->setConstructorArgs([$pdo, 'test_db', '', ['name' => 'test', 'driver' => 'mysql']])->getMock();
        $connection->method('getDefaultSchemaGrammar')->willReturn(Double::for(SchemaGrammar::class)->strict());
        $connection->enableQueryLog();

        return $connection;
    }
}

enum DatabaseTableName: int
{
    case Zero = 0;
}

class PDOStub extends PDO
{
    public function __construct()
    {
    }
}

class PDOExceptionStub extends PDOException
{
    /**
     * Overrides Exception::__construct, which casts $code to integer, so that we can create
     * an exception with a string $code consistent with the real PDOException behavior.
     *
     * @param null|string $message
     * @param null|string $code
     */
    public function __construct($message = null, $code = null)
    {
        $this->message = $message;
        $this->code = $code;
    }
}

class NeutralConnectionForTest extends Connection
{
    public bool $driverResourcesPresent = true;

    public int $disconnectCalls = 0;

    public int $forgetCalls = 0;

    public int $replaceCalls = 0;

    public string $driverGeneration = 'initial';

    /**
     * Set the latest read / write type for testing.
     */
    public function setLatestReadWriteTypeForTest(?string $type): void
    {
        $this->latestReadWriteTypeRetrieved = $type;
    }

    /**
     * Get the effective read / write type for testing.
     */
    public function latestReadWriteTypeForTest(): ?string
    {
        return $this->latestReadWriteTypeUsed();
    }

    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return [];
    }

    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from [];
    }

    public function statement(string $query, array $bindings = []): bool
    {
        return true;
    }

    public function affectingStatement(string $query, array $bindings = []): int
    {
        return 0;
    }

    public function unprepared(string $query): bool
    {
        return true;
    }

    public function ping(): bool
    {
        return true;
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function getServerVersion(): string
    {
        return '1.0';
    }

    protected function getDefaultDriverName(): string
    {
        return 'http';
    }

    /**
     * Identify this test driver's lost-session failure.
     */
    protected function causedByLostConnection(Throwable $e): bool
    {
        return $e instanceof RuntimeException && $e->getMessage() === 'server has gone away';
    }

    protected function escapeString(string $value): string
    {
        return "HTTP_STRING[{$value}]";
    }

    protected function hasDriverResources(): bool
    {
        return $this->driverResourcesPresent;
    }

    protected function disconnectDriverResources(): void
    {
        ++$this->disconnectCalls;
        $this->forgetDriverResources();
    }

    protected function forgetDriverResources(): void
    {
        ++$this->forgetCalls;
        $this->driverResourcesPresent = false;
    }

    protected function replaceDriverResources(Connection $fresh): void
    {
        ++$this->replaceCalls;

        /** @var self $fresh */
        $driverResourcesPresent = $fresh->driverResourcesPresent;
        $driverGeneration = $fresh->driverGeneration;
        $database = $fresh->database;
        $configuredDatabase = $fresh->configuredDatabase;
        $tablePrefix = $fresh->tablePrefix;
        $configuredTablePrefix = $fresh->configuredTablePrefix;
        $config = $fresh->config;
        $readConnectionConfig = $fresh->readConnectionConfig;

        try {
            $this->disconnectDriverResources();
        } finally {
            $this->driverResourcesPresent = $driverResourcesPresent;
            $this->driverGeneration = $driverGeneration;
            $this->database = $database;
            $this->configuredDatabase = $configuredDatabase;
            $this->tablePrefix = $tablePrefix;
            $this->configuredTablePrefix = $configuredTablePrefix;
            $this->config = $config;
            $this->readConnectionConfig = $readConnectionConfig;
            $this->latestReadWriteTypeRetrieved = null;
        }
    }
}

class NeutralTransactionConnectionForTest extends NeutralConnectionForTest
{
    public int $rollBackCalls = 0;

    public bool $physicalTransaction = false;

    /**
     * Identify this test driver's concurrency failure.
     */
    protected function causedByConcurrencyError(Throwable $e): bool
    {
        while ($e instanceof QueryException && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e instanceof RuntimeException && $e->getMessage() === 'Deadlock found when trying to get lock';
    }

    public function inTransaction(): bool
    {
        return $this->physicalTransaction;
    }

    protected function executeBeginTransactionStatement(): void
    {
        $this->physicalTransaction = true;
    }

    protected function createSavepoint(): void
    {
    }

    protected function performCommit(): void
    {
        $this->physicalTransaction = false;
    }

    protected function performRollBack(int $toLevel): void
    {
        ++$this->rollBackCalls;
        $this->physicalTransaction = $toLevel > 0;
    }
}
