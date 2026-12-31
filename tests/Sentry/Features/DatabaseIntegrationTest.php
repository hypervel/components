<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Sentry\TestCase;
use Sentry\Tracing\Span;

class DatabaseIntegrationTest extends TestCase
{
    protected array $defaultSetupConfig = [
        'sentry.traces_sample_rate' => 1.0,
    ];

    /**
     * Use a MySQL connection.
     */
    protected function usesMySQL(ApplicationContract $app): void
    {
        $app->make('config')->set('database.default', 'mysql');
        $app->make('config')->set('database.connections.mysql', [
            'driver' => 'mysql',
            'host' => 'host-mysql',
            'port' => 3306,
            'username' => 'user-mysql',
            'password' => 'password',
            'database' => 'db-mysql',
        ]);
    }

    /**
     * Use a MySQL connection configured from a URL.
     */
    protected function usesMySQLFromUrl(ApplicationContract $app): void
    {
        $app->make('config')->set('database.default', 'mysqlurl');
        $app->make('config')->set('database.connections.mysqlurl', [
            'driver' => 'mysql',
            'url' => 'mysql://user-mysqlurl:password@host-mysqlurl:3307/db-mysqlurl',
        ]);
    }

    /**
     * Use an in-memory SQLite connection.
     */
    protected function usesInMemorySqlite(ApplicationContract $app): void
    {
        $app->make('config')->set('database.default', 'inmemory');
        $app->make('config')->set('database.connections.inmemory', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
    }

    #[DefineEnvironment('usesMySQL')]
    public function testSpanIsCreatedForMySQLConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "mysql"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertEquals('host-mysql', $span->getData()['server.address']);
        $this->assertEquals(3306, $span->getData()['server.port']);
    }

    #[DefineEnvironment('usesMySQLFromUrl')]
    public function testSpanIsCreatedForMySQLUrlConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "mysqlurl"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertEquals('host-mysqlurl', $span->getData()['server.address']);
        $this->assertEquals(3307, $span->getData()['server.port']);
    }

    #[DefineEnvironment('usesInMemorySqlite')]
    public function testSpanIsCreatedForSqliteConnectionQuery(): void
    {
        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT "inmemory"'
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertEquals('db.sql.query', $span->getOp());
        $this->assertNull($span->getData()['server.address']);
        $this->assertNull($span->getData()['server.port']);
    }

    public function testSqlBindingsAreRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['database_query_data' => true],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT %',
            ['1']
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertSame('1', $span->getData()['db.query.parameter.0']);
    }

    public function testSqlBindingsAreOmittedByDefault(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing' => [
                'sql_queries' => true,
            ],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT %',
            ['1']
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertArrayNotHasKey('db.query.parameter.0', $span->getData());
    }

    public function testSqlQueryDataIsRecordedWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['database_query_data' => true],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            'SELECT %',
            [1, 'foo']
        );

        $this->assertSame(1, $span->getData()['db.query.parameter.0']);
        $this->assertSame('foo', $span->getData()['db.query.parameter.1']);
        $this->assertArrayNotHasKey('db.sql.bindings', $span->getData());
    }

    public function testSensitiveSqlQueryDataIsFiltered(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => ['database_query_data' => true],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            'SELECT %',
            ['email' => 'foo@example.com', 'api_token' => 'secret', 'code_verifier' => 'secret']
        );

        $this->assertSame('foo@example.com', $span->getData()['db.query.parameter.email']);
        $this->assertSame('[Filtered]', $span->getData()['db.query.parameter.api_token']);
        $this->assertSame('REDACTED', $span->getData()['db.query.parameter.code_verifier']);
    }

    public function testSqlQueryDataIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'database_query_data' => false,
            ],
        ]);

        $span = $this->executeQueryAndRetrieveSpan(
            $query = 'SELECT %',
            ['1']
        );

        $this->assertEquals($query, $span->getDescription());
        $this->assertArrayNotHasKey('db.query.parameter.0', $span->getData());
        $this->assertArrayNotHasKey('db.sql.bindings', $span->getData());
    }

    public function testSqlOriginIsResolvedWhenEnabledAndOverTreshold(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => true,
            'sentry.tracing.sql_origin_threshold_ms' => 10,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1', [], 20);

        $this->assertArrayHasKey('code.filepath', $span->getData());
    }

    public function testSqlOriginIsNotResolvedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => false,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1');

        $this->assertArrayNotHasKey('code.filepath', $span->getData());
    }

    public function testSqlOriginIsNotResolvedWhenUnderThreshold(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.tracing.sql_origin' => true,
            'sentry.tracing.sql_origin_threshold_ms' => 10,
        ]);

        $span = $this->executeQueryAndRetrieveSpan('SELECT 1', [], 5);

        $this->assertArrayNotHasKey('code.filepath', $span->getData());
    }

    /**
     * Execute the given query and retrieve its span.
     */
    private function executeQueryAndRetrieveSpan(string $query, array $bindings = [], int $time = 123): Span
    {
        $transaction = $this->startTransaction();

        $this->dispatchHypervelEvent(new QueryExecuted($query, $bindings, $time, DB::connection()));

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);

        return $spans[1];
    }
}
