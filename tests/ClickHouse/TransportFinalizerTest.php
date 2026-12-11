<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Tests\TestCase;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request as HttpRequest;
use Swoole\Http\Response as HttpResponse;
use Throwable;

use function iterator_to_array;

class TransportFinalizerTest extends TestCase
{
    public function testFinalizationReusesTheJoinedTransportsHandleInTheClosingCoroutine(): void
    {
        $received = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received[] = [$request->server['remote_port'], $request->get, $request->rawContent()];
            $response->end('response');
        }, function (Transport $transport, Endpoint $endpoint) use (&$received): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('query');
            $finalizations = 0;
            $stream = new ChunkStream(
                static fn (Closure $push) => $transport->send(
                    $request,
                    $response,
                    UploadReader::fromChunks([$request->sql]),
                    $transport->prepareSettings(['log_comment' => 'query-only']),
                    $push,
                    'text/plain',
                    null,
                    null,
                ),
                finalizer: function () use ($transport, $response, &$finalizations): void {
                    ++$finalizations;
                    $this->assertFalse($transport->isBusy());
                    $this->assertTrue($response->sent);
                    $this->assertTrue($response->transferCompleted);
                    $closingId = Coroutine::id();
                    $control = new Request('SELECT 2', 'SELECT 2');
                    $controlResponse = new Response('control');
                    $transport->send(
                        $control,
                        $controlResponse,
                        UploadReader::fromChunks([$control->sql]),
                        $transport->prepareSettings(outputFormat: 'TabSeparated'),
                        function (string $chunk) use ($transport, $closingId): bool {
                            $this->assertTrue($transport->isBusy());
                            $this->assertSame($closingId, Coroutine::id());

                            return true;
                        },
                        'text/plain',
                        $transport->getEndpoint()->connectTimeout,
                        null,
                    );
                    $this->assertTrue($controlResponse->transferCompleted);
                    $this->assertFalse($transport->isBusy());
                },
            );

            try {
                $this->assertSame($endpoint, $transport->getEndpoint());
                $this->assertSame([], $received);
                $this->assertSame(['response'], iterator_to_array($stream));
                $stream->close();
                $this->assertSame(1, $finalizations);
                $this->assertCount(2, $received);
                $this->assertSame($received[0][0], $received[1][0]);
                $this->assertSame('query', $received[0][1]['query_id']);
                $this->assertSame('control', $received[1][1]['query_id']);
                $this->assertArrayNotHasKey('log_comment', $received[1][1]);
                $this->assertSame('SELECT 2', $received[1][2]);
            } finally {
                $stream->close();
            }
        });
    }

    public function testOverlappingClosersWaitForTheRealControlTransferAfterAnInterruptedStream(): void
    {
        $releaseMain = new Channel(1);
        $controlEntered = new Channel(1);
        $releaseControl = new Channel(1);
        $outcomes = new Channel(2);
        $requests = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($releaseMain, $controlEntered, $releaseControl, &$requests): void {
            $requests[] = $request->get['query_id'];

            if ($request->get['query_id'] === 'query') {
                $response->write('first');
                $releaseMain->pop(5);
                $response->close();
            } else {
                $controlEntered->push(true, 5);
                $releaseControl->pop(5);
                $response->end('done');
            }
        }, function (Transport $transport) use ($releaseMain, $controlEntered, $releaseControl, $outcomes, &$requests): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('query');
            $finalizations = 0;
            $stream = new ChunkStream(
                static fn (Closure $push) => $transport->send(
                    $request,
                    $response,
                    UploadReader::fromChunks([$request->sql]),
                    $transport->prepareSettings(),
                    $push,
                    'text/plain',
                    null,
                    null,
                ),
                finalizer: function () use ($transport, $request, $response, &$finalizations): void {
                    ++$finalizations;
                    $this->assertFalse($transport->isBusy());
                    $this->assertTrue($response->sent);
                    $this->assertFalse($response->transferCompleted);
                    $transport->send(
                        $request,
                        new Response('control'),
                        UploadReader::fromChunks([$request->sql]),
                        $transport->prepareSettings(outputFormat: 'TabSeparated'),
                        static fn (string $chunk): bool => true,
                        'text/plain',
                        $transport->getEndpoint()->connectTimeout,
                        null,
                    );
                },
            );
            $iterator = $stream->getIterator();
            $closers = [];
            $close = static function () use ($stream, $outcomes): void {
                try {
                    $stream->close();
                    $outcomes->push(true, 5);
                } catch (Throwable $exception) {
                    $outcomes->push($exception, 5);
                }
            };

            try {
                $iterator->rewind();
                $this->assertSame('first', $iterator->current());
                $closers[] = Coroutine::create($close);
                $this->assertTrue($controlEntered->pop(5));
                $this->assertTrue($transport->isBusy());
                $closers[] = Coroutine::create($close);
                $this->assertFalse($outcomes->pop(0.001));
                $releaseControl->push(true, 0);
                $this->assertTrue($outcomes->pop(5));
                $this->assertTrue($outcomes->pop(5));
                $this->assertFalse($transport->isBusy());
                $this->assertSame(1, $finalizations);
                $this->assertSame(['query', 'control'], $requests);
            } finally {
                $releaseMain->close();
                $releaseControl->close();

                foreach ($closers as $closer) {
                    if (Coroutine::exists($closer)) {
                        $this->assertTrue(Coroutine::join([$closer], 5));
                    }
                }

                $stream->close();
            }
        });
    }

    /**
     * Own an ephemeral HTTP peer and join its listener and request handlers.
     *
     * @param Closure(HttpRequest, HttpResponse): void $handler
     * @param Closure(Transport, Endpoint): void $test
     */
    protected function withServer(Closure $handler, Closure $test): void
    {
        $server = new Server('127.0.0.1', 0);
        $handlers = [];
        $server->handle('/', static function (HttpRequest $request, HttpResponse $response) use ($handler, &$handlers): void {
            $handlers[] = Coroutine::id();
            $handler($request, $response);
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        $endpoint = new Endpoint([
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'port' => $server->port,
            'database' => 'analytics',
            'username' => 'test-user',
            'password' => 'test-password',
        ]);
        $transport = new Transport($endpoint);

        try {
            $test($transport, $endpoint);
        } finally {
            $transport->close();
            $server->shutdown();

            foreach ([$serverId, ...$handlers] as $coroutineId) {
                if (Coroutine::exists($coroutineId)) {
                    $this->assertTrue(Coroutine::join([$coroutineId], 5));
                }
            }
        }
    }
}
