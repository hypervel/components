<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\EventHandler;

use Hypervel\Database\Connection;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Events\Dispatcher;
use Hypervel\Routing\Events\RouteMatched;
use Hypervel\Tests\Sentry\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\Breadcrumb;

use function array_filter;
use function count;
use function is_array;

class DatabaseEventsTest extends TestCase
{
    use VerifiesDoubles;

    public function testSqlQueriesAreRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.sql_queries' => true,
        ]);

        $this->assertTrue($this->app->make('config')->boolean('sentry.breadcrumbs.sql_queries'));

        $this->dispatchHypervelEvent(new QueryExecuted(
            'SELECT * FROM pretending_only;',
            [],
            null,
            $this->getMockedConnection(),
            pretending: true,
        ));

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());

        $this->dispatchHypervelEvent(new QueryExecuted(
            $query = 'SELECT * FROM breadcrumbs WHERE bindings = ?;',
            ['1'],
            10,
            $this->getMockedConnection()
        ));

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals($query, $lastBreadcrumb->getMessage());
    }

    public function testQueryExecutedListenerIsNotRegisteredWhenBreadcrumbsAndTracingAreDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.breadcrumbs.sql_queries' => false,
            'sentry.tracing.sql_queries' => false,
        ]);

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        $this->assertFalse($events->hasListeners(QueryExecuted::class));
        $this->assertTrue($events->hasListeners(RouteMatched::class));
    }

    public function testQueryExecutedListenerIsRegisteredWhenOnlyBreadcrumbsAreEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.breadcrumbs.sql_queries' => true,
            'sentry.tracing.sql_queries' => false,
        ]);

        $this->assertTrue($this->app->make('events')->hasListeners(QueryExecuted::class));
        $this->assertSame(1, $this->countQueryExecutedListeners());
    }

    public function testQueryExecutedListenerIsRegisteredWhenOnlyTracingIsEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.breadcrumbs.sql_queries' => false,
            'sentry.tracing.sql_queries' => true,
        ]);

        $this->assertTrue($this->app->make('events')->hasListeners(QueryExecuted::class));
        $this->assertSame(1, $this->countQueryExecutedListeners());
    }

    public function testSqlBindingsAreRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['database_query_data' => true],
        ]);

        $this->dispatchHypervelEvent(new QueryExecuted(
            $query = 'SELECT * FROM breadcrumbs WHERE bindings = ?;',
            ['1'],
            10,
            $this->getMockedConnection()
        ));

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals($query, $lastBreadcrumb->getMessage());
        $this->assertSame('db.sql.query', $lastBreadcrumb->getCategory());
        $this->assertSame(Breadcrumb::LEVEL_INFO, $lastBreadcrumb->getLevel());
        $this->assertEquals([
            'connectionName' => 'test',
            'executionTimeMs' => 10,
            'db.query.parameter.0' => '1',
        ], $lastBreadcrumb->getMetadata());
    }

    public function testSqlQueriesAreRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.sql_queries' => false,
        ]);

        $this->assertFalse($this->app->make('config')->boolean('sentry.breadcrumbs.sql_queries'));

        $this->dispatchHypervelEvent(new QueryExecuted(
            'SELECT * FROM breadcrumbs WHERE bindings = ?;',
            ['1'],
            10,
            $this->getMockedConnection()
        ));

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());
    }

    public function testSqlBindingsAreOmittedByDefault(): void
    {
        $this->dispatchHypervelEvent(new QueryExecuted(
            $query = 'SELECT * FROM breadcrumbs WHERE bindings <> ?;',
            ['1'],
            10,
            $this->getMockedConnection()
        ));

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals($query, $lastBreadcrumb->getMessage());
        $this->assertEquals([
            'connectionName' => 'test',
            'executionTimeMs' => 10,
        ], $lastBreadcrumb->getMetadata());
    }

    public function testSqlQueryDataIsRecordedWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['database_query_data' => true],
        ]);

        $this->dispatchHypervelEvent(new QueryExecuted(
            'SELECT * FROM users WHERE email = :email AND password = :password;',
            ['email' => 'foo@example.com', 'password' => 'secret'],
            10,
            $this->getMockedConnection()
        ));

        $metadata = $this->getLastSentryBreadcrumb()->getMetadata();

        $this->assertSame('foo@example.com', $metadata['db.query.parameter.email']);
        $this->assertSame('[Filtered]', $metadata['db.query.parameter.password']);
        $this->assertArrayNotHasKey('bindings', $metadata);
    }

    public function testSqlQueryDataIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'database_query_data' => false,
            ],
        ]);

        $this->dispatchHypervelEvent(new QueryExecuted(
            'SELECT * FROM breadcrumbs WHERE bindings = ?;',
            ['1'],
            10,
            $this->getMockedConnection()
        ));

        $metadata = $this->getLastSentryBreadcrumb()->getMetadata();

        $this->assertArrayNotHasKey('db.query.parameter.0', $metadata);
        $this->assertArrayNotHasKey('bindings', $metadata);
    }

    #[DataProvider('sqlTransactionEventProvider')]
    public function testSqlTransactionsAreRecordedWhenEnabled(string $eventClass): void
    {
        $connection = $this->getMockedConnection();
        $this->dispatchHypervelEvent($eventClass === TransactionBeginning::class
            ? new TransactionBeginning($connection)
            : new $eventClass($connection, 0));

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame('db.sql.transaction', $lastBreadcrumb->getCategory());
        $this->assertSame(Breadcrumb::LEVEL_INFO, $lastBreadcrumb->getLevel());
        $this->assertSame($eventClass, $lastBreadcrumb->getMessage());
        $this->assertSame(['connectionName' => 'test'], $lastBreadcrumb->getMetadata());
    }

    /**
     * Provide the database transaction events.
     */
    public static function sqlTransactionEventProvider(): iterable
    {
        yield 'beginning' => [TransactionBeginning::class];
        yield 'committed' => [TransactionCommitted::class];
        yield 'rolled back' => [TransactionRolledBack::class];
    }

    public function testSqlTransactionsAreNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.sql_transactions' => false,
        ]);

        $this->dispatchHypervelEvent(new TransactionBeginning($this->getMockedConnection()));

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());
    }

    /**
     * Count the Sentry queryExecuted listeners registered on the event dispatcher.
     */
    private function countQueryExecutedListeners(): int
    {
        /** @var Dispatcher $events */
        $events = $this->app->make('events');
        $listeners = $events->getRawListeners()[QueryExecuted::class] ?? [];

        return count(array_filter(
            $listeners,
            static fn (mixed $listener): bool => is_array($listener) && ($listener[1] ?? null) === 'queryExecuted',
        ));
    }

    /**
     * Get a database connection mock.
     */
    private function getMockedConnection(): Connection
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('transactionLevel')->returns(0);
        $connection->allows('getName')->returns('test');

        return $connection;
    }
}
