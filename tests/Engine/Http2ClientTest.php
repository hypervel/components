<?php

declare(strict_types=1);

namespace Hypervel\Tests\Engine;

use Hypervel\Contracts\Engine\Http\V2\ClientInterface;
use Hypervel\Engine\Exceptions\Http2StreamException;
use Hypervel\Engine\Exceptions\Http2StreamFailure;
use Hypervel\Engine\Exceptions\HttpClientException;
use Hypervel\Engine\Http\V2\Client;
use Hypervel\Engine\Http\V2\ClientFactory;
use Hypervel\Engine\Http\V2\Request;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Swoole\Coroutine\Http2\Client as NativeClient;
use Swoole\Coroutine\Http2\Client\Exception as NativeHttp2Exception;
use Swoole\Coroutine\Socket;
use Swoole\Http2\Request as NativeRequest;
use Swoole\Http2\Response as NativeResponse;

use function method_exists;
use function str_repeat;

class Http2ClientTest extends TestCase
{
    public function testConstructionRejectsAFailedConnection(): void
    {
        // Bind without listening so the connection is refused on every Swoole version.
        $socket = new Socket(AF_INET, SOCK_STREAM, 0);

        try {
            $this->assertTrue($socket->bind('127.0.0.1', 0));
            $this->expectException(HttpClientException::class);

            new Client('127.0.0.1', $socket->getsockname()['port']);
        } finally {
            $socket->close();
        }
    }

    public function testConstructionWrapsNativeHttp2Exceptions(): void
    {
        try {
            new Client('');
            $this->fail('Expected native construction to fail.');
        } catch (HttpClientException $exception) {
            $previous = $exception->getPrevious();

            $this->assertInstanceOf(NativeHttp2Exception::class, $previous);
            $this->assertSame($previous->getMessage(), $exception->getMessage());
            $this->assertSame($previous->getCode(), $exception->getCode());
            $this->assertStringContainsStringIgnoringCase('host is empty', $exception->getMessage());
        }
    }

    public function testRequestPipelineAndResponseReadFlagsAreIndependent(): void
    {
        $request = new Request(pipeline: true, usePipelineRead: false);

        $this->assertTrue($request->isPipeline());
        $this->assertFalse($request->usesPipelineRead());

        $request->setPipeline(false);
        $request->setUsePipelineRead(true);

        $this->assertFalse($request->isPipeline());
        $this->assertTrue($request->usesPipelineRead());
    }

    public function testSendCopiesIndependentPipelineFlagsToTheNativeRequest(): void
    {
        $native = new Http2ClientTestNativeClient;
        $client = Http2ClientTestClient::fromNative($native);

        $client->send(new Request(
            path: '/example',
            method: 'POST',
            body: 'body',
            headers: ['x-test' => 'value'],
            pipeline: false,
            usePipelineRead: true,
        ));

        $this->assertNotNull($native->lastRequest);
        $this->assertSame('/example', $native->lastRequest->path);
        $this->assertSame('POST', $native->lastRequest->method);
        $this->assertSame('body', $native->lastRequest->data);
        $this->assertSame(['x-test' => 'value'], $native->lastRequest->headers);
        $this->assertFalse($native->lastRequest->pipeline);
        $this->assertTrue($native->lastRequest->usePipelineRead);
    }

    public function testSendAndWriteApplyTheirOperationWriteTimeout(): void
    {
        $native = new Http2ClientTestNativeClient;
        $client = Http2ClientTestClient::fromNative($native);

        $client->send(new Request, 0.125);
        $client->write(1, 'frame', true, 0.25);

        $this->assertSame([
            ['write_timeout' => 0.125],
            ['write_timeout' => 0.25],
        ], $native->appliedSettings);
    }

    public function testSendAndWriteDoNotMutateSettingsWithoutAnOperationTimeout(): void
    {
        $native = new Http2ClientTestNativeClient;
        $client = Http2ClientTestClient::fromNative($native);

        $client->send(new Request);
        $client->write(1, 'frame');

        $this->assertSame([], $native->appliedSettings);
    }

    public function testFailedOperationTimeoutConfigurationBecomesAnHttpClientException(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->setResult = false;
        $native->errCode = 22;
        $native->errMsg = 'invalid write timeout';
        $client = Http2ClientTestClient::fromNative($native);

        $this->expectExceptionObject(new HttpClientException('invalid write timeout', 22));

        $client->send(new Request, 0.1);
    }

    #[DataProvider('invalidOperationWriteTimeoutProvider')]
    public function testOperationWriteTimeoutMustBePositiveAndFinite(float $timeout): void
    {
        $client = Http2ClientTestClient::fromNative(new Http2ClientTestNativeClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('positive finite');

        $client->send(new Request, $timeout);
    }

    public static function invalidOperationWriteTimeoutProvider(): array
    {
        return [
            'zero' => [0.0],
            'negative' => [-1.0],
            'infinite' => [INF],
            'not a number' => [NAN],
        ];
    }

    public function testResponseRetainsWhetherTheNativeEventEndsTheStream(): void
    {
        $this->assertFalse((new Response(1, 200, [], 'body', true))->isEndStream());
        $this->assertTrue((new Response(1, 200, [], 'body', false))->isEndStream());

        $nativeResponse = new NativeResponse;
        $nativeResponse->streamId = 3;
        $nativeResponse->statusCode = 200;
        $nativeResponse->headers = ['x-test' => 'value'];
        $nativeResponse->data = 'body';
        $nativeResponse->pipeline = true;
        $native = new Http2ClientTestNativeClient;
        $native->receiveResult = $nativeResponse;
        $response = Http2ClientTestClient::fromNative($native)->recv();

        $this->assertNotNull($response);
        $this->assertSame(3, $response->getStreamId());
        $this->assertFalse($response->isEndStream());
        $this->assertTrue($response->hasHeaders());
    }

    public function testResponseDistinguishesAbsentAndEmptyHeaderBlocks(): void
    {
        $this->assertFalse((new Response(1, SWOOLE_HTTP_CLIENT_ESTATUS_SERVER_RESET, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM))->hasHeaders());
        $this->assertTrue((new Response(1, SWOOLE_HTTP_CLIENT_ESTATUS_SERVER_RESET, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: true))->hasHeaders());
        $this->assertTrue((new Response(1, 200, [], '', false))->hasHeaders());
        $this->assertFalse((new Response(1, 0, [], 'chunk', true))->hasHeaders());

        $native = new Http2ClientTestNativeClient;
        $withoutHeaders = new NativeResponse;
        $withoutHeaders->streamId = 1;
        $withoutHeaders->statusCode = SWOOLE_HTTP_CLIENT_ESTATUS_SERVER_RESET;
        $withoutHeaders->errCode = SWOOLE_HTTP2_ERROR_REFUSED_STREAM;
        $withoutHeaders->headers = null;
        $withoutHeaders->pipeline = false;
        $native->receiveResult = $withoutHeaders;

        $response = Http2ClientTestClient::fromNative($native)->recv();
        $this->assertNotNull($response);
        $this->assertFalse($response->hasHeaders());
        $this->assertSame([], $response->getHeaders());

        $statusOnlyHeaders = new NativeResponse;
        $statusOnlyHeaders->streamId = 3;
        $statusOnlyHeaders->statusCode = SWOOLE_HTTP_CLIENT_ESTATUS_SERVER_RESET;
        $statusOnlyHeaders->errCode = SWOOLE_HTTP2_ERROR_REFUSED_STREAM;
        $statusOnlyHeaders->headers = [];
        $statusOnlyHeaders->pipeline = false;
        $native->receiveResult = $statusOnlyHeaders;

        $response = Http2ClientTestClient::fromNative($native)->recv();
        $this->assertNotNull($response);
        $this->assertTrue($response->hasHeaders());
        $this->assertSame([], $response->getHeaders());
    }

    public function testReceiveTimeoutReturnsNullOnlyWhileConnectedAndOtherFailuresThrow(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->errCode = SOCKET_ETIMEDOUT;
        $native->errMsg = 'timed out';
        $client = Http2ClientTestClient::fromNative($native);

        $this->assertNull($client->recv(0.1));

        $native->connected = false;
        $native->errMsg = 'HTTP/2 GOAWAY drain timed out';

        try {
            $client->recv(0.1);
            $this->fail('Expected a disconnected timeout to throw.');
        } catch (HttpClientException $exception) {
            $this->assertSame(SOCKET_ETIMEDOUT, $exception->getCode());
            $this->assertSame('HTTP/2 GOAWAY drain timed out', $exception->getMessage());
        }

        $native->connected = true;
        $native->errCode = 111;
        $native->errMsg = 'connection refused';

        try {
            $client->recv(0.1);
            $this->fail('Expected a non-timeout receive failure.');
        } catch (HttpClientException $exception) {
            $this->assertSame(111, $exception->getCode());
            $this->assertSame('connection refused', $exception->getMessage());
        }
    }

    public function testSendAndWriteClassifyStreamAndDisconnectFailures(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->sendResult = false;
        $native->serverLastStreamId = 1;
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->send(new Request);
            $this->fail('Expected a draining admission rejection.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::Draining, $exception->reason);
            $this->assertNull($exception->streamId);
        }

        $native = new Http2ClientTestNativeClient;
        $native->sendResult = false;
        $native->errCode = SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS;
        $native->errMsg = 'HTTP/2 peer concurrent stream limit reached';
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->send(new Request);
            $this->fail('Expected a stream limit rejection.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::StreamLimitReached, $exception->reason);
            $this->assertNull($exception->streamId);
            $this->assertSame(SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS, $exception->getCode());
        }

        $native = new Http2ClientTestNativeClient;
        $native->sendResult = false;
        $native->sendStreamIncrement = 2;
        $native->currentStreamId = 3;
        $native->streamOpen = false;
        $native->errCode = SWOOLE_ERROR_HTTP2_STREAM_NOT_FOUND;
        $native->errMsg = 'HTTP/2 upload stream is closed';
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->send(new Request);
            $this->fail('Expected a closed stream exception with the reserved ID.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::StreamClosed, $exception->reason);
            $this->assertSame(3, $exception->streamId);
        }

        $native = new Http2ClientTestNativeClient;
        $native->sendResult = false;
        $native->sendStreamIncrement = 4;
        $native->currentStreamId = 3;
        $native->streamOpen = false;
        $native->serverLastStreamId = 1;
        $native->errCode = SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS;
        $native->errMsg = 'ambiguous concurrent send';
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->send(new Request);
            $this->fail('Expected an ambiguous multi-stream increment to fall back to HttpClientException.');
        } catch (HttpClientException $exception) {
            $this->assertNotInstanceOf(Http2StreamException::class, $exception);
        }

        $native = new Http2ClientTestNativeClient;
        $native->sendResult = false;
        $native->sendStreamIncrement = 2;
        $native->currentStreamId = 5;
        $native->connectedAfterSend = false;
        $native->errCode = 104;
        $native->errMsg = 'connection reset';
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->send(new Request);
            $this->fail('Expected a disconnect exception preserving the reserved stream ID.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::Disconnected, $exception->reason);
            $this->assertSame(5, $exception->streamId);
            $this->assertSame(104, $exception->getCode());
        }

        $native = new Http2ClientTestNativeClient;
        $native->writeResult = false;
        $native->streamOpen = false;
        $native->errCode = SWOOLE_ERROR_HTTP2_STREAM_NOT_FOUND;
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->write(7, 'frame');
            $this->fail('Expected a closed stream write failure.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::StreamClosed, $exception->reason);
            $this->assertSame(7, $exception->streamId);
        }

        $native = new Http2ClientTestNativeClient;
        $native->writeResult = false;
        $native->connected = false;
        $native->errCode = 104;
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->write(7, 'frame');
            $this->fail('Expected a disconnected write failure.');
        } catch (Http2StreamException $exception) {
            $this->assertSame(Http2StreamFailure::Disconnected, $exception->reason);
            $this->assertSame(7, $exception->streamId);
        }
    }

    public function testWriteFalseOnAnOpenStreamBecomesPlainHttpClientException(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->writeResult = false;
        $native->streamOpen = true;
        $native->errCode = 32;
        $native->errMsg = 'broken pipe';
        $client = Http2ClientTestClient::fromNative($native);

        try {
            $client->write(1, 'frame');
            $this->fail('Expected a plain HttpClientException.');
        } catch (HttpClientException $exception) {
            $this->assertNotInstanceOf(Http2StreamException::class, $exception);
            $this->assertSame('broken pipe', $exception->getMessage());
            $this->assertSame(32, $exception->getCode());
        }
    }

    public function testFailedSendDisconnectsTheClient(): void
    {
        // Nothing accepts or reads the connection, so the request body fills both socket buffers.
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $client = null;

        try {
            $this->assertTrue($server->setOption(SOL_SOCKET, SO_RCVBUF, 64 * 1024));
            $this->assertTrue($server->bind('127.0.0.1', 0));
            $this->assertTrue($server->listen());
            $client = new Client('127.0.0.1', $server->getsockname()['port'], settings: ['socket_buffer_size' => 64 * 1024]);

            try {
                $client->send(new Request(method: 'POST', body: str_repeat('a', 1024 * 1024)), 0.1);
                $this->fail('Expected the stalled send to time out.');
            } catch (HttpClientException $exception) {
                $this->assertSame(SOCKET_ETIMEDOUT, $exception->getCode());
            }

            $this->assertFalse($client->isConnected());
        } finally {
            try {
                $client?->close();
            } finally {
                $server->close();
            }
        }
    }

    public function testReceiveAcknowledgesServerPingsWithTheirPayload(): void
    {
        $this->withLoopbackClient(function (Client $client, Socket $connection): void {
            // An empty SETTINGS frame, then a PING carrying "ABCDEFGH".
            $connection->sendAll("\0\0\0\x04\0\0\0\0\0\0\0\x08\x06\0\0\0\0\0ABCDEFGH");

            $this->assertNull($client->recv(0.1));
            $client->close();
            $this->assertStringContainsString("\0\0\x08\x06\x01\0\0\0\0ABCDEFGH", $connection->recvAll(65535, 1));
        });
    }

    public function testReceiveParsesHeaderBlocksSplitAcrossContinuationFrames(): void
    {
        $this->withLoopbackClient(function (Client $client, Socket $connection): void {
            $streamId = $client->send(new Request);

            // Servers split header blocks larger than the client's 16 KB max frame size into CONTINUATION frames.
            // An empty SETTINGS frame, then ":status: 200" and "x-a: b" split mid-field across HEADERS and CONTINUATION.
            $connection->sendAll(
                "\0\0\0\x04\0\0\0\0\0"
                . "\0\0\x04\x01\x01\0\0\0\x01\x88\0\x03x"
                . "\0\0\x04\x09\x04\0\0\0\x01-a\x01b"
            );

            $response = $client->recv(1);

            $this->assertNotNull($response);
            $this->assertSame($streamId, $response->getStreamId());
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(['x-a' => 'b'], $response->getHeaders());
        });
    }

    public function testExposesNormalizedStreamExistenceAndDrainingState(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->streamOpen = true;
        $client = Http2ClientTestClient::fromNative($native);

        $this->assertTrue($client->isStreamOpen(3));
        $this->assertFalse($client->isDraining());

        $native->serverLastStreamId = 1;
        $this->assertTrue($client->isDraining());

        $native->connected = false;
        $this->assertFalse($client->isDraining());

        $native->streamOpen = false;

        $this->assertFalse($client->isStreamOpen(3));
    }

    public function testLoopbackPreservesHeaderPresenceOnResetAndGoawayDraining(): void
    {
        $this->withLoopbackClient(function (Client $client, Socket $connection): void {
            $firstStreamId = $client->send(new Request);
            $secondStreamId = $client->send(new Request);
            $thirdStreamId = $client->send(new Request);

            // Empty SETTINGS, stream 3 :status: 200-only HEADERS + REFUSED_STREAM,
            // and GOAWAY(NO_ERROR, last=1) refusing stream 5 without headers while keeping stream 1 open.
            $connection->sendAll(
                "\0\0\0\x04\0\0\0\0\0"
                . "\0\0\x01\x01\x04\0\0\0\x03\x88"
                . "\0\0\x04\x03\x00\0\0\0\x03\0\0\0\x07"
                . "\0\0\x08\x07\x00\0\0\0\x00\0\0\0\x01\0\0\0\x00"
            );

            $statusOnlyReset = $client->recv(1);
            $goawayRefusal = $client->recv(1);

            $this->assertNotNull($statusOnlyReset);
            $this->assertSame($secondStreamId, $statusOnlyReset->getStreamId());
            $this->assertSame(SWOOLE_HTTP2_ERROR_REFUSED_STREAM, $statusOnlyReset->getResetCode());
            $this->assertTrue($statusOnlyReset->hasHeaders());
            $this->assertSame([], $statusOnlyReset->getHeaders());

            $this->assertNotNull($goawayRefusal);
            $this->assertSame($thirdStreamId, $goawayRefusal->getStreamId());
            $this->assertSame(SWOOLE_HTTP2_ERROR_REFUSED_STREAM, $goawayRefusal->getResetCode());
            $this->assertFalse($goawayRefusal->hasHeaders());
            $this->assertSame([], $goawayRefusal->getHeaders());

            $this->assertTrue($client->isConnected());
            $this->assertTrue($client->isDraining());
            $this->assertTrue($client->isStreamOpen($firstStreamId));
        });
    }

    public function testCloseIsVoidAndIdempotent(): void
    {
        $native = new Http2ClientTestNativeClient;
        $client = Http2ClientTestClient::fromNative($native);

        $client->close();
        $client->close();

        $this->assertSame(1, $native->closeCalls);
        $this->assertFalse($client->isConnected());
    }

    public function testActiveCloseFailureThrows(): void
    {
        $native = new Http2ClientTestNativeClient;
        $native->closeResult = false;
        $native->errCode = 5;
        $native->errMsg = 'close failed';

        $this->expectExceptionObject(new HttpClientException('close failed', 5));

        Http2ClientTestClient::fromNative($native)->close();
    }

    public function testWrapsNativeOperationExceptionsWithTheirCause(): void
    {
        foreach (['send', 'recv', 'write', 'stream', 'close'] as $operation) {
            $native = new Http2ClientTestNativeClient;
            $cause = new NativeHttp2Exception("{$operation} failed", 91);
            $native->exceptionOperation = $operation;
            $native->operationException = $cause;
            $client = Http2ClientTestClient::fromNative($native);

            try {
                match ($operation) {
                    'send' => $client->send(new Request),
                    'recv' => $client->recv(),
                    'write' => $client->write(1, 'frame'),
                    'stream' => $client->isStreamOpen(1),
                    'close' => $client->close(),
                };
                $this->fail("Expected native {$operation} failure to be wrapped.");
            } catch (HttpClientException $exception) {
                $this->assertSame("{$operation} failed", $exception->getMessage());
                $this->assertSame(91, $exception->getCode());
                $this->assertSame($cause, $exception->getPrevious());
            }
        }
    }

    public function testContractsAndConcreteClientOmitPostConnectSettingsAndPing(): void
    {
        foreach ([ClientInterface::class, Client::class] as $class) {
            $this->assertFalse(method_exists($class, 'set'));
            $this->assertFalse(method_exists($class, 'ping'));
        }

        $factoryMethod = (new ReflectionClass(ClientFactory::class))->getMethod('make');

        $this->assertCount(4, $factoryMethod->getParameters());
        $this->assertSame('settings', $factoryMethod->getParameters()[3]->getName());
    }

    /**
     * Run a callback against a loopback HTTP/2 client and accepted server socket.
     *
     * @param callable(Client, Socket): void $callback
     */
    private function withLoopbackClient(callable $callback): void
    {
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $client = null;
        $connection = null;

        try {
            $this->assertTrue($server->bind('127.0.0.1', 0));
            $this->assertTrue($server->listen());
            $client = new Client('127.0.0.1', $server->getsockname()['port']);
            $connection = $server->accept(1);
            $this->assertInstanceOf(Socket::class, $connection);

            $callback($client, $connection);
        } finally {
            try {
                $client?->close();
            } finally {
                try {
                    if ($connection instanceof Socket) {
                        $connection->close();
                    }
                } finally {
                    $server->close();
                }
            }
        }
    }
}

class Http2ClientTestClient extends Client
{
    public static function fromNative(Http2ClientTestNativeClient $native): self
    {
        $client = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $client->client = $native;

        return $client;
    }
}

class Http2ClientTestNativeClient extends NativeClient
{
    public ?NativeRequest $lastRequest = null;

    public int|false $sendResult = 1;

    public int $currentStreamId = 1;

    public int $sendStreamIncrement = 0;

    public ?bool $connectedAfterSend = null;

    public NativeResponse|false $receiveResult = false;

    public bool $writeResult = true;

    public bool $streamOpen = false;

    public bool $closeResult = true;

    public bool $setResult = true;

    /** @var list<array<string, mixed>> */
    public array $appliedSettings = [];

    public int $closeCalls = 0;

    public ?string $exceptionOperation = null;

    public ?NativeHttp2Exception $operationException = null;

    public function __construct()
    {
        $this->connected = true;
        $this->errCode = 0;
        $this->errMsg = '';
        $this->serverLastStreamId = 0;
    }

    public function send(NativeRequest $request): int|false
    {
        $this->throwFor('send');
        $this->lastRequest = $request;
        $this->currentStreamId += $this->sendStreamIncrement;

        if ($this->connectedAfterSend !== null) {
            $this->connected = $this->connectedAfterSend;
        }

        return $this->sendResult;
    }

    public function stats(string $key = ''): int|array
    {
        if ($key === 'current_stream_id') {
            return $this->currentStreamId;
        }

        return ['current_stream_id' => $this->currentStreamId];
    }

    public function set(array $settings): bool
    {
        $this->throwFor('set');
        $this->appliedSettings[] = $settings;

        return $this->setResult;
    }

    public function recv(float $timeout = 0): NativeResponse|false
    {
        $this->throwFor('recv');

        return $this->receiveResult;
    }

    public function write(int $streamId, mixed $data, bool $endStream = false): bool
    {
        $this->throwFor('write');

        return $this->writeResult;
    }

    public function isStreamExist(int $streamId): bool
    {
        $this->throwFor('stream');

        return $this->streamOpen;
    }

    public function close(): bool
    {
        $this->throwFor('close');
        ++$this->closeCalls;

        if ($this->closeResult) {
            $this->connected = false;
        }

        return $this->closeResult;
    }

    private function throwFor(string $operation): void
    {
        if ($this->exceptionOperation === $operation && $this->operationException !== null) {
            throw $this->operationException;
        }
    }
}
