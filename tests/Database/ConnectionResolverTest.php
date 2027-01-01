<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\ConnectionScope;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\Pool\DatabasePool;
use Hypervel\Database\Pool\PooledConnection;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Engine\Coroutine;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_values;
use function Hypervel\Coroutine\co;
use function Hypervel\Coroutine\run;

/**
 * Regression tests for ConnectionResolver::setDefaultConnection() using
 * CoroutineContext. Mirrors the DatabaseManager tests since both
 * implementations share the same Context key and semantics.
 */
class ConnectionResolverTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    protected function tearDown(): void
    {
        CoroutineContext::forget(FrameworkCoroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY);
        Container::setInstance(null);

        parent::tearDown();
    }

    public function testSetDefaultConnectionWritesToCoroutineContext(): void
    {
        $resolver = $this->makeResolver('pgsql');

        $resolver->setDefaultConnection('reporting');

        $this->assertSame(
            'reporting',
            Container::getInstance()->make(ConnectionScope::class)->override(),
        );
    }

    public function testSetDefaultConnectionAcceptsEnum(): void
    {
        $resolver = $this->makeResolver('pgsql');

        $resolver->setDefaultConnection(ConnectionResolverTestName::Sqlite);
        $this->assertSame('sqlite', $resolver->getDefaultConnection());
    }

    public function testSetDefaultConnectionWithNullClearsContextOverride(): void
    {
        $resolver = $this->makeResolver('pgsql');

        $resolver->setDefaultConnection('reporting');

        $resolver->setDefaultConnection(null);

        $this->assertNull(
            CoroutineContext::get(FrameworkCoroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY),
        );
    }

    public function testGetDefaultConnectionFallsBackToConfigCapturedAtConstruction(): void
    {
        $resolver = $this->makeResolver('pgsql');

        // No override set — should fall back to the config-captured default
        $this->assertSame('pgsql', $resolver->getDefaultConnection());

        // Override, then clear — should fall back again
        $resolver->setDefaultConnection('reporting');
        $this->assertSame('reporting', $resolver->getDefaultConnection());

        $resolver->setDefaultConnection(null);
        $this->assertSame('pgsql', $resolver->getDefaultConnection());
    }

    public function testOverrideInOneCoroutineIsNotVisibleInSibling(): void
    {
        $resolver = $this->makeResolver('pgsql');

        $observations = [];

        run(function () use ($resolver, &$observations): void {
            Coroutine::create(function () use ($resolver, &$observations) {
                $resolver->setDefaultConnection('reporting');
                $observations['parent'] = $resolver->getDefaultConnection();

                Coroutine::create(function () use ($resolver, &$observations) {
                    $observations['sibling'] = $resolver->getDefaultConnection();
                });
            });
        });

        $this->assertSame('reporting', $observations['parent']);
        $this->assertSame(
            'pgsql',
            $observations['sibling'],
            'Sibling coroutine must see config-derived default, not the parent\'s override',
        );
    }

    public function testNestedOverrideRestoresExactPriorValue(): void
    {
        $resolver = $this->makeResolver('pgsql');

        $resolver->setDefaultConnection('outer');
        $this->assertSame('outer', $resolver->getDefaultConnection());

        Container::getInstance()->make(ConnectionScope::class)->using('inner', function () use ($resolver): void {
            $this->assertSame('inner', $resolver->getDefaultConnection());
        });

        $this->assertSame('outer', $resolver->getDefaultConnection());
    }

    public function testNonCoroutineConnectionIsRetainedUntilTerminalRelease(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $firstWrapper = Double::for(PooledConnection::class)->strict();
        $firstWrapper->allows('recordDateFormat');
        $firstWrapper->allows('usesSessionLeases')->returns(false);
        $secondWrapper = Double::for(PooledConnection::class)->strict();
        $secondWrapper->allows('recordDateFormat');
        $secondWrapper->allows('usesSessionLeases')->returns(false);
        $firstConnection = Double::for(Connection::class)->strict();
        $secondConnection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->times(2)->with('0')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($firstWrapper, $secondWrapper);
        $firstWrapper->expects('getConnection')->returns($firstConnection);
        $firstWrapper->expects('dispatchConnectionEstablishedEvent');
        $firstWrapper->expects('release');
        $secondWrapper->expects('getConnection')->returns($secondConnection);
        $secondWrapper->expects('dispatchConnectionEstablishedEvent');
        $secondWrapper->expects('release');

        $resolver = $this->makeResolver('0', $poolManager);

        $this->assertSame($firstConnection, $resolver->connection());
        $this->assertSame($firstConnection, $resolver->connection());

        $resolver->releaseConnections();

        $this->assertSame($secondConnection, $resolver->connection());

        $resolver->releaseConnections();
    }

    public function testACoroutineLeavesANonCoroutineConnectionInPlace(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $taskWrapper = Double::for(PooledConnection::class)->strict();
        $taskWrapper->allows('recordDateFormat');
        $taskWrapper->allows('usesSessionLeases')->returns(false);
        $coroutineWrapper = Double::for(PooledConnection::class)->strict();
        $coroutineWrapper->allows('recordDateFormat');
        $coroutineWrapper->allows('usesSessionLeases')->returns(false);
        $taskConnection = Double::for(Connection::class)->strict();
        $coroutineConnection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->times(2)->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($taskWrapper, $coroutineWrapper);
        $taskWrapper->expects('getConnection')->returns($taskConnection);
        $taskWrapper->expects('dispatchConnectionEstablishedEvent');
        $taskWrapper->expects('release');
        $coroutineWrapper->expects('getConnection')->returns($coroutineConnection);
        $coroutineWrapper->expects('dispatchConnectionEstablishedEvent');
        $coroutineWrapper->expects('release');

        $resolver = $this->makeResolver('mysql', $poolManager);

        $this->assertSame($taskConnection, $resolver->connection());

        run(function () use ($resolver, $coroutineConnection): void {
            $this->assertSame($coroutineConnection, $resolver->connection());
        });

        $this->assertSame($taskConnection, $resolver->connection());

        $resolver->releaseConnections();
    }

    public function testTerminalReleaseOwnsEveryRequestedConnectionRole(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $resolver = $this->makeResolver('mysql', $poolManager);

        foreach (['mysql' => null, 'mysql::read' => 'read', 'mysql::write' => 'write'] as $name => $role) {
            $pool = Double::for(DatabasePool::class)->strict();
            $wrapper = Double::for(PooledConnection::class)->strict();
            $wrapper->allows('recordDateFormat');
            $wrapper->allows('usesSessionLeases')->returns(false);
            $connection = Double::for(Connection::class)->strict();

            $poolManager->expects('pool')->with($name)->returns($pool);
            $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
            $pool->expects('borrow')->returns($wrapper);
            $wrapper->expects('getConnection')->returns($connection);
            $wrapper->expects('dispatchConnectionEstablishedEvent');
            $wrapper->expects('release');

            if ($role !== null) {
                $connection->expects('setReadWriteType')->with($role);
            }

            if ($name === 'mysql::write') {
                $connection->expects('useWriteConnectionExclusively');
            }

            $this->assertSame($connection, $resolver->connection($name));
        }

        $resolver->releaseConnections();
    }

    public function testBorrowedConnectionRetainsItsRequestedRole(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $resolver = $this->makeResolver('sqlite', $poolManager);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);

        $wrappers = [
            'sqlite::write' => Double::for(PooledConnection::class)->strict(),
            'sqlite' => Double::for(PooledConnection::class)->strict(),
        ];
        $pool->expects('borrow')->times(2)->returns(...array_values($wrappers));

        foreach ($wrappers as $name => $wrapper) {
            $connection = new PdoConnection(new PDO('sqlite::memory:'), config: ['name' => 'sqlite']);
            $wrapper->allows('recordDateFormat');
            $wrapper->allows('usesSessionLeases')->returns(false);
            $poolManager->expects('pool')->with($name)->returns($pool);
            $wrapper->expects('getConnection')->returns($connection);
            $wrapper->expects('dispatchConnectionEstablishedEvent');
            $wrapper->expects('release');

            $this->assertSame($connection, $resolver->connection($name));
            $this->assertSame($name, $connection->getNameWithReadWriteType());
        }

        $resolver->releaseConnections();
    }

    public function testSharedInMemorySqliteAliasesReuseOneConnectionOwner(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('recordDateFormat');
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->with('sqlite::read')->returns($pool);
        $poolManager->expects('pool')->with('sqlite::write')->returns($pool);
        $pool->expects('getSharedInMemorySqlitePdo')->times(2)->returns(Double::for(PDO::class)->strict());
        $pool->expects('getName')->times(2)->returns('sqlite');
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->returns($connection);
        $wrapper->expects('dispatchConnectionEstablishedEvent');
        $connection->expects('useWriteConnectionWhenReading');
        $wrapper->expects('release');

        $resolver = $this->makeResolver('sqlite', $poolManager);

        $this->assertSame($connection, $resolver->connection('sqlite::write'));
        $this->assertSame($connection, $resolver->connection('sqlite::read'));
        $this->assertSame($connection, $resolver->connection('sqlite'));

        $resolver->releaseConnections();
    }

    public function testTerminalStateRemainsAvailableUntilItsOwnerIsReleased(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $firstWrapper = Double::for(PooledConnection::class)->strict();
        $firstWrapper->allows('recordDateFormat');
        $firstWrapper->allows('usesSessionLeases')->returns(false);
        $secondWrapper = Double::for(PooledConnection::class)->strict();
        $secondWrapper->allows('recordDateFormat');
        $secondWrapper->allows('usesSessionLeases')->returns(false);
        $firstConnection = Double::for(Connection::class)->strict();
        $secondConnection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->times(2)->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($firstWrapper, $secondWrapper);
        $firstWrapper->expects('getConnection')->returns($firstConnection);
        $firstWrapper->expects('dispatchConnectionEstablishedEvent');
        $secondWrapper->expects('getConnection')->returns($secondConnection);
        $secondWrapper->expects('dispatchConnectionEstablishedEvent');
        $secondWrapper->expects('release');

        $resolver = $this->makeResolver('mysql', $poolManager);
        $resolver->setDefaultConnection('reporting');

        $firstWrapper->expects('release')->resolves(function () use ($resolver, $firstConnection): void {
            $this->assertSame('reporting', $resolver->getDefaultConnection());
            $this->assertSame($firstConnection, $resolver->connection('mysql'));
        });

        $this->assertSame($firstConnection, $resolver->connection('mysql'));

        $resolver->releaseConnections();
        $this->assertSame('mysql', $resolver->getDefaultConnection());
        $this->assertSame($secondConnection, $resolver->connection('mysql'));
        $resolver->releaseConnections();
    }

    public function testTerminalReleaseExhaustsConnectionsAndPreservesTheFirstFailure(): void
    {
        $firstException = new RuntimeException('First release failed.');
        $secondException = new RuntimeException('Second release failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $resolver = $this->makeResolver('first', $poolManager);

        foreach ([
            ['first', $firstException],
            ['second', $secondException],
        ] as [$name, $exception]) {
            $pool = Double::for(DatabasePool::class)->strict();
            $wrapper = Double::for(PooledConnection::class)->strict();
            $wrapper->allows('recordDateFormat');
            $wrapper->allows('usesSessionLeases')->returns(false);

            $poolManager->expects('pool')->with($name)->returns($pool);
            $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
            $pool->expects('borrow')->returns($wrapper);
            $wrapper->expects('getConnection')->returns(Double::for(Connection::class)->strict());
            $wrapper->expects('dispatchConnectionEstablishedEvent');
            $wrapper->expects('release')->throws($exception);

            $resolver->connection($name);
        }

        try {
            $resolver->releaseConnections();
            $this->fail('Expected the first release failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($firstException, $throwable);
        }

        $resolver->releaseConnections();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalReleasePrioritizesTheFirstCancellationAndStillExhaustsConnections(bool $chained): void
    {
        $ordinaryFailure = new RuntimeException('First release failed.');
        $firstCancellation = new CanceledException('Second release was canceled.');
        if ($chained) {
            $firstCancellation = new RuntimeException('Release cleanup failed.', previous: $firstCancellation);
        }
        $secondCancellation = new CanceledException('Third release was canceled.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $resolver = $this->makeResolver('first', $poolManager);

        foreach ([
            ['first', $ordinaryFailure],
            ['second', $firstCancellation],
            ['third', $secondCancellation],
        ] as [$name, $failure]) {
            $pool = Double::for(DatabasePool::class)->strict();
            $wrapper = Double::for(PooledConnection::class)->strict();
            $wrapper->allows('recordDateFormat');
            $wrapper->allows('usesSessionLeases')->returns(false);

            $poolManager->expects('pool')->with($name)->returns($pool);
            $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
            $pool->expects('borrow')->returns($wrapper);
            $wrapper->expects('getConnection')->returns(Double::for(Connection::class)->strict());
            $wrapper->expects('dispatchConnectionEstablishedEvent');
            $wrapper->expects('release')->throws($failure);

            $resolver->connection($name);
        }

        try {
            $resolver->releaseConnections();
            $this->fail('Expected release cancellation to propagate.');
        } catch (Throwable $throwable) {
            $this->assertSame($firstCancellation, $throwable);
        }

        $resolver->releaseConnections();
    }

    public function testTerminalDiscardExhaustsExactConnections(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $resolver = $this->makeResolver('first', $poolManager);

        foreach (['first', 'second'] as $name) {
            $pool = Double::for(DatabasePool::class)->strict();
            $wrapper = Double::for(PooledConnection::class)->strict();
            $wrapper->allows('recordDateFormat');
            $wrapper->allows('usesSessionLeases')->returns(false);

            $poolManager->expects('pool')->with($name)->returns($pool);
            $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
            $pool->expects('borrow')->returns($wrapper);
            $wrapper->expects('getConnection')->returns(Double::for(Connection::class)->strict());
            $wrapper->expects('dispatchConnectionEstablishedEvent');
            $wrapper->expects('discard');

            $resolver->connection($name);
        }

        $resolver->discardConnections();
        $resolver->discardConnections();
    }

    public function testConnectionRetrievalFailureDiscardsTheExactWrapper(): void
    {
        $exception = new RuntimeException('Connection retrieval failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->throws($exception);
        $wrapper->expects('discard');

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection();
            $this->fail('Expected the connection retrieval failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }
    }

    public function testListenerFailureDiscardsTheExactWrapperWithoutDeferringRelease(): void
    {
        $exception = new RuntimeException('Connection listener failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->returns(Double::for(Connection::class)->strict());
        $wrapper->expects('dispatchConnectionEstablishedEvent')->throws($exception);
        $wrapper->expects('discard');
        $wrapper->expects('release')->never();

        $resolver = $this->makeResolver('mysql', $poolManager);
        $caught = null;

        run(function () use ($resolver, &$caught): void {
            try {
                $resolver->connection();
            } catch (RuntimeException $throwable) {
                $caught = $throwable;
            }
        });

        $this->assertSame($exception, $caught);
    }

    public function testWriteRoleConfigurationFailureDiscardsTheExactWrapper(): void
    {
        $exception = new RuntimeException('Write role configuration failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->with('mysql::write')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->returns($connection);
        $connection->expects('setReadWriteType')->with('write');
        $connection->expects('useWriteConnectionExclusively')->throws($exception);
        $wrapper->expects('discard');

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection('mysql::write');
            $this->fail('Expected the write role configuration failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }
    }

    public function testDiscardFailureDoesNotReplaceTheSetupFailure(): void
    {
        $setupException = new RuntimeException('Connection retrieval failed.');
        $discardException = new RuntimeException('Discard failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->throws($setupException);
        $wrapper->expects('discard')->throws($discardException);

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection();
            $this->fail('Expected the connection retrieval failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($setupException, $throwable);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup failure carrying cancellation')]
    public function testDiscardCancellationReplacesAnOrdinarySetupFailure(bool $chained): void
    {
        $setupException = new RuntimeException('Connection retrieval failed.');
        $discardCancellation = new CanceledException('Discard was canceled.');
        $discardCancellation = $chained ? new RuntimeException('Discard cleanup failed.', previous: $discardCancellation) : $discardCancellation;
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->throws($setupException);
        $wrapper->expects('discard')->throws($discardCancellation);

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection();
            $this->fail('Expected discard cancellation to propagate.');
        } catch (Throwable $throwable) {
            $this->assertSame($discardCancellation, $throwable);
        }
    }

    public function testSetupCancellationRemainsPrimaryOverAnOrdinaryDiscardFailure(): void
    {
        $setupCancellation = new CanceledException('Connection setup was canceled.');
        $discardException = new RuntimeException('Discard failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->throws($setupCancellation);
        $wrapper->expects('discard')->throws($discardException);

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection();
            $this->fail('Expected setup cancellation to propagate.');
        } catch (CanceledException $throwable) {
            $this->assertSame($setupCancellation, $throwable);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'setup failure carrying cancellation')]
    public function testSetupCancellationRemainsPrimaryOverDiscardCancellation(bool $chained): void
    {
        $setupCancellation = new CanceledException('Connection setup was canceled.');
        $setupCancellation = $chained ? new RuntimeException('Connection setup cleanup failed.', previous: $setupCancellation) : $setupCancellation;
        $discardCancellation = new CanceledException('Discard was canceled.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->throws($setupCancellation);
        $wrapper->expects('discard')->throws($discardCancellation);

        $resolver = $this->makeResolver('mysql', $poolManager);

        try {
            $resolver->connection();
            $this->fail('Expected setup cancellation to propagate.');
        } catch (Throwable $throwable) {
            $this->assertSame($setupCancellation, $throwable);
        }
    }

    public function testCoroutineConnectionRemainsDeferOwned(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('recordDateFormat');
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->returns($connection);
        $wrapper->expects('dispatchConnectionEstablishedEvent');
        $wrapper->expects('release');

        $resolver = $this->makeResolver('mysql', $poolManager);

        run(function () use ($resolver, $connection): void {
            $this->assertSame($connection, $resolver->connection());
            $resolver->releaseConnections();
        });

        $resolver->releaseConnections();
    }

    public function testConnectionDateFormatReadsThePoolsRecordWithoutBorrowing(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $poolManager->expects('existing')->with('pgsql')->returns($pool);
        $poolManager->expects('existing')->with('pgsql::write')->returns($pool);
        $poolManager->expects('pool')->never();
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->allows('recordedDateFormat')->returns('Y-m-d H:i:s.u');
        $pool->expects('borrow')->never();
        $resolver = $this->makeResolver('pgsql', $poolManager);

        run(function () use ($resolver): void {
            $this->assertSame('Y-m-d H:i:s.u', $resolver->connectionDateFormat());
            $this->assertSame('Y-m-d H:i:s.u', $resolver->connectionDateFormat('pgsql::write'));
            $this->assertFalse(CoroutineContext::has(Container::getInstance()->make(ConnectionScope::class)->connectionKey('pgsql')));
        });
    }

    #[TestWith(['connection'])]
    #[TestWith(['getHeldConnection'])]
    #[TestWith(['connectionDateFormat'])]
    public function testConnectionLookupsRejectTheDirectSuffix(string $method): void
    {
        $resolver = $this->makeResolver('sqlite', new PoolManager(Container::getInstance()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Database connection suffix [::direct] is not supported.');

        $resolver->{$method}('sqlite::direct');
    }

    public function testConnectionDateFormatPrefersTheGrammarOfAHeldConnection(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = new PdoConnection(new PDO('sqlite::memory:'), config: ['name' => 'sqlite']);
        $poolManager->expects('pool')->with('sqlite')->returns($pool);
        $poolManager->expects('existing')->never();
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('recordDateFormat');
        $wrapper->expects('getConnection')->returns($connection);
        $wrapper->expects('dispatchConnectionEstablishedEvent');
        $wrapper->expects('release');
        $resolver = $this->makeResolver('sqlite', $poolManager);

        run(function () use ($resolver, $connection): void {
            $resolver->connection();
            $connection->setQueryGrammar(new ConnectionResolverTestTimestampGrammar($connection));

            $this->assertSame('U', $resolver->connectionDateFormat('sqlite'));
            $this->assertSame($connection, $resolver->getHeldConnection());
            $this->assertSame($connection, $resolver->getHeldConnection(''));
            $this->assertSame($connection, $resolver->getHeldConnection(ConnectionResolverTestName::Sqlite));
        });
    }

    public function testSharedInMemorySqliteAliasesReadTheFormatOfTheirHeldOwner(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = new PdoConnection(new PDO('sqlite::memory:'), config: ['name' => 'sqlite']);
        $connection->setQueryGrammar(new ConnectionResolverTestTimestampGrammar($connection));
        $poolManager->expects('pool')->with('sqlite::write')->returns($pool);
        $poolManager->expects('existing')->with('sqlite::read')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(Double::for(PDO::class)->strict());
        $pool->allows('getName')->returns('sqlite');
        $wrapper->expects('recordDateFormat');
        $pool->expects('recordedDateFormat')->never();
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('getConnection')->returns($connection);
        $wrapper->expects('dispatchConnectionEstablishedEvent');
        $wrapper->expects('release');
        $resolver = $this->makeResolver('sqlite', $poolManager);

        run(function () use ($resolver): void {
            $resolver->connection('sqlite::write');

            $this->assertSame('U', $resolver->connectionDateFormat('sqlite::read'));
        });
    }

    public function testConnectionDateFormatResolvesTheConnectionWhileNoOpenPoolHasRecordedOne(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $wrapper->allows('usesSessionLeases')->returns(false);
        $connection = new PdoConnection(new PDO('sqlite::memory:'), config: ['name' => 'sqlite']);
        // A purged pool is no longer found, so its old record cannot answer.
        $poolManager->expects('existing')->times(2)->with('sqlite')->returns(null, $pool);
        $poolManager->expects('pool')->with('sqlite')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->expects('recordDateFormat');
        $wrapper->expects('getConnection')->returns($connection);
        $wrapper->expects('dispatchConnectionEstablishedEvent');
        $wrapper->expects('release');
        $resolver = $this->makeResolver('sqlite', $poolManager);

        run(function () use ($resolver): void {
            $this->assertSame('Y-m-d H:i:s', $resolver->connectionDateFormat('sqlite'));
            $this->assertTrue(CoroutineContext::has(Container::getInstance()->make(ConnectionScope::class)->connectionKey('sqlite')));
        });
    }

    public function testLeaseStateIsNotCopiedToChildCoroutines(): void
    {
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('releaseIfIdle')->times(1);

        run(function () use ($lease): void {
            $leaseState = new ConnectionLeaseState;
            $leaseState->leases['sqlite'] = $lease;
            CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);

            $childSawLeaseState = true;
            $childId = co(function () use (&$childSawLeaseState): void {
                $childSawLeaseState = CoroutineContext::has(ConnectionLeaseState::CONTEXT_KEY);
                ConnectionResolver::releaseIdleConnections();
            }, copyContext: true);

            Coroutine::join([$childId]);
            $this->assertFalse($childSawLeaseState);

            ConnectionResolver::releaseIdleConnections();
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSessionLeaseIsRegisteredForIdleReleaseInAndOutsideCoroutines(bool $inCoroutine): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $wrapper = Double::for(PooledConnection::class)->strict();
        $connection = new PdoConnection(new PDO('sqlite::memory:'), config: ['name' => 'sqlite']);
        $lease = Double::for(ConnectionLease::class)->strict();
        (new ReflectionProperty(ConnectionLease::class, 'connection'))->setValue($lease, $connection);

        $poolManager->expects('pool')->with('sqlite')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->returns($wrapper);
        $wrapper->allows('usesSessionLeases')->returns(true);
        $wrapper->expects('newLease')->times(1)->returns($lease);
        $wrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $wrapper->expects('recordDateFormat')->times(1);
        $lease->expects('releaseIfIdle')->times(1);
        $lease->expects('release')->times(1);

        $resolver = $this->makeResolver('sqlite', $poolManager);

        $exercise = function () use ($resolver, $connection, $inCoroutine): void {
            $this->assertSame($connection, $resolver->connection('sqlite'));
            $other = new Container;
            $other->instance('config', new Repository(['database' => ['default' => 'sqlite']]));
            $other->instance(PoolManager::class, new PoolManager($other));
            $this->assertNull((new ConnectionResolver($other))->getHeldConnection('sqlite'));

            ConnectionResolver::releaseIdleConnections();

            if (! $inCoroutine) {
                $resolver->releaseConnections();
                ConnectionResolver::releaseIdleConnections();
            }
        };

        $inCoroutine ? run($exercise) : $exercise();
    }

    public function testReleaseConnectionsInsideCoroutineLeavesNonCoroutineAndCoroutineOwnersIntact(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $outerWrapper = Double::for(PooledConnection::class)->strict();
        $coroutineWrapper = Double::for(PooledConnection::class)->strict();
        $outerConnection = Double::for(Connection::class)->strict();
        $coroutineConnection = Double::for(Connection::class)->strict();
        $outerLease = Double::for(ConnectionLease::class)->strict();
        $coroutineLease = Double::for(ConnectionLease::class)->strict();
        $connectionProperty = new ReflectionProperty(ConnectionLease::class, 'connection');
        $connectionProperty->setValue($outerLease, $outerConnection);
        $connectionProperty->setValue($coroutineLease, $coroutineConnection);

        $outerReleased = false;

        $poolManager->expects('pool')->times(2)->with('mysql')->returns($pool);
        $poolManager->allows('existing')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($outerWrapper, $coroutineWrapper);
        $outerWrapper->allows('usesSessionLeases')->returns(true);
        $outerWrapper->expects('newLease')->times(1)->returns($outerLease);
        $outerWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $outerWrapper->expects('recordDateFormat')->times(1);
        $outerLease->expects('releaseIfIdle')->never();
        $outerLease->expects('release')->times(1)->resolves(function () use (&$outerReleased): void {
            $outerReleased = true;
        });

        $coroutineWrapper->allows('usesSessionLeases')->returns(true);
        $coroutineWrapper->expects('newLease')->times(1)->returns($coroutineLease);
        $coroutineWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $coroutineWrapper->expects('recordDateFormat')->times(1);
        $coroutineLease->expects('releaseIfIdle')->times(1);
        $coroutineLease->expects('release')->times(1);

        $resolver = $this->makeResolver('mysql', $poolManager);

        $this->assertSame($outerConnection, $resolver->connection('mysql'));

        run(function () use ($resolver, $coroutineConnection, &$outerReleased): void {
            $resolver->setDefaultConnection('reporting');
            $this->assertSame($coroutineConnection, $resolver->connection('mysql'));

            $resolver->releaseConnections();

            $this->assertFalse($outerReleased);
            $this->assertSame($coroutineConnection, $resolver->getHeldConnection('mysql'));
            $this->assertSame('reporting', $resolver->getDefaultConnection());

            ConnectionResolver::releaseIdleConnections();
        });

        $this->assertFalse($outerReleased);
        $this->assertSame($outerConnection, $resolver->getHeldConnection('mysql'));

        $resolver->releaseConnections();

        $this->assertTrue($outerReleased);
        $this->assertNull($resolver->getHeldConnection('mysql'));
    }

    public function testTerminalReleaseKeepsLeaseStateForConnectionsResolvedDuringRelease(): void
    {
        $poolManager = Double::for(PoolManager::class)->strict();
        $primaryPool = Double::for(DatabasePool::class)->strict();
        $auditPool = Double::for(DatabasePool::class)->strict();
        $primaryWrapper = Double::for(PooledConnection::class)->strict();
        $auditWrapper = Double::for(PooledConnection::class)->strict();
        $primaryConnection = Double::for(Connection::class)->strict();
        $auditConnection = Double::for(Connection::class)->strict();
        $primaryLease = Double::for(ConnectionLease::class)->strict();
        $auditLease = Double::for(ConnectionLease::class)->strict();
        $connectionProperty = new ReflectionProperty(ConnectionLease::class, 'connection');
        $connectionProperty->setValue($primaryLease, $primaryConnection);
        $connectionProperty->setValue($auditLease, $auditConnection);

        $resolver = $this->makeResolver('mysql', $poolManager);

        $poolManager->expects('pool')->with('mysql')->returns($primaryPool);
        $poolManager->expects('pool')->with('audit')->returns($auditPool);
        $poolManager->allows('existing')->with('mysql')->returns($primaryPool);
        $poolManager->allows('existing')->with('audit')->returns($auditPool);
        $primaryPool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $auditPool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $primaryPool->expects('borrow')->times(1)->returns($primaryWrapper);
        $auditPool->expects('borrow')->times(1)->returns($auditWrapper);

        $primaryWrapper->allows('usesSessionLeases')->returns(true);
        $primaryWrapper->expects('newLease')->times(1)->returns($primaryLease);
        $primaryWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $primaryWrapper->expects('recordDateFormat')->times(1);
        $primaryLease->expects('releaseIfIdle')->never();
        $primaryLease->expects('release')->times(1)->resolves(function () use ($resolver, $auditConnection): void {
            $this->assertSame($auditConnection, $resolver->connection('audit'));
        });

        $auditWrapper->allows('usesSessionLeases')->returns(true);
        $auditWrapper->expects('newLease')->times(1)->returns($auditLease);
        $auditWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $auditWrapper->expects('recordDateFormat')->times(1);
        $auditLease->expects('releaseIfIdle')->times(1);
        $auditLease->expects('release')->times(1);

        $this->assertSame($primaryConnection, $resolver->connection('mysql'));

        $resolver->releaseConnections();

        $this->assertNull($resolver->getHeldConnection('mysql'));
        $this->assertSame($auditConnection, $resolver->getHeldConnection('audit'));

        ConnectionResolver::releaseIdleConnections();

        $resolver->releaseConnections();

        $this->assertNull($resolver->getHeldConnection('audit'));
        $this->assertFalse(CoroutineContext::has(ConnectionLeaseState::CONTEXT_KEY));
    }

    public function testFailedCoroutineBorrowPreservesSameNameNonCoroutineOwner(): void
    {
        $exception = new RuntimeException('Coroutine connection retrieval failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $outerWrapper = Double::for(PooledConnection::class)->strict();
        $failedWrapper = Double::for(PooledConnection::class)->strict();
        $outerConnection = Double::for(Connection::class)->strict();

        $poolManager->expects('pool')->times(2)->with('mysql')->returns($pool);
        $poolManager->allows('existing')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($outerWrapper, $failedWrapper);

        $outerWrapper->allows('usesSessionLeases')->returns(false);
        $outerWrapper->expects('getConnection')->times(1)->returns($outerConnection);
        $outerWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $outerWrapper->expects('recordDateFormat')->times(1);
        $outerWrapper->expects('release')->times(1);

        $failedWrapper->allows('usesSessionLeases')->returns(false);
        $failedWrapper->expects('getConnection')->times(1)->throws($exception);
        $failedWrapper->expects('discard')->times(1);
        $failedWrapper->expects('release')->never();

        $resolver = $this->makeResolver('mysql', $poolManager);

        $this->assertSame($outerConnection, $resolver->connection('mysql'));

        $caught = null;

        run(function () use ($resolver, &$caught): void {
            try {
                $resolver->connection('mysql');
            } catch (RuntimeException $throwable) {
                $caught = $throwable;
            }

            $this->assertNull($resolver->getHeldConnection('mysql'));
        });

        $this->assertSame($exception, $caught);
        $this->assertSame($outerConnection, $resolver->getHeldConnection('mysql'));

        $resolver->releaseConnections();

        $this->assertNull($resolver->getHeldConnection('mysql'));
    }

    public function testNonCoroutineListenerFailureRemovesFailedLeaseWhileKeepingOtherLeases(): void
    {
        $exception = new RuntimeException('Connection listener failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $primaryPool = Double::for(DatabasePool::class)->strict();
        $reportingPool = Double::for(DatabasePool::class)->strict();
        $primaryWrapper = Double::for(PooledConnection::class)->strict();
        $failedWrapper = Double::for(PooledConnection::class)->strict();
        $primaryConnection = Double::for(Connection::class)->strict();
        $failedConnection = Double::for(Connection::class)->strict();
        $primaryLease = Double::for(ConnectionLease::class)->strict();
        $failedLease = Double::for(ConnectionLease::class)->strict();
        $connectionProperty = new ReflectionProperty(ConnectionLease::class, 'connection');
        $connectionProperty->setValue($primaryLease, $primaryConnection);
        $connectionProperty->setValue($failedLease, $failedConnection);

        $poolManager->expects('pool')->with('mysql')->returns($primaryPool);
        $poolManager->expects('pool')->with('reporting')->returns($reportingPool);
        $poolManager->allows('existing')->with('mysql')->returns($primaryPool);
        $poolManager->allows('existing')->with('reporting')->returns($reportingPool);
        $primaryPool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $reportingPool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $primaryPool->expects('borrow')->times(1)->returns($primaryWrapper);
        $reportingPool->expects('borrow')->times(1)->returns($failedWrapper);

        $primaryWrapper->allows('usesSessionLeases')->returns(true);
        $primaryWrapper->expects('newLease')->times(1)->returns($primaryLease);
        $primaryWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $primaryWrapper->expects('recordDateFormat')->times(1);
        $primaryLease->expects('releaseIfIdle')->times(1);
        $primaryLease->expects('release')->times(1);

        $failedWrapper->allows('usesSessionLeases')->returns(true);
        $failedWrapper->expects('newLease')->times(1)->returns($failedLease);
        $failedWrapper->expects('dispatchConnectionEstablishedEvent')->times(1)->throws($exception);
        $failedLease->expects('discard')->times(1);
        $failedLease->expects('release')->never();
        $failedLease->expects('releaseIfIdle')->never();

        $resolver = $this->makeResolver('mysql', $poolManager);

        $this->assertSame($primaryConnection, $resolver->connection('mysql'));

        try {
            $resolver->connection('reporting');
            $this->fail('Expected the connection listener failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertNull($resolver->getHeldConnection('reporting'));
        $this->assertSame($primaryConnection, $resolver->getHeldConnection('mysql'));

        ConnectionResolver::releaseIdleConnections();

        $resolver->releaseConnections();

        $this->assertNull($resolver->getHeldConnection('mysql'));
        $this->assertFalse(CoroutineContext::has(ConnectionLeaseState::CONTEXT_KEY));
    }

    public function testPurgedNonCoroutineLeaseIsForgottenWhenReplacementFails(): void
    {
        $exception = new RuntimeException('Replacement lease creation failed.');
        $poolManager = Double::for(PoolManager::class)->strict();
        $pool = Double::for(DatabasePool::class)->strict();
        $firstWrapper = Double::for(PooledConnection::class)->strict();
        $secondWrapper = Double::for(PooledConnection::class)->strict();
        $firstConnection = Double::for(Connection::class)->strict();
        $firstLease = Double::for(ConnectionLease::class)->strict();
        (new ReflectionProperty(ConnectionLease::class, 'connection'))->setValue($firstLease, $firstConnection);

        $poolManager->expects('pool')->times(2)->with('mysql')->returns($pool);
        $poolManager->allows('existing')->with('mysql')->returns($pool);
        $pool->allows('getSharedInMemorySqlitePdo')->returns(null);
        $pool->expects('borrow')->times(2)->returns($firstWrapper, $secondWrapper);

        $firstWrapper->allows('usesSessionLeases')->returns(true);
        $firstWrapper->expects('newLease')->times(1)->returns($firstLease);
        $firstWrapper->expects('dispatchConnectionEstablishedEvent')->times(1);
        $firstWrapper->expects('recordDateFormat')->times(1);
        $firstLease->expects('discard')->times(1);
        $firstLease->expects('release')->never();
        $firstLease->expects('releaseIfIdle')->never();

        $secondWrapper->allows('usesSessionLeases')->returns(true);
        $secondWrapper->expects('newLease')->times(1)->throws($exception);
        $secondWrapper->expects('discard')->times(1);

        $resolver = $this->makeResolver('mysql', $poolManager);

        $this->assertSame($firstConnection, $resolver->connection('mysql'));

        CoroutineContext::forget(Container::getInstance()->make(ConnectionScope::class)->connectionKey('mysql'));

        try {
            $resolver->connection('mysql');
            $this->fail('Expected replacement lease failure to propagate.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertNull($resolver->getHeldConnection('mysql'));
        $this->assertFalse(CoroutineContext::has(ConnectionLeaseState::CONTEXT_KEY));

        ConnectionResolver::releaseIdleConnections();
        $resolver->releaseConnections();
    }

    protected function makeResolver(
        string $configuredDefault,
        ?PoolManager $poolManager = null,
    ): ConnectionResolver {
        $app = Container::getInstance();
        $app->instance('config', new Repository([
            'database' => ['default' => $configuredDefault],
        ]));
        $app->instance(PoolManager::class, $poolManager ?? Double::for(PoolManager::class)->strict());

        return new ConnectionResolver($app);
    }
}

enum ConnectionResolverTestName: string
{
    case Sqlite = 'sqlite';
}

class ConnectionResolverTestTimestampGrammar extends SQLiteGrammar
{
    /**
     * Store dates as Unix timestamps.
     */
    public function getDateFormat(): string
    {
        return 'U';
    }
}
