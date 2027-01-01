<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Exceptions\Renderer;

use Hypervel\Database\Capsule\Manager;
use Hypervel\Database\Connection;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Foundation\Exceptions\Renderer\Listener;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function array_column;
use function mb_check_encoding;
use function str_repeat;
use function strlen;
use function substr_count;

class ListenerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Create a real in-memory SQLite connection.
     */
    protected function getRealConnection(): Connection
    {
        $capsule = new Manager;
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'testing');

        return $capsule->getConnection('testing');
    }

    public function testQueriesReturnsExpectedShapeAfterQueryExecuted(): void
    {
        $connection = $this->getRealConnection();

        $event = new QueryExecuted('select * from users where id = ?', ['foo'], 5.2, $connection);

        $listener = new Listener;

        $listener->onQueryExecuted($event);

        $this->assertSame([[
            'connectionName' => 'testing',
            'time' => 5.2,
            'sql' => 'select * from users where id = ?',
        ]], $listener->queries());
    }

    public function testAppendingAQueryPreservesEntriesProvidedByAnOverride(): void
    {
        $listener = Double::for(new Listener)->passthru();
        $listener->expects('queries')->returns([
            ['connectionName' => 'testing', 'time' => 1.0, 'sql' => 'select 1'],
        ]);

        $listener->onQueryExecuted(new QueryExecuted('select 2', [], 2.0, $this->getRealConnection()));

        $this->assertSame(['select 1', 'select 2'], array_column((new Listener)->queries(), 'sql'));
    }

    public function testPretendingQueriesAreIgnored(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('transactionLevel')->returns(0);
        $connection->expects('getName')->returns('testing');
        $connection->expects('prepareBindings')->never();

        $listener = new Listener;
        $listener->onQueryExecuted(new QueryExecuted('select 1', [], null, $connection, pretending: true));

        $this->assertSame([], $listener->queries());
    }

    public function testListenerCapsAt100Queries(): void
    {
        $listener = new Listener;

        $connection = Double::for(Connection::class)->strict();
        $connection->allows('transactionLevel')->returns(0);
        $connection->expects('getName')->times(150)->returns('testing');
        $connection->expects('prepareBindings')->never();

        for ($index = 0; $index < 150; ++$index) {
            $listener->onQueryExecuted(
                new QueryExecuted("select {$index}", [], 1.0, $connection)
            );
        }

        $this->assertCount(100, $listener->queries());
        $this->assertSame('select 0', $listener->queries()[0]['sql']);
        $this->assertSame('select 99', $listener->queries()[99]['sql']);
    }

    public function testLargeSqlIsTruncated(): void
    {
        $listener = new Listener;

        $connection = $this->getRealConnection();

        $largeSql = str_repeat('x', 5000);
        $listener->onQueryExecuted(
            new QueryExecuted($largeSql, [], 1.0, $connection)
        );

        $this->assertLessThanOrEqual(2000, strlen($listener->queries()[0]['sql']));
    }

    public function testLongQueriesAreBounded(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('transactionLevel')->returns(0);
        $connection->expects('getName')->returns('testing');
        $connection->expects('prepareBindings')->never();

        $listener = new Listener;
        $listener->onQueryExecuted(new QueryExecuted(
            str_repeat('é', 999) . '?' . str_repeat('é', 20) . '??',
            ['first', 'second', 'third'],
            5.2,
            $connection,
        ));

        $query = $listener->queries()[0];

        $this->assertLessThanOrEqual(2000, strlen($query['sql']));
        $this->assertTrue(mb_check_encoding($query['sql'], 'UTF-8'));
        $this->assertSame(1, substr_count($query['sql'], '?'));
    }
}
