<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabasePdoConnectionTest;

use Closure;
use ErrorException;
use Exception;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\DeadlockException;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\Events\StatementPrepared;
use Hypervel\Database\LostConnectionException;
use Hypervel\Database\MariaDbConnection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Grammars\Grammar as SchemaGrammar;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function array_map;
use function array_merge;
use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function error_reporting;
use function fclose;
use function iterator_to_array;
use function restore_error_handler;
use function set_error_handler;
use function str_starts_with;
use function trigger_error;

class DatabasePdoConnectionTest extends TestCase
{
    use VerifiesDoubles;

    public function testSelectProperlyCallsPDO(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $writePdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $writePdo->expects($this->never())->method('prepare');
        $statement = $this->getMockBuilder('PDOStatement')
            ->onlyMethods(['setFetchMode', 'execute', 'fetchAll', 'bindValue'])
            ->getMock();
        $statement->expects($this->once())->method('setFetchMode');
        $statement->expects($this->once())->method('bindValue')->with('foo', 'bar', 2);
        $statement->expects($this->once())->method('execute');
        $statement->expects($this->once())->method('fetchAll')->willReturn(['boom']);
        $pdo->expects($this->once())->method('prepare')->with('foo')->willReturn($statement);
        $mock = $this->getMockConnection(['prepareBindings'], $writePdo);
        $mock->setReadPdo($pdo);
        $mock->expects($this->once())->method('prepareBindings')->with($this->equalTo(['foo' => 'bar']))->willReturn(['foo' => 'bar']);
        $results = $mock->select('foo', ['foo' => 'bar']);
        $this->assertEquals(['boom'], $results);
        $log = $mock->getQueryLog();
        $this->assertSame('foo', $log[0]['query']);
        $this->assertEquals(['foo' => 'bar'], $log[0]['bindings']);
        $this->assertIsNumeric($log[0]['time']);
    }

    public function testSelectResultsetsReturnsMultipleRowset(): void
    {
        $configurator = new StatementPathSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $writePdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $writePdo->expects($this->never())->method('prepare');
        $statement = $this->getMockBuilder('PDOStatement')
            ->onlyMethods(['setFetchMode', 'execute', 'fetchAll', 'bindValue', 'nextRowset'])
            ->getMock();
        $statement->expects($this->once())->method('setFetchMode');
        $statement->expects($this->once())->method('bindValue')->with(1, 'foo', 2);
        $statement->expects($this->once())->method('execute');
        $statement->expects($this->atLeastOnce())->method('fetchAll')->with(PDO::FETCH_COLUMN, 1)->willReturn(['boom']);
        $statement->expects($this->atLeastOnce())->method('nextRowset')->willReturnCallback(function () {
            static $i = 1;

            return ++$i <= 2;
        });
        $pdo->expects($this->once())->method('prepare')->with('CALL a_procedure(?)')->willReturn($statement);
        $mock = $this->getMockConnection(['prepareBindings'], $writePdo);
        $mock->setReadPdo($pdo);
        $mock->expects($this->once())->method('prepareBindings')->with($this->equalTo(['foo']))->willReturn(['foo']);
        $results = $mock->selectResultsets('CALL a_procedure(?)', ['foo'], true, [PDO::FETCH_COLUMN, 1]);
        $this->assertEquals([['boom'], ['boom']], $results);
        $log = $mock->getQueryLog();
        $this->assertSame('CALL a_procedure(?)', $log[0]['query']);
        $this->assertEquals(['foo'], $log[0]['bindings']);
        $this->assertIsNumeric($log[0]['time']);
        $this->assertSame(1, $configurator->stateCalls);
        $this->assertSame(1, $configurator->applyCalls);
    }

    #[DataProvider('statementRunners')]
    public function testEveryOrdinaryConnectionStatementClosureSynchronizesItsPdo(string $class): void
    {
        $configurator = new StatementPathSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $connection = new $class(
            new PDO('sqlite::memory:'),
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );

        $operations = [
            static fn () => $connection->select('select 1'),
            static fn () => iterator_to_array($connection->cursor('select 1')),
            static fn () => $connection->statement('create table records (id integer primary key)'),
            static fn () => $connection->affectingStatement('insert into records (id) values (1)'),
            static fn () => $connection->unprepared('delete from records'),
        ];

        foreach ($operations as $index => $operation) {
            $configurator->desiredState = 'state-' . $index;
            $operation();
            $this->assertSame($index + 1, $configurator->applyCalls);
        }

        $this->assertSame(count($operations), $configurator->stateCalls);
    }

    #[DataProvider('statementRunners')]
    public function testPretendModeDoesNotResolveOrSynchronizePdo(string $class): void
    {
        $configurator = new StatementPathSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $resolutions = 0;
        $connection = new $class(
            static function () use (&$resolutions): PDO {
                ++$resolutions;

                return new PDO('sqlite::memory:');
            },
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );

        $cursorRows = null;
        $queries = $connection->pretend(static function (Connection $connection) use (&$cursorRows): void {
            $connection->select('select 1');
            $cursorRows = iterator_to_array($connection->cursor('select cursor_value'));
            $connection->statement('create table records (id integer)');
            $connection->affectingStatement('delete from records');
            $connection->unprepared('delete from records');
        });

        $this->assertSame([], $cursorRows);
        $this->assertSame('select cursor_value', $queries[1]['query']);
        $this->assertSame(0, $resolutions);
        $this->assertSame(0, $configurator->stateCalls);
        $this->assertSame(0, $configurator->applyCalls);
    }

    public function testCursorPreservesFalseyValuesWithCustomFetchMode(): void
    {
        $connection = $this->getSqliteTransactionConnection();
        $connection->statement('create table records (id integer primary key, value text null)');
        $connection->insert("insert into records (id, value) values (1, null), (2, ''), (3, '0'), (4, 'later')");

        $this->assertSame(
            [null, '', '0', 'later'],
            iterator_to_array($connection->cursor(
                'select id, value from records order by id',
                fetchUsing: [PDO::FETCH_COLUMN, 1]
            ))
        );
    }

    public function testCursorPreservesModeOnlyFetchDefaults(): void
    {
        $connection = $this->getSqliteTransactionConnection();

        $this->assertSame(
            ['first', 'second'],
            iterator_to_array($connection->cursor(
                "select 'first' as value union all select 'second'",
                fetchUsing: [PDO::FETCH_COLUMN]
            ))
        );

        $classRows = iterator_to_array($connection->cursor(
            "select 'class' as value",
            fetchUsing: [PDO::FETCH_CLASS]
        ));
        $this->assertInstanceOf(stdClass::class, $classRows[0]);
        $this->assertSame('class', $classRows[0]->value);

        $this->assertSame(
            [1, 2],
            iterator_to_array($connection->cursor(
                'select 1 as value union all select 2',
                fetchUsing: [PDO::FETCH_GROUP | PDO::FETCH_COLUMN]
            ))
        );

        $classTypeRows = iterator_to_array($connection->cursor(
            "select 'stdClass' as class_name, 'typed' as value",
            fetchUsing: [PDO::FETCH_CLASS | PDO::FETCH_CLASSTYPE]
        ));
        $this->assertInstanceOf(stdClass::class, $classTypeRows[0]);
        $this->assertSame('typed', $classTypeRows[0]->value);
    }

    public function testMySqlInsertUsesOneSynchronizedPdoForExecutionAndInsertId(): void
    {
        $configurator = new StatementPathSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare', 'lastInsertId'])
            ->getMock();
        $statement = $this->getMockBuilder(PDOStatement::class)
            ->onlyMethods(['execute'])
            ->getMock();
        $pdo->expects($this->once())->method('prepare')->with('insert into records values ()')->willReturn($statement);
        $pdo->expects($this->once())->method('lastInsertId')->with(null)->willReturn('42');
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $connection = new MySqlConnection(
            $pdo,
            'test_database',
            '',
            ['name' => 'test', 'driver' => 'mysql']
        );

        $this->assertTrue($connection->insert('insert into records values ()'));
        $this->assertSame('42', $connection->getLastInsertId());
        $this->assertSame(1, $configurator->stateCalls);
        $this->assertSame(1, $configurator->applyCalls);
    }

    public function testPdoLastInsertIdFailureThrowsARuntimeException(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['lastInsertId'])
            ->getMock();
        $pdo->expects($this->once())
            ->method('lastInsertId')
            ->with('records_id_seq')
            ->willReturn(false);
        $connection = $this->getMockConnection([], $pdo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The database driver could not retrieve the last insert ID.');

        $connection->getLastInsertId('records_id_seq');
    }

    public function testMySqlInsertWrapsLastInsertIdFailureAsAQueryException(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['prepare', 'lastInsertId'])
            ->getMock();
        $statement = $this->getMockBuilder(PDOStatement::class)
            ->onlyMethods(['execute'])
            ->getMock();
        $pdo->expects($this->once())->method('prepare')->with('insert into records values ()')->willReturn($statement);
        $pdo->expects($this->once())->method('lastInsertId')->with(null)->willReturn(false);
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $connection = new MySqlConnection(
            $pdo,
            'test_database',
            '',
            ['name' => 'test', 'driver' => 'mysql']
        );

        try {
            $connection->insert('insert into records values ()');
            $this->fail('Expected last insert ID retrieval to fail.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertSame(
                'The database driver could not retrieve the last insert ID.',
                $exception->getPrevious()->getMessage(),
            );
        }
    }

    public function testMySqlLastInsertIdRequiresACapturedInsert(): void
    {
        $connection = new MySqlConnection(
            new PDOStub,
            'test_database',
            '',
            ['name' => 'test', 'driver' => 'mysql']
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('No last insert ID has been captured for this connection.');

        $connection->getLastInsertId();
    }

    public function testMySqlCapturedInsertIdIsClearedWheneverItsGenerationOrPoolStateChanges(): void
    {
        $resets = [
            'set PDO' => static function (MySqlConnection $connection): void {
                $connection->setPdo(new PDO('sqlite::memory:'));
            },
            'disconnect' => static function (MySqlConnection $connection): void {
                $connection->disconnect();
            },
            'refresh' => static function (MySqlConnection $connection): void {
                $connection->refreshFrom(new MySqlConnection(
                    new PDO('sqlite::memory:'),
                    'test_database',
                    '',
                    ['name' => 'test', 'driver' => 'mysql']
                ));
            },
            'pool reset' => static function (MySqlConnection $connection): void {
                $connection->resetForPool();
            },
        ];

        foreach ($resets as $reset => $operation) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->exec('create table records (id integer primary key autoincrement)');
            $connection = new MySqlConnection(
                $pdo,
                'test_database',
                '',
                ['name' => 'test', 'driver' => 'mysql']
            );
            $connection->insert('insert into records default values');
            $this->assertSame('1', $connection->getLastInsertId(), $reset);

            $operation($connection);

            $exception = null;

            try {
                $connection->getLastInsertId();
            } catch (RuntimeException $thrown) {
                $exception = $thrown;
            }

            $this->assertInstanceOf(RuntimeException::class, $exception, $reset);
            $this->assertSame(
                'No last insert ID has been captured for this connection.',
                $exception->getMessage(),
                $reset,
            );
        }
    }

    public function testStatementPreparedIsDispatchedFromThePdoPreparationPath(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $statement = $this->getMockBuilder(PDOStatement::class)
            ->onlyMethods(['setFetchMode', 'execute', 'fetchAll'])
            ->getMock();
        $pdo->expects($this->once())->method('prepare')->with('select 1')->willReturn($statement);
        $statement->expects($this->once())->method('setFetchMode')->with(PDO::FETCH_OBJ);
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $statement->expects($this->once())->method('fetchAll')->willReturn([]);
        $connection = $this->getMockConnection([], $pdo);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(StatementPrepared::class)->returns(true);
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(false);
        $events->expects('dispatch')
            ->with(Argument::satisfies(static fn (StatementPrepared $event): bool => $event->connection === $connection
                && $event->statement === $statement));
        $connection->setEventDispatcher($events);

        $this->assertSame([], $connection->select('select 1', useReadPdo: false));
    }

    public function testStatementPreparedDoesNotEnterEventSeamWithoutListeners(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $statement = $this->getMockBuilder(PDOStatement::class)
            ->onlyMethods(['setFetchMode', 'execute', 'fetchAll'])
            ->getMock();
        $pdo->expects($this->once())->method('prepare')->with('select 1')->willReturn($statement);
        $statement->expects($this->once())->method('setFetchMode')->with(PDO::FETCH_OBJ);
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $statement->expects($this->once())->method('fetchAll')->willReturn([]);

        $connection = new class($pdo, 'test_db', '', ['name' => 'test', 'driver' => 'mysql']) extends PdoConnection {
            public int $eventCalls = 0;

            protected function event(object $event): void
            {
                ++$this->eventCalls;

                parent::event($event);
            }
        };
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(StatementPrepared::class)->returns(false);
        $events->expects('hasListeners')->with(QueryExecuted::class)->returns(false);
        $events->expects('dispatch')->never();
        $connection->setEventDispatcher($events);

        $this->assertSame([], $connection->select('select 1', useReadPdo: false));
        $this->assertSame(0, $connection->eventCalls);
    }

    public function testStatementListenerWarningsDoNotReconnectTheDatabase(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo);
        $failure = new ErrorException('fopen(missing): Failed to open stream: No such file or directory', 0, E_WARNING);
        $connection->setReconnector(static fn (): never => throw new LogicException('Unexpected reconnect.'));
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->with(StatementPrepared::class)->returns(true);
        $events->expects('dispatch')->with(Argument::type(StatementPrepared::class))->throws($failure);
        $events->allows('hasListeners')->returns(false);
        $connection->setEventDispatcher($events);

        try {
            $connection->select('select 1');
            $this->fail('Expected the listener warning.');
        } catch (QueryException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->assertSame($pdo, $connection->getPdo());
    }

    public function testEscapingAndServerIntrospectionUseSynchronizedPdoHandOuts(): void
    {
        $configurator = new StatementPathSessionConfigurator;
        PdoConnection::configureSessionUsing($configurator);
        $connection = new PdoConnection(
            new PDO('sqlite::memory:'),
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );

        $this->assertSame("'value'", $connection->escape('value'));
        $this->assertNotSame('', $connection->getServerVersion());
        $this->assertSame(2, $configurator->stateCalls);
        $this->assertSame(1, $configurator->applyCalls);
    }

    #[DataProvider('databaseCapabilityProvider')]
    public function testDatabaseCapabilities(
        string $connectionClass,
        string $serverVersion,
        ?string $configuredVersion,
        bool $supportsSkipLocked,
        int $expectedMaxBindings,
    ): void {
        $pdo = new VersionedPDOStub($serverVersion);
        $config = ['name' => 'test'];

        if ($configuredVersion !== null) {
            $config['version'] = $configuredVersion;
        }

        /** @var class-string<PdoConnection> $connectionClass */
        $connection = new $connectionClass($pdo, 'test_db', '', $config);

        $this->assertSame($supportsSkipLocked, $connection->supportsSkipLocked());
        $this->assertSame($expectedMaxBindings, $connection->maxBindings());
    }

    public static function databaseCapabilityProvider(): array
    {
        return [
            'unknown PDO connection' => [PdoConnection::class, '1.0', null, false, 999],
            'MySQL before SKIP LOCKED' => [MySqlConnection::class, '8.0.0', null, false, 65_535],
            'MySQL with SKIP LOCKED' => [MySqlConnection::class, '8.0.1', null, true, 65_535],
            'MariaDB through MySQL' => [MySqlConnection::class, '5.5.5-10.11.0-MariaDB', null, true, 65_535],
            'MariaDB connection' => [MariaDbConnection::class, '10.11.0-MariaDB', null, true, 65_535],
            'configured MySQL override' => [MySqlConnection::class, '8.0.0', '8.0.1', true, 65_535],
            'configured MariaDB marker' => [MySqlConnection::class, '8.0.0', '5.5.5-10.11.0-MariaDB', true, 65_535],
            'Vitess before SKIP LOCKED' => [MySqlConnection::class, '8.0.0', '18.0.0-vitess', false, 65_535],
            'Vitess with SKIP LOCKED' => [MySqlConnection::class, '8.0.0', '19.0.0-vitess', true, 65_535],
            'PlanetScale with SKIP LOCKED' => [MySqlConnection::class, '8.0.0', '19.0.0-PlanetScale', true, 65_535],
            'PostgreSQL before SKIP LOCKED' => [PostgresConnection::class, '9.4', null, false, 65_535],
            'PostgreSQL with SKIP LOCKED' => [PostgresConnection::class, '9.5', null, true, 65_535],
            'configured PostgreSQL override' => [PostgresConnection::class, '9.4', '9.5', true, 65_535],
            'SQLite' => [SQLiteConnection::class, '', null, false, 32_766],
        ];
    }

    public function testDatabaseCapabilitiesAreCachedUntilThePdoIsReplaced(): void
    {
        $connection = new class(new PDOStub, 'test_db') extends PdoConnection {
            public int $lockResolutionCount = 0;

            public int $bindingResolutionCount = 0;

            protected function resolveSupportsSkipLocked(): bool
            {
                return ++$this->lockResolutionCount > 1;
            }

            protected function resolveMaxBindings(): int
            {
                return ++$this->bindingResolutionCount === 1 ? 999 : 65_535;
            }
        };

        $this->assertFalse($connection->supportsSkipLocked());
        $this->assertFalse($connection->supportsSkipLocked());
        $this->assertSame(999, $connection->maxBindings());
        $this->assertSame(999, $connection->maxBindings());
        $this->assertSame(1, $connection->lockResolutionCount);
        $this->assertSame(1, $connection->bindingResolutionCount);

        $connection->setPdo(new PDOStub);

        $this->assertTrue($connection->supportsSkipLocked());
        $this->assertSame(65_535, $connection->maxBindings());
        $this->assertSame(2, $connection->lockResolutionCount);
        $this->assertSame(2, $connection->bindingResolutionCount);

        $connection->detachPdoResources(fn () => new PDOStub, null);

        $this->assertTrue($connection->supportsSkipLocked());
        $this->assertSame(65_535, $connection->maxBindings());
        $this->assertSame(3, $connection->lockResolutionCount);
        $this->assertSame(3, $connection->bindingResolutionCount);
    }

    public function testEscapingUsesThePdoThatExecutedTheLastWrite(): void
    {
        $writePdo = new EscapingPdoStub('write');
        $readResolutions = 0;
        $connection = new PdoConnection(
            $writePdo,
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );
        $connection->setReadPdo(static function () use (&$readResolutions): PDO {
            ++$readResolutions;

            return new EscapingPdoStub('read');
        });

        $connection->unprepared('create table records (id integer)');

        $this->assertSame("'write:value'", $connection->escape('value'));
        $this->assertSame(0, $readResolutions);
    }

    public function testEscapingUsesThePdoThatExecutedTheLastRead(): void
    {
        $writeResolutions = 0;
        $connection = new PdoConnection(
            static function () use (&$writeResolutions): PDO {
                ++$writeResolutions;

                return new EscapingPdoStub('write');
            },
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );
        $connection->setReadPdo(new EscapingPdoStub('read'));

        $connection->select('select 1');

        $this->assertSame("'read:value'", $connection->escape('value'));
        $this->assertSame(0, $writeResolutions);
    }

    public function testEscapingUsesTheWritePdoAfterAWriteForcedRead(): void
    {
        $writePdo = new EscapingPdoStub('write');
        $readResolutions = 0;
        $connection = new PdoConnection(
            $writePdo,
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );
        $connection->setReadPdo(static function () use (&$readResolutions): PDO {
            ++$readResolutions;

            return new EscapingPdoStub('read');
        });

        $connection->selectFromWriteConnection('select 1');

        $this->assertSame("'write:value'", $connection->escape('value'));
        $this->assertSame(0, $readResolutions);
    }

    public function testEscapingUsesTheWritePdoAfterAStickyRead(): void
    {
        $writePdo = new EscapingPdoStub('write');
        $readResolutions = 0;
        $connection = new PdoConnection(
            $writePdo,
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite', 'sticky' => true]
        );
        $connection->setReadPdo(static function () use (&$readResolutions): PDO {
            ++$readResolutions;

            return new EscapingPdoStub('read');
        });
        $connection->recordsHaveBeenModified();

        $connection->select('select 1');

        $this->assertSame("'write:value'", $connection->escape('value'));
        $this->assertSame(0, $readResolutions);
    }

    public function testEscapingUsesTheConfiguredWriteRoleWithoutResolvingTheReadPdo(): void
    {
        $readResolutions = 0;
        $connection = new PdoConnection(
            new EscapingPdoStub('write'),
            ':memory:',
            '',
            [
                'name' => 'test',
                'driver' => 'sqlite',
                Connection::READ_WRITE_TYPE_CONFIG_KEY => 'write',
            ]
        );
        $connection->setReadPdo(static function () use (&$readResolutions): PDO {
            ++$readResolutions;

            return new EscapingPdoStub('read');
        });

        $this->assertSame("'write:value'", $connection->escape('value'));
        $this->assertSame(0, $readResolutions);
    }

    public function testEscapingDefaultsToTheReadPdoWithoutAPriorRole(): void
    {
        $writeResolutions = 0;
        $readResolutions = 0;
        $connection = new PdoConnection(
            static function () use (&$writeResolutions): PDO {
                ++$writeResolutions;

                return new EscapingPdoStub('write');
            },
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );
        $connection->setReadPdo(static function () use (&$readResolutions): PDO {
            ++$readResolutions;

            return new EscapingPdoStub('read');
        });

        $this->assertSame("'read:value'", $connection->escape('value'));
        $this->assertSame(0, $writeResolutions);
        $this->assertSame(1, $readResolutions);
    }

    public function testPoolResetClearsTheLastExecutionRoleBeforeEscaping(): void
    {
        $connection = new PdoConnection(
            new EscapingPdoStub('write'),
            ':memory:',
            '',
            ['name' => 'test', 'driver' => 'sqlite']
        );
        $connection->setReadPdo(new EscapingPdoStub('read'));
        $connection->unprepared('create table records (id integer)');

        $this->assertSame("'write:value'", $connection->escape('value'));

        $connection->resetForPool();

        $this->assertSame("'read:value'", $connection->escape('value'));
    }

    public function testBindValuesUsesExplicitBinaryTypeWithoutChangingExistingBindingTypes(): void
    {
        $resource = fopen('php://memory', 'r+');
        $statement = $this->getMockBuilder(PDOStatement::class)
            ->onlyMethods(['bindValue'])
            ->getMock();
        $boundValues = [];

        $statement->expects($this->exactly(5))
            ->method('bindValue')
            ->willReturnCallback(function (string|int $parameter, mixed $value, int $type) use (&$boundValues): bool {
                $boundValues[] = [$parameter, $value, $type];

                return true;
            });

        try {
            (new PdoConnection(new PDOStub))->bindValues($statement, [
                'binary' => new BinaryParameter("\x00\xFF"),
                'string' => 'value',
                'integer' => 42,
                'resource' => $resource,
                'null' => null,
            ]);

            $this->assertSame([
                ['binary', "\x00\xFF", PDO::PARAM_LOB],
                ['string', 'value', PDO::PARAM_STR],
                ['integer', 42, PDO::PARAM_INT],
                ['resource', $resource, PDO::PARAM_LOB],
                ['null', null, PDO::PARAM_STR],
            ], $boundValues);
        } finally {
            fclose($resource);
        }
    }

    #[TestWith([1.234567890123456, '1.234567890123456'])]
    #[TestWith([0.1 + 0.2, '0.30000000000000004'])]
    public function testFloatBindingsPreservePrecisionAndMatchRawSql(float $value, string $expected): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create table numeric_values (value text)');
        $connection->table('numeric_values')->insert(['value' => $value]);

        $this->assertSame($expected, $connection->table('numeric_values')->value('value'));
        $this->assertSame(
            'select * from "numeric_values" where "value" = ' . $expected,
            $connection->table('numeric_values')->where('value', $value)->toRawSql(),
        );
    }

    public function testStatementProperlyCallsPDO(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $statement = $this->getMockBuilder('PDOStatement')->onlyMethods(['execute', 'bindValue'])->getMock();
        $statement->expects($this->once())->method('bindValue')->with(1, 'bar', 2);
        $statement->expects($this->once())->method('execute')->willReturn(true);
        $pdo->expects($this->once())->method('prepare')->with($this->equalTo('foo'))->willReturn($statement);
        $mock = $this->getMockConnection(['prepareBindings'], $pdo);
        $mock->expects($this->once())->method('prepareBindings')->with($this->equalTo(['bar']))->willReturn(['bar']);
        $results = $mock->statement('foo', ['bar']);
        $this->assertTrue($results);
        $log = $mock->getQueryLog();
        $this->assertSame('foo', $log[0]['query']);
        $this->assertEquals(['bar'], $log[0]['bindings']);
        $this->assertIsNumeric($log[0]['time']);
    }

    public function testAffectingStatementProperlyCallsPDO(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['prepare'])->getMock();
        $statement = $this->getMockBuilder('PDOStatement')->onlyMethods(['execute', 'rowCount', 'bindValue'])->getMock();
        $statement->expects($this->once())->method('bindValue')->with('foo', 'bar', 2);
        $statement->expects($this->once())->method('execute');
        $statement->expects($this->once())->method('rowCount')->willReturn(42);
        $pdo->expects($this->once())->method('prepare')->with('foo')->willReturn($statement);
        $mock = $this->getMockConnection(['prepareBindings'], $pdo);
        $mock->expects($this->once())->method('prepareBindings')->with($this->equalTo(['foo' => 'bar']))->willReturn(['foo' => 'bar']);
        $results = $mock->update('foo', ['foo' => 'bar']);
        $this->assertSame(42, $results);
        $log = $mock->getQueryLog();
        $this->assertSame('foo', $log[0]['query']);
        $this->assertEquals(['foo' => 'bar'], $log[0]['bindings']);
        $this->assertIsNumeric($log[0]['time']);
    }

    #[DataProvider('statementRunners')]
    public function testEveryKindOfStatementRunsTheSameWithAndWithoutACallback(string $class): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('create table records (id integer primary key, value text)');
        $pdo->exec("insert into records (id, value) values (1, 'first'), (2, 'second')");
        $connection = new $class($pdo, ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);
        $connection->setEventDispatcher($events = $this->app->make('events'));
        $connection->enableQueryLog();
        $executed = [];
        $events->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$executed): void {
            $executed[] = [$event->sql, $event->bindings];
        });
        $pinned = [];
        $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$pinned): void {
            $pinned[] = [$query, $bindings, $connection->hasPinnedSession()];
        });

        $selected = $connection->select('select value from records where id = ?', [1]);
        $read = iterator_to_array($connection->cursor('select value from records where id > ? order by id', [0]));
        $inserted = $connection->statement('insert into records (id, value) values (?, ?)', [3, 'third']);
        $changed = $connection->affectingStatement('update records set value = ? where id > ?', ['changed', 1]);

        $this->assertEquals([(object) ['value' => 'first']], $selected);
        $this->assertEquals([(object) ['value' => 'first'], (object) ['value' => 'second']], $read);
        $this->assertTrue($inserted);
        $this->assertSame(2, $changed);
        $this->assertFalse($connection->hasPinnedSession());

        $statements = [
            ['select value from records where id = ?', [1]],
            ['select value from records where id > ? order by id', [0]],
            ['insert into records (id, value) values (?, ?)', [3, 'third']],
            ['update records set value = ? where id > ?', ['changed', 1]],
        ];
        $this->assertSame($statements, $executed);
        $this->assertSame(
            $statements,
            array_map(static fn (array $entry): array => [$entry['query'], $entry['bindings']], $connection->getQueryLog()),
        );
        $this->assertSame(
            array_map(static fn (array $statement): array => [...$statement, true], $statements),
            $pinned,
        );
    }

    #[DataProvider('statementRunners')]
    public function testAFailedStatementIsWrappedCountedAndReportedOnce(string $class): void
    {
        $failure = new PDOException('SQLSTATE[42S02]: Base table or view not found');
        $connection = new $class(new PdoThatFailsToPrepare([$failure]), ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);
        $connection->setEventDispatcher($events = $this->app->make('events'));
        $connection->enableQueryLog();
        $failed = [];
        $events->listen(QueryFailed::class, function (QueryFailed $event) use (&$failed): void {
            $failed[] = $event->exception;
        });
        $exception = null;

        try {
            $connection->select('select * from records where id = ?', [1]);
        } catch (QueryException $exception) {
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertSame($failure, $exception->getPrevious());
        $this->assertSame('select * from records where id = ?', $exception->getSql());
        $this->assertSame([1], $exception->getBindings());
        $this->assertSame([$exception], $failed);
        $this->assertSame(1, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
        $this->assertFalse($connection->hasPinnedSession());
    }

    #[DataProvider('statementRunners')]
    public function testALostConnectionIsRetriedOnceForEveryKindOfStatement(string $class): void
    {
        $pdo = new PdoThatFailsToPrepare([]);
        $pdo->exec('create table records (id integer primary key, value text)');
        $connection = new $class($pdo, ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);
        $connection->enableQueryLog();
        $reconnects = 0;
        $connection->setReconnector(function () use (&$reconnects): void {
            ++$reconnects;
        });

        $statements = [
            static fn (): array => $connection->select('select count(*) as total from records'),
            static fn (): array => iterator_to_array($connection->cursor('select count(*) as total from records')),
            static fn (): bool => $connection->statement("insert into records (id, value) values (1, 'first')"),
            static fn (): int => $connection->affectingStatement("update records set value = 'changed'"),
        ];
        $results = [];

        foreach ($statements as $statement) {
            $pdo->failures = [new PDOException('server has gone away')];
            $results[] = $statement();
        }

        $this->assertEquals([[(object) ['total' => 0]], [(object) ['total' => 0]], true, 1], $results);
        $this->assertSame(4, $reconnects);
        $this->assertSame(4, $connection->getErrorCount());
        $this->assertCount(4, $connection->getQueryLog());
    }

    #[DataProvider('statementRunners')]
    public function testACanceledStatementIsThrownAsItIs(string $class): void
    {
        $cancellation = new CanceledException('Operation canceled.');
        $connection = new $class(new PdoThatFailsToPrepare([$cancellation]), ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);
        $connection->setEventDispatcher($events = $this->app->make('events'));
        $connection->enableQueryLog();
        $connection->setReconnector(fn () => $this->fail('A canceled statement must not reconnect.'));
        $events->listen(QueryFailed::class, fn () => $this->fail('A canceled statement must not be reported as failed.'));
        $exception = null;

        try {
            $connection->select('select 1');
        } catch (CanceledException $exception) {
        }

        $this->assertSame($cancellation, $exception);
        $this->assertSame(0, $connection->getErrorCount());
        $this->assertSame([], $connection->getQueryLog());
    }

    /**
     * Supply a class that runs its statements without a callback, and one for each method that skips.
     */
    public static function statementRunners(): iterable
    {
        yield 'without a callback' => [PdoConnection::class];
        yield 'through its own run()' => [ConnectionWithOwnRun::class];
        yield 'through its own runQueryCallback()' => [ConnectionWithOwnRunQueryCallback::class];
    }

    #[TestWith([ConnectionWithOwnRun::class])]
    #[TestWith([ConnectionWithOwnRunQueryCallback::class])]
    public function testAConnectionClassWithItsOwnRunOrCallbackHasItCalledForEveryStatement(string $class): void
    {
        $connection = new $class(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);

        $connection->select('select 1');
        iterator_to_array($connection->cursor('select 1'));
        $connection->statement('create table records (id integer primary key)');
        $connection->affectingStatement('insert into records (id) values (1)');

        $this->assertSame(4, $connection->calls);
    }

    public function testReadsWithoutAReadHandleGoThroughGetPdo(): void
    {
        $connection = new class(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']) extends PdoConnection {
            public int $writeHandles = 0;

            public function getPdo(): PDO
            {
                ++$this->writeHandles;

                return parent::getPdo();
            }
        };

        $connection->select('select 1');

        $this->assertSame(1, $connection->writeHandles);
    }

    public function testSwapPDOWithOpenTransactionResetsTransactionLevel(): void
    {
        $pdo = $this->createMock(PDOStub::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $connection = $this->getMockConnection([], $pdo);
        $connection->beginTransaction();
        $connection->disconnect();
        $this->assertEquals(0, $connection->transactionLevel());
    }

    public function testOnLostConnectionPDOIsNotSwappedWithinATransaction(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageIs('server has gone away (Connection: test, Host: , Port: , Database: , SQL: foo)');

        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('beginTransaction')->returns(true);
        $statement = Double::for(PDOStatement::class)->strict();
        $pdo->expects('prepare')->returns($statement);
        $statement->expects('execute')->throws(new PDOException('server has gone away'));

        $connection = new PdoConnection($pdo, '', '', ['name' => 'test', 'driver' => 'mysql']);
        $connection->beginTransaction();
        $connection->statement('foo');
    }

    public function testStrictPinDiscardsTheFailedSessionAcrossNestedPins(): void
    {
        $failure = new PDOException('server has gone away');
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')->throws($failure);
        $connection = new SQLiteConnection($pdo);
        $connection->setReconnector(static fn (Connection $connection) => $connection->setPdo(new PDO('sqlite::memory:')));

        try {
            $connection->withPinnedSession(
                function () use ($connection, $failure): void {
                    try {
                        $connection->withPinnedSession(fn () => $connection->scalar('select 42'));
                        $this->fail('A read from a lost pinned session must fail.');
                    } catch (QueryException $exception) {
                        $this->assertSame($failure, $exception->getPrevious());
                    }

                    $this->assertNull($connection->getRawPdo());
                    $connection->scalar('select 42');
                },
                reconnect: false,
            );
            $this->fail('A second query in the same strict pin must not replace the lost session.');
        } catch (LostConnectionException) {
        }

        $this->assertSame(42, $connection->withPinnedSession(fn () => $connection->scalar('select 42'), reconnect: false));
    }

    public function testQueryExceptionEmbedsBindingsByDefault(): void
    {
        foreach ([[], ['mask_bindings_in_exception_messages' => null]] as $config) {
            $connection = new PdoConnection($this->getFailingPdo(), '', '', $config);

            try {
                $connection->statement('SELECT * FROM users WHERE email = ?', ['foo@example.com']);

                $this->fail('A QueryException was not thrown.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('SQL: SELECT * FROM users WHERE email = foo@example.com', $e->getMessage());
            }
        }
    }

    public function testQueryExceptionMasksBindingsWhenEnabledOnTheConnection(): void
    {
        foreach ([true, '1'] as $maskBindings) {
            $connection = new PdoConnection($this->getFailingPdo(), '', '', [
                'mask_bindings_in_exception_messages' => $maskBindings,
            ]);

            try {
                $connection->statement('SELECT * FROM users WHERE email = ?', ['foo@example.com']);

                $this->fail('A QueryException was not thrown.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('SQL: SELECT * FROM users WHERE email = ?', $e->getMessage());
                $this->assertStringNotContainsString('foo@example.com', $e->getMessage());
                $this->assertSame(['foo@example.com'], $e->getBindings());
            }
        }
    }

    /**
     * Create a PDO connection whose statement execution fails.
     */
    protected function getFailingPdo(): PDO
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->expects('bindValue')->returns(true);
        $statement->expects('execute')->throws(
            new PDOException('SQLSTATE[42S02]: Base table or view not found')
        );

        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')->returns($statement);

        return $pdo;
    }

    public function testOnLostConnectionPDOIsSwappedOutsideTransaction(): void
    {
        $pdo = Double::for(PDO::class)->strict();

        $statement = Double::for(PDOStatement::class)->strict();
        $executions = 0;
        $statement->expects('execute')->times(2)->resolves(function () use (&$executions): bool {
            if ($executions++ === 0) {
                throw new PDOException('server has gone away');
            }

            return true;
        });

        $pdo->expects('prepare')->times(2)->returns($statement);

        $connection = new PdoConnection($pdo, '', '', ['name' => 'test', 'driver' => 'mysql']);

        $called = false;

        $connection->setReconnector(function (Connection $connection) use (&$called): void {
            $called = true;
        });

        $this->assertTrue($connection->statement('foo'));

        $this->assertTrue($called);
    }

    public function testQueriesRunWhileReconnectingDoNotReconnectAgain(): void
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->expects('execute')->times(2)->throws(
            new PDOException('SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5432 failed: Connection refused')
        );

        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')->times(2)->returns($statement);

        $connection = new PdoConnection($pdo);

        $reconnects = 0;

        $connection->setReconnector(function (Connection $connection) use (&$reconnects): void {
            if (++$reconnects > 1) {
                $this->fail('The connection reconnected while it was already reconnecting.');
            }

            $connection->statement('bar');
        });

        try {
            $connection->statement('foo');

            $this->fail('A QueryException was not thrown.');
        } catch (QueryException) {
            $this->assertSame(1, $reconnects);
        }
    }

    public function testUsingWritePdoUsesWritePdoForReadsWithinCallback(): void
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;

        $connection = (new MySqlConnection($writePdo))->setReadPdo($readPdo);

        $this->assertSame($readPdo, $connection->getReadPdo());

        $this->assertSame('foo', $connection->usingWritePdo(function (MySqlConnection $connection) use ($writePdo): string {
            $this->assertSame($writePdo, $connection->getReadPdo());

            return 'foo';
        }));

        $this->assertSame($readPdo, $connection->getReadPdo());
    }

    public function testUsingWritePdoRestoresPreviousStateWhenCallbackThrows(): void
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;

        $connection = (new MySqlConnection($writePdo))->setReadPdo($readPdo);
        $failure = new Exception('Whoops!');

        try {
            $connection->usingWritePdo(static fn (): never => throw $failure);

            $this->fail('Exception was not thrown.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame('Whoops!', $exception->getMessage());
        }

        $this->assertSame($readPdo, $connection->getReadPdo());
    }

    public function testUsingWritePdoPreservesAnAlreadyEnabledWriteConnectionPreference(): void
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;

        $connection = (new MySqlConnection($writePdo))->setReadPdo($readPdo);
        $connection->useWriteConnectionWhenReading();

        $connection->usingWritePdo(fn () => null);

        $this->assertSame($writePdo, $connection->getReadPdo());
    }

    public function testWithoutAffectingStickiness(): void
    {
        $connection = new MySqlConnection(new PDOStub);

        $connection->withoutAffectingStickiness(fn (MySqlConnection $connection) => $connection->recordsHaveBeenModified());

        $this->assertFalse($connection->hasModifiedRecords());
    }

    public function testUsingReadPdoUsesReadPdoWhenSticky(): void
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;
        $connection = (new MySqlConnection($writePdo, config: ['sticky' => true]))->setReadPdo($readPdo);
        $connection->recordsHaveBeenModified();

        $this->assertSame($readPdo, $connection->usingReadPdo(fn ($connection) => $connection->getReadPdo()));
        $this->assertSame($writePdo, $connection->getReadPdo());
    }

    public function testUsingReadPdoKeepsNewWritesWhenTheCallbackThrows(): void
    {
        $writePdo = new PDOStub;
        $readPdo = new PDOStub;
        $connection = (new MySqlConnection($writePdo, config: ['sticky' => true]))->setReadPdo($readPdo);
        $failure = new RuntimeException;

        try {
            $connection->usingReadPdo(function ($connection) use ($writePdo, $failure): never {
                $connection->recordsHaveBeenModified();
                $this->assertSame($writePdo, $connection->getReadPdo());
                throw $failure;
            });
            $this->fail('Expected the callback exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($writePdo, $connection->getReadPdo());
    }

    public function testExplicitPhysicalCommitFailureLeavesTheTransactionCallerOwned(): void
    {
        $failure = new RuntimeException('commit failure');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException($failure);
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack');

        $connection = $this->getMockConnection([], $pdo);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();

        try {
            $connection->commit();
            $this->fail('Expected the physical commit to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $connection->transactionLevel());
        $this->assertCount(1, $manager->getPendingTransactions());
        $this->assertSame($pdo, $connection->getRawPdo());
        $this->assertFalse($connection->isReusable());

        $connection->rollBack();
    }

    public function testLostConnectionDuringCommitDiscardsPdoSoTheNextTransactionReconnects(): void
    {
        $failure = new PDOException('SQLSTATE[08006] [7] no connection to the server');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'commit', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('commit')->willThrowException($failure);
        $pdo->expects($this->never())->method('inTransaction');
        $pdo->expects($this->never())->method('rollBack');

        $freshPdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['beginTransaction', 'commit'])->getMock();
        $freshPdo->expects($this->once())->method('beginTransaction');
        $freshPdo->expects($this->once())->method('commit');

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReconnector(fn (PdoConnection $connection) => $connection->setPdo($freshPdo));
        $connection->setReadPdo(new PDOStub);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $rollbackCallbackCalled = false;

        try {
            $connection->transaction(function (Connection $connection) use (&$rollbackCallbackCalled): string {
                $connection->afterRollBack(function () use (&$rollbackCallbackCalled): void {
                    $rollbackCallbackCalled = true;
                });

                return 'first';
            });
            $this->fail('Expected the lost commit to fail.');
        } catch (PDOException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame('SQLSTATE[08006] [7] no connection to the server', $exception->getMessage());
        }

        $this->assertTrue($rollbackCallbackCalled);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());

        $this->assertSame('second', $connection->transaction(fn () => 'second'));
    }

    #[DataProvider('lostTransactionOperations')]
    public function testLostTransactionCleanupPreservesAConnectionOpenedByARollbackCallback(string $operation): void
    {
        $failure = new PDOException('server has gone away');
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('beginTransaction')->returns(true);
        $pdo->expects('prepare')->never();

        if ($operation === 'rollback') {
            $pdo->expects('inTransaction')->returns(true);
            $pdo->expects('rollBack')->throws($failure);
        } else {
            $pdo->expects('commit')->throws($failure);
        }

        $connection = $this->getMockConnection([], $pdo);
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $replacement = new PDO('sqlite::memory:');
        $reconnections = 0;
        $connection->setReconnector(static function (PdoConnection $connection) use ($replacement, &$reconnections): void {
            ++$reconnections;
            $connection->setPdo($replacement);
        });
        $result = null;
        $registerCallback = static function (Connection $connection) use (&$result): void {
            $connection->afterRollBack(static function () use ($connection, &$result): void {
                $result = $connection->selectOne('select 1 as value')->value;
            });
        };

        try {
            if ($operation === 'rollback') {
                $connection->beginTransaction();
                $registerCallback($connection);
                $connection->rollBack();
            } else {
                $connection->transaction($registerCallback);
            }

            $this->fail('Expected the lost transaction operation to fail.');
        } catch (PDOException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $result);
        $this->assertSame(1, $reconnections);
        $this->assertSame($replacement, $connection->getRawPdo());
        $this->assertSame(0, $connection->transactionLevel());
    }

    /**
     * Provide operations that terminally forget a lost transaction connection.
     */
    public static function lostTransactionOperations(): array
    {
        return [
            'explicit rollback' => ['rollback'],
            'managed commit' => ['commit'],
        ];
    }

    public function testFailedSavepointRollbackAbortsTheEnclosingTransaction(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo);
        $pdo->exec('create table records (value integer)');
        $connection->beginTransaction();
        $connection->table('records')->insert(['value' => 1]);
        $connection->beginTransaction();
        $pdo->exec('RELEASE SAVEPOINT trans2');

        try {
            $connection->rollBack(1);
            $this->fail('The missing savepoint must be reported.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('no such savepoint: trans2', $exception->getMessage());
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, $pdo->query('select count(*) from records')->fetchColumn());
    }

    public function testManagedTransactionRejectsACaughtSavepointRollbackFailure(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo);
        $connection->setTransactionManager(new DatabaseTransactionsManager);
        $pdo->exec('create table records (value integer)');
        $committed = false;
        $failure = null;

        try {
            $connection->transaction(function () use ($connection, $pdo, &$committed): void {
                $connection->table('records')->insert(['value' => 1]);
                $connection->afterCommit(static function () use (&$committed): void {
                    $committed = true;
                });
                $connection->beginTransaction();
                $pdo->exec('RELEASE SAVEPOINT trans2');

                try {
                    $connection->rollBack(1);
                } catch (PDOException $exception) {
                    $this->assertStringContainsString('no such savepoint: trans2', $exception->getMessage());
                }
            });
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertSame('The transaction ended before its callback completed.', $failure->getMessage());
        $this->assertFalse($committed);
        $this->assertSame(0, $pdo->query('select count(*) from records')->fetchColumn());
    }

    public function testManagedTransactionDoesNotRetryInsideUnfinishedCallbackWork(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $failure = new PDOException('database is locked');
        $attempts = 0;
        $caught = null;

        try {
            $connection->transaction(static function () use ($connection, $failure, &$attempts): void {
                $connection->beginTransaction();

                if (++$attempts === 1) {
                    throw $failure;
                }

                $connection->commit();
            }, 2);
        } catch (DeadlockException $exception) {
            $caught = $exception;
        } finally {
            $connection->rollBack(0);
        }

        $this->assertSame(1, $attempts);
        $this->assertInstanceOf(DeadlockException::class, $caught);
        $this->assertSame($failure, $caught->getPrevious());
    }

    #[TestWith(['commit'])]
    #[TestWith(['rollBack'])]
    public function testManagedTransactionRejectsManuallyEndingItsOwnTransaction(string $operation): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The transaction ended before its callback completed.');

        $connection->transaction(static function () use ($connection, $operation): void {
            $connection->{$operation}();
        });
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testFailedSavepointCleanupPreservesErrorAndCancellationPriority(bool $cancel, bool $callbackCancels): void
    {
        $failure = new PDOException('Savepoint rollback failed.');
        $cleanupFailure = $cancel
            ? new CanceledException('Disconnect canceled.')
            : new RuntimeException('Disconnect failed.');
        if ($callbackCancels) {
            $cleanupFailure = new RuntimeException('Rollback callback cleanup failed.', previous: $cleanupFailure);
        }
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'exec', 'inTransaction', 'rollBack'])->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->exactly(2))->method('exec')->willReturnCallback(static function (string $sql) use ($failure): int {
            if (str_starts_with($sql, 'ROLLBACK')) {
                throw $failure;
            }

            return 0;
        });
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException(
            $callbackCancels ? new RuntimeException('Physical rollback failed.') : $cleanupFailure
        );
        $connection = $this->getMockConnection([], $pdo);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $connection->beginTransaction();

        if ($callbackCancels) {
            $connection->afterRollBack(static fn (): never => throw $cleanupFailure);
        }

        try {
            $connection->rollBack(1);
            $this->fail('Rollback failure must propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($cancel ? $cleanupFailure : $failure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertNull($connection->getRawPdo());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
    }

    public function testNonLostPhysicalRollbackFailureKeepsActiveStateAndMarksTheSessionUnknown(): void
    {
        $failure = new RuntimeException('rollback failure');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException($failure);

        $connection = $this->getMockConnection([], $pdo);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();

        try {
            $connection->rollBack();
            $this->fail('Expected the physical rollback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $connection->transactionLevel());
        $this->assertCount(1, $manager->getPendingTransactions());
        $this->assertFalse($connection->isReusable());
        $this->assertSame($pdo, $connection->getRawPdo());
    }

    public function testLostPhysicalRollbackTerminallyDetachesTransactionState(): void
    {
        $failure = new PDOException('server has gone away');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException($failure);

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReadPdo(new PDOStub);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $rollbackCallbackCalled = false;
        $connection->afterRollBack(function () use (&$rollbackCallbackCalled): void {
            $rollbackCallbackCalled = true;
        });

        try {
            $connection->rollBack();
            $this->fail('Expected the lost rollback to fail.');
        } catch (PDOException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($rollbackCallbackCalled);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
    }

    #[DataProvider('disconnectFailures')]
    public function testDisconnectExhaustsCleanupAndPreservesThePhysicalFailure(bool $readCancels): void
    {
        $physicalFailure = new RuntimeException('physical rollback failure');
        $callbackFailure = new RuntimeException('rollback callback failure');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['beginTransaction', 'inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('beginTransaction');
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException($physicalFailure);

        $readPdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'rollBack'])->getMock();
        $readPdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $cancellation = new CanceledException('Read rollback canceled.');

        if ($readCancels) {
            $readPdo->expects($this->once())->method('rollBack')->willThrowException($cancellation);
        } else {
            $readPdo->expects($this->once())->method('rollBack')->willReturn(true);
        }

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReadPdo($readPdo);
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $rollbackCallbackCalled = false;
        $connection->afterRollBack(function () use (&$rollbackCallbackCalled, $callbackFailure): never {
            $rollbackCallbackCalled = true;

            throw $callbackFailure;
        });

        try {
            $connection->disconnect();
            $this->fail('Expected disconnect cleanup to fail.');
        } catch (Throwable $exception) {
            $this->assertSame($readCancels ? $cancellation : $physicalFailure, $exception);
        }

        $this->assertTrue($rollbackCallbackCalled);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());

        $connection->setPdo($pdo);

        $this->assertFalse($connection->isReusable());
    }

    /**
     * Provide failures while rolling back physical handles.
     */
    public static function disconnectFailures(): array
    {
        return [
            'write rollback fails' => [false],
            'read cancellation wins' => [true],
        ];
    }

    #[DataProvider('disconnectHandles')]
    public function testDisconnectCleansOpenHandlesWithoutResolvingLazyOnes(string $read): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)->onlyMethods(['inTransaction', 'rollBack'])->getMock();
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willReturn(true);
        $connection = new PdoConnection($pdo);
        $readPdo = null;

        if ($read === 'distinct') {
            $readPdo = new PDO('sqlite::memory:');
            $readPdo->beginTransaction();
            $connection->setReadPdo($readPdo);
        } elseif ($read === 'same') {
            $connection->setReadPdo($pdo);
        } else {
            $connection->setReadPdo(function (): never {
                $this->fail('Disconnect must not resolve a lazy read handle.');
            });
        }

        $connection->disconnect();

        if ($readPdo !== null) {
            $this->assertFalse($readPdo->inTransaction());
        }

        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
    }

    /**
     * Provide open, shared and unresolved read handles.
     */
    public static function disconnectHandles(): array
    {
        return [['distinct'], ['same'], ['lazy']];
    }

    public function testDisconnectTreatsLostPhysicalRollbackFailureAsAlreadyTerminal(): void
    {
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException(
            new PDOException('SQLSTATE[HY000]: General error: 7 no connection to the server')
        );

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReadPdo(new PDO('sqlite::memory:'));
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $manager->begin('test', 1);

        $connection->disconnect();

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
    }

    public function testDisconnectPreservesManagerFailureAfterLostPhysicalRollbackFailure(): void
    {
        $callbackFailure = new RuntimeException('rollback callback failure');
        $pdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['inTransaction', 'rollBack'])
            ->getMock();
        $pdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('rollBack')->willThrowException(
            new PDOException('SQLSTATE[HY000]: General error: 7 no connection to the server')
        );

        $connection = $this->getMockConnection([], $pdo);
        $connection->setReadPdo(new PDO('sqlite::memory:'));
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $manager->begin('test', 1);
        $manager->addCallbackForRollback(static function () use ($callbackFailure): never {
            throw $callbackFailure;
        });

        try {
            $connection->disconnect();
            $this->fail('Expected disconnect manager cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($callbackFailure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
    }

    public function testDisconnectReleasesEveryPdoWhenReleasingThemRaisesWarnings(): void
    {
        $connection = new PdoConnection(new PdoThatWarnsWhenReleased);
        $connection->setReadPdo(new PdoThatWarnsWhenReleased);

        $this->convertingWarningsToExceptions(fn () => $connection->disconnect());

        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
    }

    public function testLostConnectionIsRetriedWhenReleasingADeadReadPdoRaisesAWarning(): void
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $executions = 0;
        $statement->expects('execute')->times(2)->resolves(function () use (&$executions): bool {
            if ($executions++ === 0) {
                throw new PDOException('server has gone away');
            }

            return true;
        });

        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')->times(2)->returns($statement);
        $pdo->expects('inTransaction')->returns(false);

        $connection = new PdoConnection(fn () => $pdo);
        $connection->setReadPdo(new PdoThatWarnsWhenReleased);

        $connection->setReconnector(function (PdoConnection $connection) use ($pdo): void {
            $connection->disconnect();
            $connection->setPdo(fn () => $pdo);
        });

        $this->assertTrue($this->convertingWarningsToExceptions(fn () => $connection->statement('foo')));
        $this->assertNull($connection->getRawReadPdo());
    }

    public function testLostCommitReleasesWarningHandlesAndPreservesTheOriginalFailure(): void
    {
        $failure = new ErrorException('PDO::commit(): SSL: Broken pipe', 0, E_WARNING);
        $connection = new PdoConnection(new PdoThatWarnsWhenReleased($failure));
        $connection->setReadPdo(new PdoThatWarnsWhenReleased);

        try {
            $this->convertingWarningsToExceptions(fn () => $connection->transaction(static fn () => null));
            $this->fail('Expected the lost commit failure.');
        } catch (ErrorException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($connection->getRawPdo());
        $this->assertNull($connection->getRawReadPdo());
        $this->assertSame(0, $connection->transactionLevel());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedSessionConfigurationReleasesTheOldHandleDuringReplacement(bool $read): void
    {
        $failure = new RuntimeException('Session configuration failed.');
        PdoConnection::configureSessionUsing(new class($failure) implements SessionConfigurator {
            /**
             * Create a configurator that fails once.
             */
            public function __construct(private ?RuntimeException $failure)
            {
            }

            /**
             * Get the desired session state.
             */
            public function state(PdoConnection $connection): ?string
            {
                return 'configured';
            }

            /**
             * Apply the session state or throw the configured failure once.
             */
            public function apply(PDO $pdo, string $state, PdoConnection $connection): void
            {
                if ($this->failure !== null) {
                    $failure = $this->failure;
                    $this->failure = null;

                    throw $failure;
                }
            }
        });

        $connection = new PdoConnection($read ? new PDO('sqlite::memory:') : new PdoThatWarnsWhenReleased);

        if ($read) {
            $connection->setReadPdo(new PdoThatWarnsWhenReleased);
        }

        $getter = $read ? 'getReadPdo' : 'getPdo';
        $setter = $read ? 'setReadPdo' : 'setPdo';
        $replacement = new PDO('sqlite::memory:');
        $connection->setReconnector(static function (PdoConnection $connection) use ($setter, $replacement): void {
            $connection->{$setter}($replacement);
        });

        $this->convertingWarningsToExceptions(function () use ($connection, $getter, $replacement, $failure): void {
            try {
                $connection->{$getter}();
                $this->fail('Expected session configuration to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame($replacement, $connection->{$getter}());
        });
    }

    public function testRefreshTransfersOwnershipOfBothPhysicalHandles(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $fresh = new PdoConnection(new PDO('sqlite::memory:'));
        $fresh->setReadPdo(new PDO('sqlite::memory:'));
        $writePdo = WeakReference::create($fresh->getRawPdo());
        $readPdo = WeakReference::create($fresh->getRawReadPdo());

        $connection->refreshFrom($fresh);
        unset($fresh);

        $this->assertSame($writePdo->get(), $connection->getPdo());
        $this->assertSame($readPdo->get(), $connection->getReadPdo());

        $connection->disconnect();

        $this->assertNull($writePdo->get());
        $this->assertNull($readPdo->get());
    }

    public function testRefreshRetainsConfiguredBaselinesWhenPreparationFails(): void
    {
        $oldPdo = new PDOStub;
        $connection = new PdoConnection(
            $oldPdo,
            'old_database',
            'old_',
            ['name' => 'test', 'driver' => 'sqlite', 'endpoint' => 'old']
        );
        $connection->setDatabaseName('tenant_database');
        $connection->setTablePrefix('tenant_');
        $failure = new RuntimeException('read connection failed');
        $fresh = new PdoConnection(
            new PDO('sqlite::memory:'),
            'fresh_database',
            'fresh_',
            ['name' => 'test', 'driver' => 'sqlite', 'endpoint' => 'fresh']
        );
        $replacementPdo = WeakReference::create($fresh->getRawPdo());
        $fresh->setReadPdo(static fn (): never => throw $failure);

        try {
            $connection->refreshFrom($fresh);
            $this->fail('Expected replacement preparation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($oldPdo, $connection->getRawPdo());
        $this->assertNull($replacementPdo->get());
        $this->assertSame('old', $connection->getConfig('endpoint'));

        $connection->resetForPool();

        $this->assertSame('old_database', $connection->getDatabaseName());
        $this->assertSame('old_', $connection->getTablePrefix());
    }

    /**
     * Adopt the prepared generation when transaction-manager cleanup fails.
     */
    public function testRefreshAdoptsPreparedGenerationWhenManagerCleanupFails(): void
    {
        $oldPdo = new PDO('sqlite::memory:');
        $freshWritePdo = new PDOStub;
        $freshReadPdo = new PDOStub;
        $connection = new PdoConnection(
            $oldPdo,
            'old_database',
            'old_',
            ['name' => 'test', 'driver' => 'sqlite', 'endpoint' => 'old']
        );
        $connection->setReadWriteType('write');
        $manager = new DatabaseTransactionsManager;
        $connection->setTransactionManager($manager);
        $connection->beginTransaction();
        $cleanupFailure = new RuntimeException('rollback callback failure');
        $connection->afterRollBack(static fn () => throw $cleanupFailure);
        $fresh = new PdoConnection(
            $freshWritePdo,
            'fresh_database',
            'fresh_',
            ['name' => 'test', 'driver' => 'sqlite', 'endpoint' => 'fresh']
        );
        $fresh->setReadPdo($freshReadPdo);

        try {
            $connection->refreshFrom($fresh);
            $this->fail('Expected transaction-manager cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cleanupFailure, $exception);
        }

        $this->assertFalse($oldPdo->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
        $this->assertSame($freshWritePdo, $connection->getRawPdo());
        $this->assertSame($freshReadPdo, $connection->getRawReadPdo());
        $this->assertSame('fresh_database', $connection->getDatabaseName());
        $this->assertSame('fresh_', $connection->getTablePrefix());
        $this->assertSame('fresh', $connection->getConfig('endpoint'));
        $this->assertSame('test::write', $connection->getNameWithReadWriteType());
        $this->assertTrue($connection->isReusable());

        $connection->setDatabaseName('tenant_database');
        $connection->setTablePrefix('tenant_');
        $connection->resetForPool();

        $this->assertSame('fresh_database', $connection->getDatabaseName());
        $this->assertSame('fresh_', $connection->getTablePrefix());
    }

    /**
     * Keep a failed old rollback from poisoning the prepared generation.
     */
    public function testRefreshAdoptsCleanPreparedGenerationWhenPhysicalCleanupFails(): void
    {
        $cleanupFailure = new RuntimeException('physical rollback failure');
        $oldPdo = $this->getMockBuilder(PDOStub::class)
            ->onlyMethods(['inTransaction', 'rollBack'])
            ->getMock();
        $oldPdo->expects($this->once())->method('inTransaction')->willReturn(true);
        $oldPdo->expects($this->once())->method('rollBack')->willThrowException($cleanupFailure);
        $freshWritePdo = new PDOStub;
        $freshReadPdo = new PDOStub;
        $connection = new PdoConnection(
            $oldPdo,
            'old_database',
            'old_',
            ['name' => 'test', 'driver' => 'mysql', 'endpoint' => 'old']
        );
        $fresh = new PdoConnection(
            $freshWritePdo,
            'fresh_database',
            'fresh_',
            ['name' => 'test', 'driver' => 'mysql', 'endpoint' => 'fresh']
        );
        $fresh->setReadPdo($freshReadPdo);

        try {
            $connection->refreshFrom($fresh);
            $this->fail('Expected physical cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cleanupFailure, $exception);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($freshWritePdo, $connection->getRawPdo());
        $this->assertSame($freshReadPdo, $connection->getRawReadPdo());
        $this->assertSame('fresh_database', $connection->getDatabaseName());
        $this->assertSame('fresh_', $connection->getTablePrefix());
        $this->assertSame('fresh', $connection->getConfig('endpoint'));
        $this->assertFalse((new PdoConnection($oldPdo, 'test_database'))->isReusable());
        $this->assertTrue($connection->isReusable());

        $connection->setDatabaseName('tenant_database');
        $connection->setTablePrefix('tenant_');
        $connection->resetForPool();

        $this->assertSame('fresh_database', $connection->getDatabaseName());
        $this->assertSame('fresh_', $connection->getTablePrefix());
    }

    public function testResetForPoolMarksALeakedForeignKeySuppressionScopeUnknown(): void
    {
        $connection = $this->getMockConnection();

        $connection->beginForeignKeyConstraintSuppression();
        $connection->resetForPool();

        $this->assertFalse($connection->isReusable());
        $this->assertTrue($connection->beginForeignKeyConstraintSuppression());

        $connection->endForeignKeyConstraintSuppression();
    }

    public function testResetForPoolDoesNotResolveALazyConnectionForALeakedForeignKeySuppressionScope(): void
    {
        $resolutions = 0;
        $connection = new PdoConnection(
            static function () use (&$resolutions): PDO {
                ++$resolutions;

                return new PDOStub;
            },
            'test_db',
            '',
            ['name' => 'test', 'driver' => 'mysql']
        );

        $connection->beginForeignKeyConstraintSuppression();
        $connection->resetForPool();

        $this->assertSame(0, $resolutions);
        $this->assertTrue($connection->isReusable());
        $this->assertTrue($connection->beginForeignKeyConstraintSuppression());

        $connection->endForeignKeyConstraintSuppression();
    }

    /**
     * Convert unsuppressed warnings to exceptions during the callback.
     */
    protected function convertingWarningsToExceptions(callable $callback): mixed
    {
        $errorReporting = error_reporting(E_ALL);

        set_error_handler(static function (int $level, string $message, string $file, int $line): void {
            if (error_reporting() & $level) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }
        });

        try {
            return $callback();
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }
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

class PDOStub extends PDO
{
    public function __construct()
    {
    }
}

class PdoThatFailsToPrepare extends PDO
{
    /**
     * Create an in-memory database whose first statements fail, one for each given failure.
     *
     * @param list<Throwable> $failures
     */
    public function __construct(public array $failures)
    {
        parent::__construct('sqlite::memory:');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        return parent::prepare($query, $options);
    }
}

class ConnectionWithOwnRun extends PdoConnection
{
    public int $calls = 0;

    protected function run(string $query, array $bindings, Closure $callback): mixed
    {
        ++$this->calls;

        return parent::run($query, $bindings, $callback);
    }
}

class ConnectionWithOwnRunQueryCallback extends PdoConnection
{
    public int $calls = 0;

    protected function runQueryCallback(string $query, array $bindings, Closure $callback): mixed
    {
        ++$this->calls;

        return parent::runQueryCallback($query, $bindings, $callback);
    }
}

class PdoThatWarnsWhenReleased extends PDO
{
    /**
     * Open a real handle with an optional commit failure.
     */
    public function __construct(private ?Throwable $commitFailure = null)
    {
        parent::__construct('sqlite::memory:');
    }

    /**
     * Simulate a native warning while releasing a dead connection.
     */
    public function __destruct()
    {
        trigger_error('SSL: Broken pipe', E_USER_WARNING);
    }

    /**
     * Commit or raise the configured connection failure.
     */
    public function commit(): bool
    {
        if ($this->commitFailure !== null) {
            throw $this->commitFailure;
        }

        return parent::commit();
    }
}

class VersionedPDOStub extends PDOStub
{
    public function __construct(private readonly string $serverVersion)
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return $this->serverVersion;
    }
}

class EscapingPdoStub extends PDO
{
    public function __construct(protected string $role)
    {
        parent::__construct('sqlite::memory:');
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'{$this->role}:{$string}'";
    }
}

class StatementPathSessionConfigurator implements SessionConfigurator
{
    public string $desiredState = 'state';

    public int $stateCalls = 0;

    public int $applyCalls = 0;

    public function state(PdoConnection $connection): ?string
    {
        ++$this->stateCalls;

        return $this->desiredState;
    }

    public function apply(PDO $pdo, string $state, PdoConnection $connection): void
    {
        ++$this->applyCalls;
    }
}
