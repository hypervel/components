<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Throwable;

use function array_key_last;
use function array_replace;
use function count;
use function iterator_to_array;
use function str_starts_with;

class ConnectionLifecycleTest extends TestCase
{
    #[DataProvider('openingFailures')]
    public function testOpeningFailuresKeepLogicalSqlAndNeverRestartCandidateSelection(string $failure, bool $streaming): void
    {
        $requests = [];
        $this->withServer(static function (Request $request, Response $response) use ($failure, &$requests): void {
            $requests[] = [$request->rawContent(), $request->get];

            if ($failure === 'transport') {
                $response->write('26.11.');
                $response->close();
            } elseif ($failure === 'protocol') {
                $response->end('not a version');
            } else {
                $response->status(403);
                $response->header('X-ClickHouse-Exception-Code', '516');
                $response->end('Code: 516. Authentication failed.');
            }
        }, function (Connection $connection) use ($failure, $streaming, &$requests): void {
            $failed = [];
            $completed = [];
            $hooks = 0;
            $events = new Dispatcher;
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $connection->beforeExecuting(static function () use (&$hooks): void {
                ++$hooks;
            });
            $options = QueryOptions::make()->queryId('logical-query');

            try {
                $streaming
                    ? iterator_to_array($connection->selectStream('SELECT ?', [[1, 2]], options: $options))
                    : $connection->selectResult('SELECT ?', [[1, 2]], options: $options);
                $this->fail('Endpoint initialization must fail before the logical SQL is sent.');
            } catch (QueryException $exception) {
                $this->assertSame('SELECT ?', $exception->getSql());
                $this->assertSame([[1, 2]], $exception->getBindings());
                $this->assertSame("SELECT CAST([CAST('1', 'Int64'), CAST('2', 'Int64')], 'Array(Int64)')", $exception->getRawSql());
                $this->assertSame('logical-query', $exception->queryId);
                $this->assertInstanceOf($failure === 'authentication' ? ClickHouseException::class : ConnectionException::class, $previous = $exception->getPrevious());
                $this->assertSame(match ($failure) {
                    'transport' => CURLE_PARTIAL_FILE, 'protocol' => 0, 'authentication' => 516
                }, $previous->getCode());
                $this->assertSame('SELECT version() FORMAT TabSeparatedRaw', $previous->request->originalSql);
                $this->assertSame($requests[array_key_last($requests)][1]['query_id'], $previous->queryId);
                $this->assertNotSame($exception->queryId, $previous->queryId);
                $this->assertSame($previous->endpoint, $exception->endpoint);
                $this->assertSame('127.0.0.1', $exception->getConnectionDetails()['host']);
                $this->assertSame($connection->getConfig('port'), $exception->getConnectionDetails()['port']);
                $this->assertStringContainsString('Host: 127.0.0.1, Port: ' . $connection->getConfig('port'), $exception->getMessage());
            }

            $this->assertCount($failure === 'transport' ? 2 : 1, $requests);

            foreach ($requests as [$sql, $settings]) {
                $this->assertSame('SELECT version() FORMAT TabSeparatedRaw', $sql);
                $this->assertArrayNotHasKey('database', $settings);
                $this->assertArrayNotHasKey('replace_running_query', $settings);
            }

            $this->assertSame(1, $hooks);
            $this->assertSame(1, $connection->getErrorCount());
            $this->assertCount(1, $failed);
            $this->assertSame([], $completed);
        }, ['read' => [['username' => 'first'], ['username' => 'second']]]);
    }

    /**
     * Cover transport-only failover and terminal protocol/authentication failures.
     */
    public static function openingFailures(): iterable
    {
        foreach (['transport', 'protocol', 'authentication'] as $failure) {
            foreach ([false, true] as $streaming) {
                yield $failure . ($streaming ? ' streamed' : ' buffered') => [$failure, $streaming];
            }
        }
    }

    #[DataProvider('readModes')]
    public function testClientTimeoutDoesNotReplayAndCancelsTheOriginalQuery(bool $streaming): void
    {
        $release = new Channel(1);
        $queries = 0;
        $killed = [];

        try {
            $this->withServer(static function (Request $request, Response $response) use ($release, &$queries, &$killed): void {
                if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                    $response->end("26.11.17.11\n");

                    return;
                }

                if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                    $killed[] = $request->post['param_p0'];
                    $release->push(true, 1);
                    $response->end('');

                    return;
                }

                ++$queries;
                $release->pop(5);
                $response->close();
            }, function (Connection $connection) use ($streaming, &$queries, &$killed): void {
                $connection->enableQueryLog();
                $options = QueryOptions::make()->queryId('timed-out');

                try {
                    $streaming
                        ? iterator_to_array($connection->selectStream('SELECT waiting', options: $options))
                        : $connection->selectResult('SELECT waiting', options: $options);
                    $this->fail('The configured client deadline must terminate the request.');
                } catch (QueryException $exception) {
                    $this->assertInstanceOf(ConnectionException::class, $exception->getPrevious());
                    $this->assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getCode());
                    $this->assertSame('timed-out', $exception->queryId);
                }

                $this->assertSame(1, $queries);
                $this->assertSame(['timed-out'], $killed);
                $this->assertSame(1, $connection->getErrorCount());
                $this->assertSame([], $connection->getQueryLog());
            }, ['timeout' => 0.05]);
        } finally {
            $release->close();
        }
    }

    #[DataProvider('readModes')]
    public function testSessionLossDoesNotReplayAndItsStateClearsBeforeTheNextQuery(bool $streaming): void
    {
        $requests = [];
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                $response->end("26.11.17.11\n");

                return;
            }

            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $response->end('');

                return;
            }

            $requests[] = $request->get;

            if (isset($request->get['session_id'])) {
                $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n");
                $response->close();
            } else {
                $response->end('');
            }
        }, function (Connection $connection) use ($streaming, &$requests): void {
            try {
                $connection->session(static function (Connection $connection) use ($streaming): void {
                    $streaming
                        ? iterator_to_array($connection->selectStream('SELECT session'))
                        : $connection->select('SELECT session');
                });
                $this->fail('Session state must not be recreated by replaying a lost query.');
            } catch (QueryException $exception) {
                $this->assertSame(CURLE_PARTIAL_FILE, $exception->getCode());
            }

            $this->assertCount(1, $requests);
            $this->assertSame('60', $requests[0]['session_timeout']);
            $this->assertArrayNotHasKey('session_check', $requests[0]);
            $this->assertSame(1, $connection->getErrorCount());
            $connection->select('SELECT outside');
            $this->assertCount(2, $requests);
            $this->assertArrayNotHasKey('session_id', $requests[1]);
            $this->assertArrayNotHasKey('session_check', $requests[1]);
        });
    }

    /**
     * Supply both connection read execution paths.
     */
    public static function readModes(): iterable
    {
        yield 'buffered' => [false];
        yield 'streamed' => [true];
    }

    public function testIncompatibleNestedSessionFailsWithoutReplacingItsParent(): void
    {
        $requests = [];
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                $response->end("26.11.17.11\n");

                return;
            }

            $requests[] = $request->get;
            $response->end('');
        }, function (Connection $connection) use (&$requests): void {
            $connection->session(function (Connection $connection): void {
                $connection->select('SELECT before');

                try {
                    $connection->session(static fn (Connection $connection): array => $connection->select('SELECT invalid'), timeout: 30);
                    $this->fail('A nested session cannot replace the active timeout.');
                } catch (InvalidArgumentException $exception) {
                    $this->assertSame('Nested ClickHouse sessions must use the same timeout.', $exception->getMessage());
                }

                $connection->select('SELECT after');
            });
            $connection->select('SELECT outside');
            $this->assertCount(3, $requests);
            $this->assertSame($requests[0]['session_id'], $requests[1]['session_id']);
            $this->assertSame('1', $requests[1]['session_check']);
            $this->assertArrayNotHasKey('session_id', $requests[2]);
            $this->assertSame(0, $connection->getErrorCount());
        });
    }

    public function testResetDuringVersionOpeningJoinsTheProducerAndStopsTheConsumer(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $requests = [];

        try {
            $this->withServer(static function (Request $request, Response $response) use ($entered, $release, &$requests): void {
                $requests[] = $request->rawContent();
                $entered->push(true, 1);
                $release->pop(5);
                $response->close();
            }, function (Connection $connection) use ($entered, $release, &$requests): void {
                $events = new Dispatcher;
                $outcomes = [];

                foreach ([QueryExecuted::class, QueryFailed::class, QueryCompleted::class] as $event) {
                    $events->listen($event, static function (object $event) use (&$outcomes): void {
                        $outcomes[] = $event;
                    });
                }

                $connection->setEventDispatcher($events);
                $stream = $connection->selectStream('SELECT logical');
                $failure = null;
                $consumerId = Coroutine::create(static function () use ($stream, &$failure): void {
                    try {
                        iterator_to_array($stream);
                    } catch (Throwable $exception) {
                        $failure = $exception;
                    }
                });

                try {
                    $this->assertTrue($entered->pop(5));
                    $contexts = (new ReflectionProperty(Connection::class, 'activeStreams'))->getValue($connection);
                    $this->assertCount(1, $contexts);

                    foreach ($contexts as $context => $active) {
                        $producerId = (new ReflectionProperty(ChunkStream::class, 'producerId'))->getValue($context->chunks);
                    }

                    $connection->resetForPool();
                    $this->assertFalse(Coroutine::exists($producerId));

                    if (Coroutine::exists($consumerId)) {
                        $this->assertTrue(Coroutine::join([$consumerId], 5));
                    }

                    $this->assertInstanceOf(StreamClosedException::class, $failure);
                    $this->assertSame(['SELECT version() FORMAT TabSeparatedRaw'], $requests);
                    $this->assertSame([], $outcomes);
                    $this->assertSame(0, $connection->getErrorCount());
                    $this->assertFalse($stream->completed());
                    $this->assertCount(0, $contexts);
                    $this->assertTrue($connection->isReusable());
                } finally {
                    $release->close();
                    $stream->close();

                    if (Coroutine::exists($consumerId)) {
                        $this->assertTrue(Coroutine::join([$consumerId], 5));
                    }
                }
            });
        } finally {
            $entered->close();
            $release->close();
        }
    }

    #[DataProvider('cancellationModes')]
    public function testCanceledResetStillClosesAndJoinsEveryActiveStream(bool $throwException): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $controlRelease = new Channel(1);
        $controls = [];

        try {
            $this->withServer(static function (Request $request, Response $response) use ($entered, $release, $controlRelease, &$controls): void {
                if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                    $response->end("26.11.17.11\n");

                    return;
                }

                if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                    $controls[] = $request->post['param_p0'];

                    if (count($controls) === 1) {
                        $entered->push(true, 1);
                        $controlRelease->pop(5);
                    }

                    $response->end('');

                    return;
                }

                $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");
                $release->pop(5);
                $response->close();
            }, function (Connection $connection) use ($throwException, $entered, $release, $controlRelease, &$controls): void {
                $streams = [];
                $iterators = [];
                $cleanupId = null;
                $failure = null;

                try {
                    foreach (['first', 'second'] as $id) {
                        $stream = $streams[] = $connection->selectStream('SELECT id', options: QueryOptions::make()->queryId($id));
                        $iterator = $iterators[] = $stream->getIterator();
                        $iterator->rewind();
                        $this->assertSame('1', $iterator->current()->id);
                    }

                    $contexts = (new ReflectionProperty(Connection::class, 'activeStreams'))->getValue($connection);
                    $this->assertCount(2, $contexts);
                    $producerIds = [];

                    foreach ($contexts as $context => $active) {
                        $producerIds[] = (new ReflectionProperty(ChunkStream::class, 'producerId'))->getValue($context->chunks);
                    }

                    $cleanupId = Coroutine::create(static function () use ($connection, &$failure): void {
                        try {
                            $connection->resetForPool();
                        } catch (Throwable $exception) {
                            $failure = $exception;
                        }
                    });
                    $this->assertTrue($entered->pop(5));
                    $this->assertTrue(EngineCoroutine::cancelById($cleanupId, $throwException));

                    if (Coroutine::exists($cleanupId)) {
                        $this->assertTrue(Coroutine::join([$cleanupId], 5));
                    }

                    $this->assertInstanceOf(CanceledException::class, $failure);
                    $this->assertSame('first', $controls[0]);

                    foreach ($producerIds as $producerId) {
                        $this->assertFalse(Coroutine::exists($producerId));
                    }

                    foreach ($contexts as $context => $active) {
                        $this->assertTrue($context->closed);
                        $this->assertNull($context->chunks);
                    }

                    foreach ($iterators as $iterator) {
                        try {
                            $iterator->next();
                            $this->fail('No retained stream may resume after a canceled pool reset.');
                        } catch (StreamClosedException) {
                            $this->assertFalse($iterator->valid());
                        }
                    }

                    $this->assertSame(0, $connection->getErrorCount());
                    $this->assertCount(0, $contexts);
                } finally {
                    $release->close();
                    $controlRelease->close();

                    foreach ($streams as $stream) {
                        $stream->close();
                    }

                    if ($cleanupId !== null && Coroutine::exists($cleanupId)) {
                        $this->assertTrue(Coroutine::join([$cleanupId], 5));
                    }
                }
            });
        } finally {
            $entered->close();
            $release->close();
            $controlRelease->close();
        }
    }

    /**
     * Exercise both native coroutine cancellation modes.
     */
    public static function cancellationModes(): iterable
    {
        yield 'return mode' => [false];
        yield 'exception mode' => [true];
    }

    /**
     * Exercise the real connection with a bounded, test-owned HTTP peer.
     *
     * @param Closure(Request, Response): void $handler
     * @param Closure(Connection): void $test
     */
    protected function withServer(Closure $handler, Closure $test, array $overrides = []): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', $handler);
        $config = array_replace([
            'name' => 'analytics',
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'port' => $server->port,
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
            'connect_timeout' => 2.0,
            'timeout' => 5.0,
        ], $overrides);
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        );
        $serverId = Coroutine::create(static fn (): bool => $server->start());

        try {
            $test($connection);
        } finally {
            try {
                $connection->disconnect();
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }
}
