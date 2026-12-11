<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\QueryException as BaseQueryException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;

class QueryExceptionTest extends TestCase
{
    #[DataProvider('driverFailures')]
    public function testPreservesLaravelContextAndTheOriginalDriverFailure(string $exceptionClass): void
    {
        $previous = new $exceptionClass('Database request failed.', 'https://analytics.test:8443', 'operation-id', 159);
        $bindings = ['ids' => [1, 2], 'active' => true];
        $details = ['driver' => 'clickhouse', 'host' => 'analytics.test', 'port' => 8443, 'database' => 'events'];
        $rawSql = 'select [1, 2], true';
        $exception = new QueryException('analytics', 'select {ids:Array(UInt64)}, ?', $bindings, $previous, $rawSql, 'operation-id', $details, 'read');

        $this->assertInstanceOf(BaseQueryException::class, $exception);
        $this->assertSame($previous, $exception->getPrevious());
        $this->assertSame(159, $exception->getCode());
        $this->assertSame('analytics', $exception->getConnectionName());
        $this->assertSame('select {ids:Array(UInt64)}, ?', $exception->getSql());
        $this->assertSame($bindings, $exception->getBindings());
        $this->assertSame($details, $exception->getConnectionDetails());
        $this->assertSame('read', $exception->readWriteType);
        $this->assertSame('https://analytics.test:8443', $exception->endpoint);
        $this->assertSame('operation-id', $exception->queryId);
        $this->assertSame($rawSql, $exception->getRawSql());
        $this->assertSame('Database request failed. (Connection: analytics, Host: analytics.test, Port: 8443, Database: events, Query ID: operation-id, SQL: select [1, 2], true)', $exception->getMessage());
    }

    /**
     * Provide the native failure categories wrapped at an SQL operation boundary.
     */
    public static function driverFailures(): array
    {
        return [
            'server' => [ClickHouseException::class],
            'transport' => [ConnectionException::class],
            'ambiguous write' => [AmbiguousWriteException::class],
        ];
    }

    public function testFormattingNeverRenormalizesBindingsOrResolvesAConnection(): void
    {
        $value = new class implements Stringable {
            public int $calls = 0;

            /**
             * Track any unexpected conversion of the caller-owned value.
             */
            public function __toString(): string
            {
                ++$this->calls;

                return 'changed';
            }
        };
        $bindings = [$value, Parameter::of(Type::parse('Array(UInt64)'), [1, 2])];
        $previous = new ConnectionException('Transfer failed.', 'http://analytics.test:8123');
        $exception = new QueryException(null, 'select ?, ?', $bindings, $previous, "select 'snapshot', CAST([1, 2], 'Array(UInt64)')", 'operation-id');

        $this->assertSame($bindings, $exception->getBindings());
        $this->assertSame("select 'snapshot', CAST([1, 2], 'Array(UInt64)')", $exception->getRawSql());
        $this->assertSame($exception->getRawSql(), $exception->getRawSql());
        $this->assertStringContainsString("SQL: select 'snapshot', CAST([1, 2], 'Array(UInt64)')", $exception->getMessage());
        $this->assertSame(0, $value->calls);
    }

    public function testOpeningFailureKeepsTheProbeWhileReportingTheLogicalOperation(): void
    {
        $probe = new Request('SELECT version() FORMAT TabSeparatedRaw', 'SELECT version() FORMAT TabSeparatedRaw');
        $previous = new ConnectionException('Opening failed.', 'http://analytics.test:8123', 'probe-id', 7, request: $probe);
        $exception = new QueryException('analytics', 'select {active:Bool}', ['active' => true], $previous, "select CAST(true, 'Bool')", 'user-query-id', readWriteType: 'write');

        $this->assertSame($previous, $exception->getPrevious());
        $this->assertSame($probe, $previous->request);
        $this->assertSame('probe-id', $previous->queryId);
        $this->assertSame('user-query-id', $exception->queryId);
        $this->assertSame("select CAST(true, 'Bool')", $exception->getRawSql());
        $this->assertStringNotContainsString('version()', $exception->getMessage());
        $this->assertStringContainsString('Query ID: user-query-id', $exception->getMessage());
        $this->assertSame('write', $exception->readWriteType);
    }

    public function testUnpreparedSqlIsRetainedWithoutPlaceholderSubstitution(): void
    {
        $sql = 'CREATE VIEW by_tenant AS SELECT * FROM events WHERE tenant_id = {tenant:UInt64}';
        $previous = new ClickHouseException('Creation failed.', 'http://analytics.test:8123');
        $exception = new QueryException('analytics', $sql, [], $previous, $sql, 'create-view');

        $this->assertSame($sql, $exception->getRawSql());
        $this->assertStringContainsString($sql, $exception->getMessage());
        $this->assertNull($exception->readWriteType);
    }
}
