<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\PacketReader;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Tests\TestCase;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Http\Server;
use Swoole\Coroutine\Socket;
use Swoole\Event;
use Swoole\Http\Request as HttpRequest;
use Swoole\Http\Response as HttpResponse;
use Throwable;
use WeakReference;

use function base64_encode;
use function count;
use function gzdecode;
use function hrtime;
use function implode;
use function iterator_to_array;
use function random_bytes;
use function str_contains;
use function str_repeat;
use function strlen;
use function strstr;
use function strtolower;
use function substr;

class TransportHttpTest extends TestCase
{
    public function testRealCurlUploadsAreLazyCompressedAndIsolatedAcrossKeepAliveRequests(): void
    {
        $received = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$received): void {
            $body = $request->rawContent();
            $received[] = [
                'method' => $request->server['request_method'],
                'port' => $request->server['remote_port'],
                'query' => $request->get,
                'headers' => $request->header,
                'body' => ($request->header['content-encoding'] ?? null) === 'gzip' ? gzdecode($body) : $body,
            ];
            $response->header('X-ClickHouse-Query-Id', $request->get['query_id']);
            $response->header('X-ClickHouse-Summary', '{"read_rows":"1"}');
            $response->end('response-' . count($received));
        }, function (Transport $transport) use (&$received): void {
            $body = str_repeat("binary\0\xff", 10000);
            $response = new Response('first-query');
            $stream = $this->stream(
                $transport,
                new Request('SELECT 1', 'SELECT 1'),
                $response,
                [$body],
                $transport->prepareSettings(['log_comment' => 'first only'], outputFormat: 'TabSeparated') + ['session_id' => 'first-session'],
            );
            $this->assertSame([], $received);
            $this->assertFalse($transport->isBusy());
            $this->assertSame('response-1', implode('', iterator_to_array($stream)));
            $this->assertSame(200, $response->status);
            $this->assertSame($transport->getEndpoint()->url(), $response->endpoint);
            $this->assertTrue($response->sent);
            $this->assertTrue($response->transferCompleted);
            $this->assertFalse($response->completed);
            $this->assertSame(1, $response->summary()->readRows);
            $reference = WeakReference::create($response);
            unset($response);

            $second = $this->stream(
                $transport,
                new Request('SELECT 2', 'SELECT 2'),
                new Response('second-query'),
                ['SELECT 2'],
                $transport->prepareSettings(outputFormat: 'TabSeparated'),
            );
            $this->assertSame('response-2', implode('', iterator_to_array($second)));
            $this->assertNull($reference->get());
            $this->assertFalse($transport->isBusy());
            $this->assertCount(2, $received);
            $this->assertSame($received[0]['port'], $received[1]['port']);
            $this->assertSame('POST', $received[0]['method']);
            $this->assertSame($body, $received[0]['body']);
            $this->assertSame('SELECT 2', $received[1]['body']);
            $this->assertSame('gzip', $received[0]['headers']['content-encoding']);
            $this->assertArrayNotHasKey('content-encoding', $received[1]['headers']);
            $this->assertSame('Basic ' . base64_encode('test-user:test-password'), $received[0]['headers']['authorization']);
            $this->assertSame('first-query', $received[0]['query']['query_id']);
            $this->assertSame('second-query', $received[1]['query']['query_id']);
            $this->assertArrayNotHasKey('log_comment', $received[1]['query']);
            $this->assertArrayNotHasKey('session_id', $received[1]['query']);
            $this->assertArrayNotHasKey('query', $received[0]['query']);
            $this->assertArrayNotHasKey('user', $received[0]['query']);
            $this->assertArrayNotHasKey('password', $received[0]['query']);
        });
    }

    public function testNestedQueriesUseTemporaryHandlesWithoutDisplacingThePrimary(): void
    {
        $release = new Channel(1);
        $ports = [];
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($release, &$ports): void {
            $ports[$request->get['query_id']] = $request->server['remote_port'];

            if ($request->get['query_id'] === 'outer') {
                $response->write('first');
                $release->pop(5);
            }

            $response->end('last');
        }, function (Transport $transport) use ($release, &$ports): void {
            $settings = $transport->prepareSettings(outputFormat: 'TabSeparated');
            $request = new Request('SELECT 1', 'SELECT 1');
            $outer = $this->stream($transport, $request, new Response('outer'), [$request->sql], $settings);
            $iterator = $outer->getIterator();

            try {
                $iterator->rewind();
                $this->assertSame('first', $iterator->current());
                $this->assertTrue($transport->isBusy());
                $inner = $this->stream($transport, $request, new Response('inner'), [$request->sql], $settings);
                $this->assertSame('last', implode('', iterator_to_array($inner)));
                $this->assertTrue($transport->isBusy());
            } finally {
                $release->push(true, 0);
            }

            $iterator->next();
            $this->assertSame('last', $iterator->current());
            $iterator->next();
            $this->assertFalse($iterator->valid());
            $this->assertFalse($transport->isBusy());
            $next = $this->stream($transport, $request, new Response('next'), [$request->sql], $settings);
            $this->assertSame('last', implode('', iterator_to_array($next)));
            $this->assertNotSame($ports['outer'], $ports['inner']);
            $this->assertSame($ports['outer'], $ports['next']);
        });
    }

    public function testNativeServerFailureWinsOverThePartialRawTransfer(): void
    {
        $message = "Code: 395. DB::Exception: Deliberate server failure.\n";
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($message): void {
            $tag = 'native-error-tag';
            $response->header('X-ClickHouse-Exception-Tag', $tag);
            $response->write("private-row\n\r\n__exception__\r\n{$tag}\r\n{$message}" . strlen($message) . " {$tag}\r\n__exception__\r\n");
            $response->close();
        }, function (Transport $transport) use ($message): void {
            $request = new Request('SELECT value', 'SELECT value');
            $response = new Response('raw-failure');
            $stream = $this->stream($transport, $request, $response, [$request->sql], $transport->prepareSettings(outputFormat: 'TabSeparated'));

            try {
                iterator_to_array($stream);
                $this->fail('A late raw error must not report successful completion.');
            } catch (ClickHouseException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertSame(395, $exception->getCode());
                $this->assertSame($request, $exception->request);
                $this->assertStringNotContainsString('private-row', $exception->getMessage());
            }

            $this->assertSame(200, $response->status);
            $this->assertSame(CURLE_PARTIAL_FILE, $response->curlError);
            $this->assertFalse($response->transferCompleted);
            $this->assertFalse($response->completed);
            $this->assertFalse($transport->isBusy());
        });
    }

    public function testRawTrailerWithADifferentTagRemainsResponseData(): void
    {
        $body = "ordinary row\n12 different-tag\r\n__exception__\r\n";
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($body): void {
            $response->header('X-ClickHouse-Exception-Tag', 'native-error-tag');
            $response->end($body);
        }, function (Transport $transport) use ($body): void {
            $request = new Request('SELECT value', 'SELECT value');
            $response = new Response('raw-success');
            $stream = $this->stream($transport, $request, $response, [$request->sql], $transport->prepareSettings(outputFormat: 'TabSeparated'));

            $this->assertSame($body, implode('', iterator_to_array($stream)));
            $this->assertNull($response->exception);
            $this->assertTrue($response->transferCompleted);
        });
    }

    public function testStandardExceptionPacketsRemainAvailableAfterTheCurlProducerFails(): void
    {
        $this->withServer(static function (HttpRequest $request, HttpResponse $response): void {
            $response->write("{\"meta\":[]}\n{\"exception\":\"Code: 159. DB::Exception: Query timed out.\"}\n");
            $response->close();
        }, function (Transport $transport): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('packet-failure');
            $stream = $this->stream($transport, $request, $response, [$request->sql], $transport->prepareSettings());
            $packets = new PacketReader($response, new BinaryJsonDecoder, new ValueDecoder, $request);

            try {
                iterator_to_array($packets->read($stream));
                $this->fail('The received server exception must win over the partial transfer.');
            } catch (ClickHouseException $exception) {
                $this->assertSame(159, $exception->getCode());
                $this->assertSame('Code: 159. DB::Exception: Query timed out.', $exception->getMessage());
                $this->assertSame($request, $exception->request);
            }

            $this->assertSame(CURLE_PARTIAL_FILE, $response->curlError);
            $this->assertFalse($response->transferCompleted);
            $this->assertFalse($response->completed);
            $this->assertFalse($transport->isBusy());
        });
    }

    #[DataProvider('cancellationModes')]
    public function testPlainHttpErrorsRemainAvailableAfterProducerCancellation(bool $throwException): void
    {
        $received = new Channel(1);
        $release = new Channel(1);
        $canceled = new Channel(1);
        $message = "Code: 81. DB::Exception: Database analytics does not exist.\n";
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($message, $release): void {
            $response->status(404);
            $response->header('X-ClickHouse-Exception-Code', '81');
            $response->write($message);
            $release->pop(5);
            $response->end();
        }, function (Transport $transport) use ($throwException, $received, $release, $canceled, $message): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('missing-database');
            $failure = null;
            $clientId = Coroutine::create(static function () use ($transport, $request, $response, $received, &$failure): void {
                try {
                    $transport->send(
                        $request,
                        $response,
                        UploadReader::fromChunks([$request->sql]),
                        $transport->prepareSettings(),
                        static fn (string $chunk): bool => $received->push($chunk, 5),
                        'text/plain',
                        5,
                        null,
                    );
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            try {
                $this->assertSame($message, $received->pop(5));
                // Let the write callback unwind into curl's socket wait before
                // exercising native return-mode cancellation of that wait.
                Event::defer(static fn () => $canceled->push(EngineCoroutine::cancelById($clientId, $throwException), 5));
                $this->assertTrue($canceled->pop(5));

                if (Coroutine::exists($clientId)) {
                    $this->assertTrue(Coroutine::join([$clientId], 5));
                }

                $this->assertInstanceOf(CanceledException::class, $failure);
                $this->assertSame($message, $response->exception);
                $this->assertSame(81, $response->exceptionCode);
                $this->assertTrue($response->sent);
                $this->assertFalse($response->transferCompleted);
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
     * Exercise native return-mode and exception-mode cancellation.
     */
    public static function cancellationModes(): iterable
    {
        yield 'return mode' => [false];
        yield 'exception mode' => [true];
    }

    public function testCapturingAnHttpErrorDoesNotReplaceAPushCallbackFailure(): void
    {
        $message = "Code: 81. DB::Exception: Database analytics does not exist.\n";
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use ($message): void {
            $response->status(404);
            $response->end($message);
        }, function (Transport $transport) use ($message): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('failed-push');
            $failure = new LogicException('The response consumer failed.');

            try {
                $transport->send(
                    $request,
                    $response,
                    UploadReader::fromChunks([$request->sql]),
                    $transport->prepareSettings(),
                    static fn (string $chunk): never => throw $failure,
                    'text/plain',
                    5,
                    null,
                );
                $this->fail('The response callback failure must propagate.');
            } catch (LogicException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame($message, $response->exception);
            $this->assertTrue($response->sent);
            $this->assertFalse($response->transferCompleted);
            $this->assertFalse($transport->isBusy());
        });
    }

    #[DataProvider('uploadCompressionModes')]
    public function testUploadSourceFailuresKeepTheirIdentityAndReleaseRequestOwnership(bool $compress): void
    {
        $listener = new Socket(AF_INET, SOCK_STREAM, 0);
        $connection = null;
        $receiverId = null;
        $receiverFailure = null;
        $received = 0;
        $prefix = '';
        $transport = null;

        try {
            $this->assertTrue($listener->bind('127.0.0.1', 0));
            $this->assertTrue($listener->listen());
            $receiverId = Coroutine::create(function () use ($listener, &$connection, &$received, &$receiverFailure, &$prefix): void {
                try {
                    $accepted = $listener->accept(5);
                    $this->assertInstanceOf(Socket::class, $accepted);
                    $connection = $accepted;

                    // The source fails before completing its request; the peer
                    // only drains bytes and must not need an HTTP response.
                    while (($chunk = $connection->recv(timeout: 5)) !== '') {
                        $this->assertNotFalse($chunk);
                        $received += strlen($chunk);
                        $prefix = substr($prefix . $chunk, 0, 8192);
                    }
                } catch (Throwable $exception) {
                    $receiverFailure = $exception;
                } finally {
                    $connection?->close();
                    $connection = null;
                }
            });
            $transport = new Transport(new Endpoint([
                'driver' => 'clickhouse',
                'host' => '127.0.0.1',
                'port' => $listener->getsockname()['port'],
                'database' => 'analytics',
                'username' => 'test-user',
                'password' => 'test-password',
            ]));
            $failure = new LogicException('Upload source failed.');
            $closed = false;
            $source = (static function () use ($failure, &$closed): Generator {
                try {
                    yield random_bytes(65536);
                    yield random_bytes(65536);

                    throw $failure;
                } finally {
                    $closed = true;
                }
            })();
            $request = new Request('INSERT INTO events', 'INSERT INTO events');
            $response = new Response('failed-upload');
            $stream = $this->stream($transport, $request, $response, $source, $transport->prepareSettings(), timeout: 5, compress: $compress);

            try {
                iterator_to_array($stream);
                $this->fail('A local source failure must not be converted into EOF.');
            } catch (LogicException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertTrue($closed);
            $this->assertFalse($transport->isBusy());
            $this->assertTrue($response->sent);
            $this->assertFalse($response->transferCompleted);
            $this->assertSame(CURLE_ABORTED_BY_CALLBACK, $response->curlError);

            if (Coroutine::exists($receiverId)) {
                $this->assertTrue(Coroutine::join([$receiverId], 5));
            }

            if ($receiverFailure !== null) {
                throw $receiverFailure;
            }

            $this->assertGreaterThan(65536, $received);
            $headers = strstr($prefix, "\r\n\r\n", true);
            $this->assertNotFalse($headers);
            $this->assertSame($compress, str_contains(strtolower($headers), "\r\ncontent-encoding: gzip"));
        } finally {
            $transport?->close();
            $listener->close();
            $connection?->close();

            if ($receiverId !== null && Coroutine::exists($receiverId)) {
                $this->assertTrue(Coroutine::join([$receiverId], 5));
            }
        }
    }

    /**
     * Exercise both wire representations without changing source-failure ownership.
     */
    public static function uploadCompressionModes(): iterable
    {
        yield 'compressed' => [true];
        yield 'uncompressed' => [false];
    }

    public function testMalformedSummaryHeadersAbortBeforeDeliveringTheResponseBody(): void
    {
        $this->withServer(static function (HttpRequest $request, HttpResponse $response): void {
            $response->header('X-ClickHouse-Summary', '{');
            $response->end(str_repeat('private-row', 24000));
        }, function (Transport $transport): void {
            $request = new Request('SELECT value', 'SELECT value');
            $response = new Response('invalid-summary');
            $stream = $this->stream($transport, $request, $response, [$request->sql], $transport->prepareSettings());
            $delivered = 0;

            try {
                foreach ($stream as $chunk) {
                    $delivered += strlen($chunk);
                }

                $this->fail('An invalid summary header must abort the response.');
            } catch (ConnectionException $exception) {
                $this->assertSame('The ClickHouse response contains an invalid summary header.', $exception->getMessage());
                $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
                $this->assertSame(JSON_ERROR_SYNTAX, $exception->getPrevious()->getCode());
                $this->assertSame($request, $exception->request);
            }

            $this->assertSame(0, $delivered);
            $this->assertSame(CURLE_WRITE_ERROR, $response->curlError);
            $this->assertFalse($response->transferCompleted);
            $this->assertFalse($transport->isBusy());
        });
    }

    public function testBodyCallbackCancellationAbortsWithoutReplacingTheException(): void
    {
        $this->withServer(static function (HttpRequest $request, HttpResponse $response): void {
            $response->end(str_repeat('row', 88000));
        }, function (Transport $transport): void {
            $request = new Request('SELECT value', 'SELECT value');
            $response = new Response('canceled-push');
            $failure = new CanceledException('Pushing the response was canceled.');
            $calls = 0;

            try {
                $transport->send(
                    $request,
                    $response,
                    UploadReader::fromChunks([$request->sql]),
                    $transport->prepareSettings(),
                    static function (string $chunk) use ($failure, &$calls): never {
                        ++$calls;

                        throw $failure;
                    },
                    'text/plain',
                    5,
                    null,
                );
                $this->fail('A failed response callback must abort the transfer.');
            } catch (CanceledException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertSame(1, $calls);
            $this->assertSame(CURLE_WRITE_ERROR, $response->curlError);
            $this->assertTrue($response->sent);
            $this->assertFalse($response->transferCompleted);
            $this->assertFalse($transport->isBusy());
        });
    }

    public function testExpiredConnectionDeadlinesDoNotSendARequest(): void
    {
        $received = false;
        $this->withServer(static function (HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received = true;
            $response->end('unexpected');
        }, function (Transport $transport) use (&$received): void {
            $request = new Request('SELECT 1', 'SELECT 1');
            $response = new Response('expired');
            $stream = $this->stream($transport, $request, $response, [$request->sql], $transport->prepareSettings(), connectionDeadline: hrtime(true) / 1_000_000_000 - 1);

            try {
                iterator_to_array($stream);
                $this->fail('An expired connection deadline must fail before I/O.');
            } catch (ConnectionException $exception) {
                $this->assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getCode());
            }

            $this->assertFalse($received);
            $this->assertSame($transport->getEndpoint()->url(), $response->endpoint);
            $this->assertFalse($response->sent);
            $this->assertFalse($transport->isBusy());
        });
    }

    /**
     * Execute an already-selected transport through an owned producer.
     *
     * @param iterable<string> $body
     */
    protected function stream(
        Transport $transport,
        Request $request,
        Response $response,
        iterable $body,
        array $settings,
        ?float $timeout = null,
        ?float $connectionDeadline = null,
        bool $compress = true,
    ): ChunkStream {
        return new ChunkStream(static fn (Closure $push) => $transport->send(
            $request,
            $response,
            UploadReader::fromChunks($body, $compress),
            $settings,
            $push,
            'text/plain',
            $timeout,
            $connectionDeadline,
        ));
    }

    /**
     * Run a loopback HTTP fixture without external services or shared test ports.
     *
     * @param Closure(HttpRequest, HttpResponse): void $handler
     * @param Closure(Transport): void $test
     */
    protected function withServer(Closure $handler, Closure $test): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', $handler);
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        $transport = new Transport(new Endpoint([
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'port' => $server->port,
            'database' => 'analytics',
            'username' => 'test-user',
            'password' => 'test-password',
        ]));

        try {
            $test($transport);
        } finally {
            $transport->close();
            $server->shutdown();

            if (Coroutine::exists($serverId)) {
                $this->assertTrue(Coroutine::join([$serverId], 5));
            }
        }
    }
}
