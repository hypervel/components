<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Exceptions\Renderer;

use Hypervel\Database\Connection;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Foundation\Exceptions\Renderer\Exception;
use Hypervel\Foundation\Exceptions\Renderer\Listener;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Support\Redactor;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;

use function json_decode;

class ExceptionTest extends TestCase
{
    use VerifiesDoubles;

    public function testRequestAndRouteParametersKeepJsonEscapes(): void
    {
        $request = Request::create('/', 'POST', ['code' => '123456', 'name' => 'a"b\c']);
        $route = new Route('POST', '/', fn () => null);
        $route->bind($request);
        $route->setParameter('pin', '1234');
        $route->setParameter('name', 'a"b\c');
        $request->setRouteResolver(fn () => $route);

        $exception = new Exception(
            FlattenException::createFromThrowable(new RuntimeException),
            $request,
            new Listener,
            __DIR__,
            __DIR__ . '/vendor',
            new Redactor(['pin']),
        );

        $this->assertSame(['code' => 'REDACTED', 'name' => 'a"b\c'], json_decode($exception->requestBody(), true));
        $this->assertSame(['pin' => 'REDACTED', 'name' => 'a"b\c'], json_decode($exception->applicationRouteParametersContext(), true));
    }

    public function testApplicationQueriesKeepPlaceholders(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')->returns(null);
        $connection->expects('prepareBindings')->never();

        $listener = new Listener;
        $listener->onQueryExecuted(new QueryExecuted(
            'select * from t where a = ? and b = ? and c = ? and d = ? and e = ?',
            ['$1 off?', 'next \1', 7, 1.234567890123456, null],
            null,
            $connection,
        ));

        $exception = new Exception(
            FlattenException::createFromThrowable(new RuntimeException('Example exception.')),
            Request::create('/'),
            $listener,
            __DIR__,
            __DIR__ . '/vendor',
            new Redactor,
        );

        $this->assertSame([[
            'connectionName' => null,
            'time' => null,
            'sql' => 'select * from t where a = ? and b = ? and c = ? and d = ? and e = ?',
        ]], $exception->applicationQueries());
    }
}
