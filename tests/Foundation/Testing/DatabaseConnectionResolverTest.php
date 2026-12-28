<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Database\Pool\PooledConnection;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\DatabaseTransactionsManager as TestingTransactionsManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PDO;
use ReflectionProperty;
use RuntimeException;

use function array_replace_recursive;
use function spl_object_id;
use function touch;
use function unlink;

#[WithConfig('database.default', 'testing')]
class DatabaseConnectionResolverTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Use coroutine-owned SQLite sessions for restoration tests.
     */
    protected function definePooledDatabase(Application $app): void
    {
        $app->make('config')->set('database.connections.testing.pool.testing_enabled', true);
    }

    #[DefineEnvironment('definePooledDatabase')]
    public function testRestoredPdoSurvivesIdleRelease(): void
    {
        $resolver = $this->app->make('db.resolver');
        $connection = $resolver->connection('testing::read');
        $connection->statement('create table previous_database (value integer)');
        $pool = $this->app->make(PoolManager::class)->pool('testing');
        $saved = new PDO('sqlite::memory:');
        $saved->exec('create table restored_database (value integer)');
        $saved->exec('insert into restored_database values (42)');

        $this->assertTrue($resolver->restoreInMemoryPdoIfPooled('testing::read', $saved));
        $this->assertSame($saved, $pool->getSharedInMemorySqlitePdo());
        $this->assertSame(0, $pool->getManagedCount());
        $this->assertSame(42, $connection->table('restored_database')->value('value'));
        $this->assertSame($this->app->make('events'), $connection->getEventDispatcher());

        $resolver->releaseIdleConnections();

        $this->assertSame(42, $connection->table('restored_database')->value('value'));
    }

    #[DefineEnvironment('definePooledDatabase')]
    public function testRestorationRejectsAPinnedSessionWithoutReplacingTheDatabase(): void
    {
        $resolver = $this->app->make('db.resolver');
        $connection = $resolver->connection('testing');
        $pool = $this->app->make(PoolManager::class)->pool('testing');
        $previous = $pool->getSharedInMemorySqlitePdo();
        $saved = new PDO('sqlite::memory:');

        $connection->withPinnedSession(function () use ($resolver, $connection, $pool, $previous, $saved): void {
            $this->assertSame($previous, $connection->getPdo());

            try {
                $resolver->restoreInMemoryPdoIfPooled('testing', $saved);
                $this->fail('Expected restoration to reject the borrowed session.');
            } catch (LogicException $exception) {
                $this->assertSame('Cannot restore the in-memory SQLite database while connections are borrowed.', $exception->getMessage());
            }

            $this->assertSame($previous, $pool->getSharedInMemorySqlitePdo());
            $this->assertSame($previous, $connection->getPdo());
        });

        $this->assertTrue($resolver->restoreInMemoryPdoIfPooled('testing', $saved));
        $this->assertSame($saved, $connection->getPdo());
    }

    public function testFlushDisconnectsCachedConnection(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);

        // Get a connection to cache it
        $connection = $resolver->connection();

        // Verify PDO is active
        $this->assertNotNull($connection->getPdo());

        // Flush should disconnect before removing from cache
        $resolver->flush($connection->getName());

        // The connection's PDO should be nulled (disconnected)
        $this->assertNull($connection->getRawPdo());
    }

    public function testManagerDisconnectsAndReconnectsResolverOwnedConnectionInPlace(): void
    {
        $manager = $this->app->make('db');
        $connection = $manager->connection();

        $manager->disconnect();

        $this->assertNull($connection->getRawPdo());

        $reconnected = $manager->reconnect();

        $this->assertSame($connection, $reconnected);
        $this->assertNotNull($reconnected->getRawPdo());
    }

    public function testManagerLifecycleFindsSharedSqliteRoleAliasThroughItsBaseCacheKey(): void
    {
        $manager = $this->app->make('db');
        $connection = $manager->connection('testing::read');

        $manager->disconnect('testing::read');

        $this->assertNull($connection->getRawPdo());

        $reconnected = $manager->reconnect('testing::read');

        $this->assertSame($connection, $reconnected);
        $this->assertNotNull($reconnected->getRawPdo());
    }

    public function testPurgeDisconnectsSharedResolverOwnedConnectionOnce(): void
    {
        $manager = $this->app->make('db');
        $connection = $manager->connection('testing::read');
        $transactions = Double::for(DatabaseTransactionsManager::class)->strict();
        $transactions->expects('rollback')->with('testing', 0);
        $connection->setTransactionManager($transactions);

        $manager->purge('testing::read');

        $this->assertNull($connection->getRawPdo());
    }

    public function testResetCachedConnectionsDiscardsConnectionsFromAnOldContainer(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);

        // Get a connection to cache it
        $connection = $resolver->connection();
        $this->assertNotNull($connection->getPdo());

        // Simulate a container change by creating a new container with a different object ID.
        // resetCachedConnections() detects this via spl_object_id and should disconnect
        // all cached connections before clearing them.
        $originalContainer = Container::getInstance();

        try {
            Container::setInstance(new Container);

            DatabaseConnectionResolver::resetCachedConnections();

            // The old connection should have been disconnected
            $this->assertNull($connection->getRawPdo());
        } finally {
            Container::setInstance($originalContainer);
        }
    }

    public function testCachedWriteConnectionReappliesWriteReadRoutingAfterReset(): void
    {
        $this->app->make('config')->set('database.connections.testing_readwrite_suffix', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'read' => [
                'database' => ':memory:',
            ],
            'write' => [
                'database' => ':memory:',
            ],
        ]);

        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $connection = $resolver->connection('testing_readwrite_suffix::write');

        $connection->statement('create table users (id integer primary key, name varchar)');
        $connection->insert('insert into users (name) values (?)', ['Taylor']);
        $this->assertSame('Taylor', $connection->selectOne('select name from users')->name);

        DatabaseConnectionResolver::resetCachedConnections();

        $cachedConnection = $resolver->connection('testing_readwrite_suffix::write');

        $this->assertSame($connection, $cachedConnection);
        $this->assertSame('Taylor', $cachedConnection->selectOne('select name from users')->name);
    }

    public function testResetCachedConnectionsDiscardsALeakedForeignKeySuppressionScope(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $connection = $resolver->connection();
        $connection->beginForeignKeyConstraintSuppression();

        DatabaseConnectionResolver::resetCachedConnections();

        $this->assertNull($connection->getRawPdo());
        $this->assertSame(
            [],
            (new ReflectionProperty(DatabaseConnectionResolver::class, 'connections'))->getValue()
        );
        $this->assertSame(
            [],
            (new ReflectionProperty(DatabaseConnectionResolver::class, 'pooledConnections'))->getValue()
        );
    }

    public function testResetCachedConnectionsCompletesEveryDiscardBeforeRethrowing(): void
    {
        DatabaseConnectionResolver::flushCachedConnections();

        $firstConnection = Double::for(Connection::class)->strict();
        $firstConnection->expects('resetForPool');
        $firstConnection->expects('isReusable')->returns(false);
        $secondConnection = Double::for(Connection::class)->strict();
        $secondConnection->expects('resetForPool');
        $secondConnection->expects('isReusable')->returns(false);
        $failure = new RuntimeException('discard failed');
        $firstPooledConnection = Double::for(PooledConnection::class)->strict();
        $firstPooledConnection->expects('discard')->throws($failure);
        $secondPooledConnection = Double::for(PooledConnection::class)->strict();
        $secondPooledConnection->expects('discard');

        (new ReflectionProperty(DatabaseConnectionResolver::class, 'connections'))->setValue([
            'first' => $firstConnection,
            'second' => $secondConnection,
        ]);
        (new ReflectionProperty(DatabaseConnectionResolver::class, 'pooledConnections'))->setValue([
            'first' => $firstPooledConnection,
            'second' => $secondPooledConnection,
        ]);
        (new ReflectionProperty(DatabaseConnectionResolver::class, 'containerId'))->setValue(
            spl_object_id(Container::getInstance())
        );
        (new ReflectionProperty(DatabaseConnectionResolver::class, 'rebindingRegistered'))->setValue(true);

        try {
            DatabaseConnectionResolver::resetCachedConnections();
            $this->fail('Expected the first discard failure to be rethrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(
            [],
            (new ReflectionProperty(DatabaseConnectionResolver::class, 'connections'))->getValue()
        );
        $this->assertSame(
            [],
            (new ReflectionProperty(DatabaseConnectionResolver::class, 'pooledConnections'))->getValue()
        );
    }

    public function testSharedInMemorySqliteAliasesReuseAndFlushOneCachedOwner(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $connection = $resolver->connection('testing');

        $this->assertSame($connection, $resolver->connection('testing::read'));
        $this->assertSame($connection, $resolver->connection('testing::write'));

        $resolver->flush('testing::read');

        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($connection, $resolver->connection('testing'));
    }

    public function testCachedConnectionTransactionsExcludeTheTestWrapperAndHonorAliases(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $this->assertFalse($resolver->hasApplicableTransaction());
        $this->assertNull($resolver->getResolvedConnection('testing'));

        $connection = $resolver->connection('testing::write');
        (new TestingTransactionsManager(['testing']))->beginTransactions($this->app->make('db'));

        try {
            $this->assertFalse($resolver->hasApplicableTransaction());
            $connection->beginTransaction();
            $this->assertTrue($resolver->hasApplicableTransaction());
            $this->assertTrue($resolver->hasApplicableTransaction('testing::read'));
            $this->assertTrue($resolver->hasApplicableTransaction('testing::write'));
            $connection->rollBack();
            $this->assertFalse($resolver->hasApplicableTransaction());
        } finally {
            $connection->rollBack(0);
        }
    }

    public function testIntegerBackedEnumConnectionNamesAreNormalizedInTestingAndPooledModes(): void
    {
        $config = $this->app->make('config');
        $testing = $config->get('database.connections.testing');

        $config->set('database.connections.0', $testing);
        $config->set('database.connections.1', array_replace_recursive($testing, [
            'pool' => ['testing_enabled' => true],
        ]));

        $resolver = $this->app->make(DatabaseConnectionResolver::class);

        $this->assertSame($resolver->connection(), $resolver->connection(''));
        $this->assertSame($resolver->connection(), $resolver->getHeldConnection());
        $this->assertSame($resolver->getHeldConnection(), $resolver->getHeldConnection(''));

        $zero = $resolver->connection(DatabaseTestingConnectionName::Zero);
        $one = $resolver->connection(DatabaseTestingConnectionName::One);

        $this->assertSame('0', $zero->getName());
        $this->assertSame('1', $one->getName());
        $this->assertSame($zero, $resolver->getHeldConnection(DatabaseTestingConnectionName::Zero));
        $this->assertSame($one, $resolver->getHeldConnection(DatabaseTestingConnectionName::One));
    }

    public function testPooledTransactionChecksIgnoreARetainedTestingConnection(): void
    {
        $database = $this->app->storagePath('transaction-resolver.sqlite');
        touch($database);
        try {
            config(['database.connections.testing.database' => $database]);
            $resolver = $this->app->make(DatabaseConnectionResolver::class);
            $retained = $resolver->connection();
            $this->assertSame($retained, $resolver->getHeldConnection());
            $pool = $this->app->make(PoolManager::class)->pool('testing');
            $borrowed = $pool->getBorrowedCount();
            $retained->beginTransaction();

            try {
                $this->assertTrue($resolver->hasApplicableTransaction());
                config(['database.connections.testing.pool.testing_enabled' => true]);
                $this->assertFalse($resolver->hasApplicableTransaction());
                $this->assertNull($resolver->getHeldConnection());
                $this->assertSame($borrowed, $pool->getBorrowedCount());
            } finally {
                $retained->rollBack();
            }

            $pooled = $resolver->connection();
            $this->assertNotSame($retained, $pooled);
            $this->assertSame($pooled, $resolver->getHeldConnection());
            $this->assertSame($retained, $resolver->getResolvedConnection('testing'));
            $pooled->beginTransaction();

            try {
                $this->assertFalse($retained->hasApplicableTransaction());
                $this->assertTrue($resolver->hasApplicableTransaction());
            } finally {
                $pooled->rollBack();
            }
        } finally {
            unlink($database);
        }
    }

    public function testNamedFlushDiscardsTheOwningWrapperAndRestoresPoolCapacity(): void
    {
        $this->app->make('config')->set('database.connections.testing.pool.max_connections', 1);
        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $first = $resolver->connection();

        $resolver->flush($first->getName());

        $this->assertNull($first->getRawPdo());
        $this->assertNotSame($first, $second = $resolver->connection());
        $this->assertNotNull($second->getPdo());
    }

    public function testTerminalFlushDiscardsEveryCachedWrapper(): void
    {
        $resolver = $this->app->make(DatabaseConnectionResolver::class);
        $connection = $resolver->connection();

        DatabaseConnectionResolver::flushCachedConnections();

        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($connection, $resolver->connection());
    }

    public function testDiscardInvalidatesOnlyItsBareSharedSqliteConnection(): void
    {
        $pool = $this->app->make(PoolManager::class)->pool('testing');
        $pooled = $pool->borrow();
        $this->assertInstanceOf(PooledConnection::class, $pooled);
        $connection = $pooled->getConnection();
        $connection->statement('create table ownership_test (value varchar)');
        $connection->insert('insert into ownership_test (value) values (?)', ['preserved']);

        $pooled->discard();

        $this->assertNull($connection->getRawPdo());
        $replacement = $pool->borrow();
        $this->assertSame(
            'preserved',
            $replacement->getConnection()->selectOne('select value from ownership_test')->value,
        );
        $replacement->release();
    }

    public function testDiscardAndReconnectRollBackSharedSqliteTransactions(): void
    {
        $pool = $this->app->make(PoolManager::class)->pool('testing');
        $sharedPdo = $pool->getSharedInMemorySqlitePdo();
        $this->assertNotNull($sharedPdo);

        $discarded = $pool->borrow();
        $discarded->getConnection()->beginTransaction();
        $this->assertTrue($sharedPdo->inTransaction());
        $discarded->discard();
        $this->assertFalse($sharedPdo->inTransaction());

        $reconnected = $pool->borrow();
        $reconnected->getConnection()->beginTransaction();
        $this->assertTrue($sharedPdo->inTransaction());
        $this->assertTrue($reconnected->reconnect());
        $this->assertFalse($sharedPdo->inTransaction());
        $reconnected->discard();
    }
}

enum DatabaseTestingConnectionName: int
{
    case Zero = 0;
    case One = 1;
}
