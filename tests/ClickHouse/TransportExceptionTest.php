<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class TransportExceptionTest extends TestCase
{
    #[DataProvider('exceptionTypes')]
    public function testSqlFailuresPreserveTheirRequestContextAndOriginalCause(string $class): void
    {
        $cause = new LogicException('The input source failed.');
        $request = new Request('SELECT {p0:String}', 'SELECT ?', ['p0' => 'value']);
        $exception = new $class(
            'Could not complete the query.',
            'https://clickhouse.test:8443/',
            'query-id',
            code: 28,
            previous: $cause,
            request: $request,
        );

        $this->assertSame('Could not complete the query.', $exception->getMessage());
        $this->assertSame('https://clickhouse.test:8443/', $exception->endpoint);
        $this->assertSame('query-id', $exception->queryId);
        $this->assertSame(28, $exception->getCode());
        $this->assertSame($cause, $exception->getPrevious());
        $this->assertSame($request, $exception->request);
    }

    #[DataProvider('exceptionTypes')]
    public function testNonQueryFailuresDoNotInventAQueryOrRequest(string $class): void
    {
        $exception = new $class('The endpoint is unavailable.', 'http://clickhouse.test:8123/');

        $this->assertNull($exception->queryId);
        $this->assertNull($exception->request);
        $this->assertNull($exception->getPrevious());
        $this->assertSame(0, $exception->getCode());
    }

    /**
     * Supply server, transport, and ambiguous-write failure classes.
     */
    public static function exceptionTypes(): iterable
    {
        yield [ClickHouseException::class];
        yield [ConnectionException::class];
        yield [AmbiguousWriteException::class];
    }

    public function testServerErrorsCannotBeMistakenForLostConnections(): void
    {
        $server = new ClickHouseException('Query failed.', 'http://clickhouse.test:8123/', code: 159);
        $transport = new ConnectionException('Transfer failed.', 'http://clickhouse.test:8123/', code: 28);
        $write = new AmbiguousWriteException('Write completion is unknown.', 'http://clickhouse.test:8123/');

        $this->assertNotInstanceOf(ConnectionException::class, $server);
        $this->assertNotInstanceOf(ClickHouseException::class, $transport);
        $this->assertNotInstanceOf(ClickHouseException::class, $write);
        $this->assertInstanceOf(ConnectionException::class, $write);
    }
}
