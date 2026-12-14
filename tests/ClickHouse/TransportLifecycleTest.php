<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request as HttpRequest;
use Swoole\Http\Response as HttpResponse;
use Throwable;
use WeakReference;

use function array_keys;
use function array_replace;
use function base64_encode;
use function count;
use function hrtime;
use function implode;
use function iterator_to_array;

class TransportLifecycleTest extends TestCase
{
    public function testVersionValidationIsCachedAndItsHandleIsReusedWithoutLeakingProbeState(): void
    {
        $received = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received[] = [
                'method' => $request->server['request_method'],
                'path' => $request->server['request_uri'],
                'port' => $request->server['remote_port'],
                'query' => $request->get,
                'headers' => $request->header,
                'body' => $request->rawContent(),
            ];
            $response->end(count($received) === 1 ? "26.11.17.11\n" : 'response');
        }, function (TransportLifecycleTestTransport $transport) use (&$received): void {
            $this->assertTrue($transport->ping());
            $this->assertFalse($transport->hasIdleHandle());
            $this->assertSame([], $received);

            $transport->open($this->deadline());
            $this->assertSame('26.11.17.11', $transport->getServerVersion());
            $this->assertTrue($transport->hasIdleHandle());
            $transport->open($this->deadline(-1));
            $this->assertCount(1, $received);

            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('ordinary-query');
            $upload = UploadReader::fromChunks([$request->sql]);
            $requestReference = WeakReference::create($request);
            $responseReference = WeakReference::create($response);
            $uploadReference = WeakReference::create($upload);
            $stream = new ChunkStream(static fn (Closure $push) => $transport->send(
                $request,
                $response,
                $upload,
                $transport->prepareSettings(),
                $push,
                'text/plain',
                null,
                null,
            ));
            $this->assertSame('response', implode('', iterator_to_array($stream)));
            unset($stream, $request, $response, $upload);
            $this->assertNull($requestReference->get());
            $this->assertNull($responseReference->get());
            $this->assertNull($uploadReference->get());
            $this->assertTrue($transport->ping());
            $this->assertFalse($transport->isBusy());
            $this->assertCount(3, $received);
            $this->assertSame($received[0]['port'], $received[1]['port']);
            $this->assertSame($received[0]['port'], $received[2]['port']);
            $this->assertSame('POST', $received[0]['method']);
            $this->assertSame('SELECT version() FORMAT TabSeparatedRaw', $received[0]['body']);
            $this->assertSame(['query_id', 'http_write_exception_in_output_format'], array_keys($received[0]['query']));
            $this->assertNotEmpty($received[0]['query']['query_id']);
            $this->assertSame('0', $received[0]['query']['http_write_exception_in_output_format']);
            $this->assertSame('TabSeparatedRaw', $received[0]['headers']['x-clickhouse-format']);
            $this->assertSame('Basic ' . base64_encode('test-user:test-password'), $received[0]['headers']['authorization']);
            $this->assertArrayNotHasKey('content-encoding', $received[0]['headers']);
            $this->assertArrayNotHasKey('x-clickhouse-format', $received[1]['headers']);
            $this->assertSame('private-setting', $received[1]['query']['log_comment']);
            $this->assertSame('GET', $received[2]['method']);
            $this->assertSame('/ping', $received[2]['path']);
            $this->assertNull($received[2]['query']);
            $this->assertSame('', $received[2]['body']);
            $this->assertArrayNotHasKey('x-clickhouse-format', $received[2]['headers']);
            $this->assertArrayNotHasKey('content-type', $received[2]['headers']);
        }, ['settings' => ['log_comment' => 'private-setting']]);
    }

    #[DataProvider('unsupportedVersions')]
    public function testUnsupportedVersionsIdentifyTheEndpointAndAreNotRetained(string $version): void
    {
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($version): void {
            $response->end($version . "\n");
        }, function (TransportLifecycleTestTransport $transport, Endpoint $endpoint) use ($version): void {
            try {
                $transport->open($this->deadline());
                $this->fail('An unsupported endpoint must not be accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame("ClickHouse endpoint [{$endpoint->url()}] runs version [{$version}]; version 26.11 or later is required.", $exception->getMessage());
                $this->assertStringNotContainsString('test-password', $exception->getMessage());
            }

            $this->assertFalse($transport->hasIdleHandle());
            $this->assertFalse($transport->isBusy());
        });
    }

    /**
     * Supply versions below the supported server baseline.
     */
    public static function unsupportedVersions(): iterable
    {
        yield ['26.10.28.11'];
        yield ['26.8.2.7'];
        yield ['25.8.9.20'];
    }

    #[DataProvider('malformedVersions')]
    public function testMalformedVersionsAreSafeTerminalFailuresAndAreNotCached(string $body): void
    {
        $ports = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($body, &$ports): void {
            $ports[] = $request->server['remote_port'];
            $response->end(count($ports) === 1 ? $body : "26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport, Endpoint $endpoint) use (&$ports): void {
            try {
                $transport->open($this->deadline());
                $this->fail('A malformed version response must not be accepted.');
            } catch (ConnectionException $exception) {
                $this->assertSame('The ClickHouse endpoint returned a malformed version response.', $exception->getMessage());
                $this->assertSame(0, $exception->getCode());
                $this->assertSame($endpoint->url(), $exception->endpoint);
            }

            $this->assertFalse($transport->hasIdleHandle());
            $this->assertFalse($transport->isBusy());
            $transport->open($this->deadline());
            $this->assertSame('26.11.17.11', $transport->getServerVersion());
            $this->assertCount(2, $ports);
            $this->assertNotSame($ports[0], $ports[1]);
        });
    }

    /**
     * Supply responses that cannot identify a server version.
     */
    public static function malformedVersions(): iterable
    {
        yield 'unrelated service' => ['private-response-body'];
        yield 'missing component' => ['26.11.17'];
        yield 'extra data' => ["26.11.17.11\nprivate-row"];
        yield 'empty' => [''];
    }

    public function testAuthenticationFailuresRemainServerFailuresDuringOpening(): void
    {
        $this->withServer(static function (HttpRequest $request, HttpResponse $response): void {
            $response->status(401);
            $response->header('X-ClickHouse-Exception-Code', '516');
            $response->end('Code: 516. DB::Exception: private-user authentication failed.');
        }, function (TransportLifecycleTestTransport $transport): void {
            try {
                $transport->open($this->deadline());
                $this->fail('Authentication must fail through the server exception boundary.');
            } catch (ClickHouseException $exception) {
                $this->assertSame(516, $exception->getCode());
                $this->assertSame('ClickHouse authentication failed.', $exception->getMessage());
            }

            $this->assertFalse($transport->hasIdleHandle());
            $this->assertFalse($transport->isBusy());
        });
    }

    public function testExpiredOpeningDeadlinesDoNotSendTheProbe(): void
    {
        $requests = 0;
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$requests): void {
            ++$requests;
            $response->end("26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport) use (&$requests): void {
            try {
                $transport->open($this->deadline(-1));
                $this->fail('An expired establishment deadline must prevent the probe.');
            } catch (ConnectionException $exception) {
                $this->assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getCode());
            }

            $this->assertSame(0, $requests);
            $this->assertFalse($transport->hasIdleHandle());
            $this->assertFalse($transport->isBusy());
        });
    }

    public function testTheOpeningDeadlineAlsoBoundsAnEstablishedConnectionWaitingForItsResponse(): void
    {
        $release = new Channel(1);
        $received = false;
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($release, &$received): void {
            $received = true;
            $release->pop(5);
            $response->end("26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport) use ($release, &$received): void {
            try {
                $transport->open($this->deadline(0.1));
                $this->fail('The version response must not outlive the establishment deadline.');
            } catch (ConnectionException $exception) {
                $this->assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getCode());
                $this->assertTrue($received);
                $this->assertFalse($transport->hasIdleHandle());
                $this->assertFalse($transport->isBusy());
            } finally {
                $release->push(true, 0);
            }
        });
    }

    #[DataProvider('cancellationModes')]
    public function testOpeningAndPingPreserveCancellationAndDiscardTheirHandles(bool $ping, bool $throwException): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($ping, $entered, $release): void {
            if (! $ping || $request->server['request_uri'] === '/ping') {
                $entered->push(true, 5);
                $release->pop(5);
            }

            $response->end("26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport) use ($ping, $throwException, $entered, $release): void {
            if ($ping) {
                $transport->open($this->deadline());
            }

            $failure = null;
            $returned = false;
            $clientId = Coroutine::create(function () use ($transport, $ping, &$failure, &$returned): void {
                try {
                    $ping ? $transport->ping() : $transport->open($this->deadline());
                    $returned = true;
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            try {
                $this->assertTrue($entered->pop(5));
                $this->assertTrue(EngineCoroutine::cancelById($clientId, $throwException));

                if (Coroutine::exists($clientId)) {
                    $this->assertTrue(Coroutine::join([$clientId], 5));
                }

                $this->assertFalse($returned);
                $this->assertInstanceOf(CanceledException::class, $failure);
                $this->assertFalse($transport->hasIdleHandle());
                $this->assertFalse($transport->isBusy());
            } finally {
                $release->push(true, 0);

                if (Coroutine::exists($clientId)) {
                    EngineCoroutine::cancelById($clientId, true);
                    $this->assertTrue(Coroutine::join([$clientId], 5));
                }
            }
        });
    }

    /**
     * Exercise both native cancellation modes at each lifecycle boundary.
     */
    public static function cancellationModes(): iterable
    {
        yield 'probe return mode' => [false, false];
        yield 'probe exception mode' => [false, true];
        yield 'ping return mode' => [true, false];
        yield 'ping exception mode' => [true, true];
    }

    public function testClosingTheContextJoinsAnAttemptStillOpeningItsEndpoint(): void
    {
        $entered = new Channel(1);
        $release = new Channel(1);
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($entered, $release): void {
            $entered->push(true, 5);
            $release->pop(5);
            $response->end("26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport) use ($entered, $release): void {
            $context = new StreamContext(new Response('query'));
            $producerId = null;
            $failure = null;
            $context->chunks = new ChunkStream(function (Closure $push) use ($transport, &$producerId): void {
                $producerId = Coroutine::id();
                $transport->open($this->deadline());
                $push('opened');
            });
            $consumerId = Coroutine::create(static function () use ($context, &$failure): void {
                try {
                    iterator_to_array($context->chunks);
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            try {
                $this->assertTrue($entered->pop(5));
                $this->assertTrue($transport->isBusy());
                $context->close();
                $this->assertFalse(Coroutine::exists($producerId));
                $this->assertFalse($transport->isBusy());
                $this->assertFalse($transport->hasIdleHandle());
                $this->assertNull($context->chunks);
                $this->assertTrue($context->closed);

                if (Coroutine::exists($consumerId)) {
                    $this->assertTrue(Coroutine::join([$consumerId], 5));
                }

                $this->assertInstanceOf(StreamClosedException::class, $failure);
            } finally {
                $release->push(true, 0);
                $context->close();

                if (Coroutine::exists($consumerId)) {
                    $this->assertTrue(Coroutine::join([$consumerId], 5));
                }
            }
        });
    }

    public function testAnUnhealthyHeartbeatDiscardsItsHandleAndAClosedTransportCannotPing(): void
    {
        $healthy = false;
        $pings = 0;
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$healthy, &$pings): void {
            if ($request->server['request_uri'] === '/ping') {
                ++$pings;
                $response->status($healthy ? 200 : 503);
            }

            $response->end("26.11.17.11\n");
        }, function (TransportLifecycleTestTransport $transport) use (&$healthy, &$pings): void {
            $transport->open($this->deadline());
            $this->assertTrue($transport->hasIdleHandle());
            $this->assertFalse($transport->ping());
            $this->assertFalse($transport->hasIdleHandle());
            $this->assertFalse($transport->isBusy());
            $this->assertFalse($transport->ping());
            $this->assertSame(2, $pings);
            $healthy = true;
            $this->assertTrue($transport->ping());
            $this->assertTrue($transport->hasIdleHandle());
            $this->assertSame(3, $pings);
            $transport->close();
            $this->assertFalse($transport->ping());
            $this->assertSame(3, $pings);
        });
    }

    public function testPingingAnOccupiedTransportDoesNotDisplaceItsPrimaryHandle(): void
    {
        $release = new Channel(1);
        $ports = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($release, &$ports): void {
            $ports[] = $request->server['remote_port'];

            if (($request->get['query_id'] ?? null) === 'active-stream') {
                $response->write('first');
                $release->pop(5);
                $response->end('last');
            } else {
                $response->end("26.11.17.11\n");
            }
        }, function (TransportLifecycleTestTransport $transport) use ($release, &$ports): void {
            $transport->open($this->deadline());
            $request = new Request('SELECT 1', 'SELECT 1');
            $stream = new ChunkStream(static fn (Closure $push) => $transport->send(
                $request,
                new Response('active-stream'),
                UploadReader::fromChunks([$request->sql]),
                $transport->prepareSettings(),
                $push,
                'text/plain',
                null,
                null,
            ));
            $iterator = $stream->getIterator();

            try {
                $iterator->rewind();
                $this->assertSame('first', $iterator->current());
                $this->assertTrue($transport->ping());
                $this->assertTrue($transport->isBusy());
                $this->assertFalse($transport->hasIdleHandle());
                $release->push(true, 0);
                $iterator->next();
                $this->assertSame('last', $iterator->current());
                $iterator->next();
                $this->assertFalse($iterator->valid());
                $this->assertTrue($transport->ping());
                $this->assertCount(4, $ports);
                $this->assertSame($ports[0], $ports[1]);
                $this->assertNotSame($ports[1], $ports[2]);
                $this->assertSame($ports[0], $ports[3]);
            } finally {
                $release->push(true, 0);
                $stream->close();
            }
        });
    }

    /**
     * Run an isolated HTTP peer with no external services or shared ports.
     *
     * @param Closure(HttpRequest, HttpResponse): void $handler
     * @param Closure(TransportLifecycleTestTransport, Endpoint): void $test
     */
    protected function withServer(Closure $handler, Closure $test, array $config = []): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', $handler);
        $server->handle('/ping', $handler);
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        $endpoint = new Endpoint(array_replace([
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'port' => $server->port,
            'database' => 'analytics',
            'username' => 'test-user',
            'password' => 'test-password',
        ], $config));
        $transport = new TransportLifecycleTestTransport($endpoint);

        try {
            $test($transport, $endpoint);
        } finally {
            $transport->close();
            $server->shutdown();

            if (Coroutine::exists($serverId)) {
                $this->assertTrue(Coroutine::join([$serverId], 5));
            }
        }
    }

    /**
     * Calculate a monotonic deadline for a lifecycle operation.
     */
    protected function deadline(float $seconds = 5): float
    {
        return hrtime(true) / 1_000_000_000 + $seconds;
    }
}

class TransportLifecycleTestTransport extends Transport
{
    /**
     * Determine whether the transport retained an idle handle.
     */
    public function hasIdleHandle(): bool
    {
        return $this->handle !== null;
    }
}
