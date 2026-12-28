<?php

declare(strict_types=1);

namespace Hypervel\Tests\Engine;

use Hypervel\Engine\Exceptions\HttpClientException;
use Hypervel\Engine\Http\Client;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\Http\Client as NativeClient;
use Swoole\Coroutine\Socket;

use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function preg_match_all;
use function strlen;

class HttpClientTest extends TestCase
{
    protected string $temporaryDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = ParallelTesting::tempDir('HttpClientTest');

        (new Filesystem)->deleteDirectory($this->temporaryDirectory);
        mkdir($this->temporaryDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    public function testClosingAnUnconnectedClientReportsNoConnection(): void
    {
        $client = new NativeClient('127.0.0.1', 80);

        $this->assertFalse($client->close());
        $this->assertSame(SWOOLE_ERROR_CLIENT_NO_CONNECTION, $client->errCode);
    }

    public function testDisabledKeepAliveSendsValidCloseToken(): void
    {
        $server = LoopbackHttpServer::start();
        $client = new NativeClient('127.0.0.1', $server->port);
        $client->set(['keep_alive' => false]);

        try {
            $this->assertTrue($client->get('/'));
            $request = $server->request();

            $this->assertIsString($request);
            preg_match_all('/^Connection: (.*)\r$/mi', $request, $connections);
            $this->assertSame(['close'], $connections[1]);
        } finally {
            $client->close();
        }
    }

    public function testResponseConnectionCloseDoesNotAffectTheNextRequest(): void
    {
        $responses = [
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\nclosed");
            },
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nnext");
            },
        ];
        $server = LoopbackHttpServer::start($responses);
        $client = new Client('127.0.0.1', $server->port);

        try {
            $this->assertSame('closed', $client->request()->body);
            $this->assertFalse($client->isConnected());
            $this->assertSame('next', $client->request()->body);
            $this->assertTrue($client->isConnected());
            $stats = $client->getStats();

            try {
                $client->request(headers: ['Accept' => ['text/plain', 'application/json']]);
                $this->fail('Expected repeated header values to be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertTrue($client->isConnected());
                $this->assertSame($stats, $client->getStats());
            }
        } finally {
            $client->close();
        }
    }

    public function testRequestConnectionCloseDoesNotAffectTheNextRequest(): void
    {
        $responses = [
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nfirst");
            },
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nsecond");
            },
        ];
        $server = LoopbackHttpServer::start($responses);
        $client = new Client('127.0.0.1', $server->port);

        try {
            $this->assertSame('first', $client->request(headers: ['Connection' => 'close'])->body);
            $this->assertFalse($client->isConnected());
            $this->assertSame('second', $client->request()->body);
            $this->assertTrue($client->isConnected());

            $server->request();
            $request = $server->request();
            $this->assertIsString($request);
            preg_match_all('/^Connection: (.*)\r$/mi', $request, $connections);
            $this->assertSame(['keep-alive'], $connections[1]);
        } finally {
            $client->close();
        }
    }

    public function testResponseConnectionTokenListClosesTheClient(): void
    {
        $server = LoopbackHttpServer::start([
            static function (Socket $socket): void {
                $socket->sendAll(
                    "HTTP/1.1 200 OK\r\n"
                    . "Content-Length: 2\r\n"
                    . "Upgrade: h2,h2c\r\n"
                    . "Connection: Upgrade, close\r\n\r\n"
                    . 'OK'
                );
            },
        ]);
        $client = new Client('127.0.0.1', $server->port);

        try {
            $this->assertSame('OK', $client->request()->body);
            $this->assertFalse($client->isConnected());
        } finally {
            $client->close();
        }
    }

    public function testEofCompletesOnlyCloseDelimitedResponses(): void
    {
        $server = LoopbackHttpServer::start([
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nConnection: close\r\n\r\ncomplete");
            },
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 20\r\nConnection: close\r\n\r\nshort");
            },
        ]);

        $client = new Client('127.0.0.1', $server->port);

        try {
            $this->assertSame('complete', $client->request()->body);
        } finally {
            $client->close();
        }

        $client = new Client('127.0.0.1', $server->port);

        try {
            $client->request();
            $this->fail('A truncated framed response must fail.');
        } catch (HttpClientException $exception) {
            $this->assertSame(SOCKET_ECONNRESET, $exception->getCode());
            $this->assertSame(SWOOLE_HTTP_CLIENT_ESTATUS_SERVER_RESET, $client->getStats()['failure_status']);
            $this->assertArrayHasKey('pretransfer_time', $client->getStats());
        } finally {
            $client->close();
        }
    }

    public function testExchangeDoesNotRetainHeadersCookiesOrBody(): void
    {
        $server = LoopbackHttpServer::start([
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.0 200 Custom\r\nSet-Cookie: first=1\r\nSet-Cookie: last=2\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            },
            [],
        ]);
        $client = new Client('127.0.0.1', $server->port);

        try {
            $first = $client->request('POST', '/path', ['HoSt' => 'virtual.test', 'Cookie' => ['a=1', 'b=2']], 'data');
            $this->assertSame('1.0', $first->getVersion());
            $this->assertSame(['first=1', 'last=2'], $first->getHeaders()['set-cookie']);
            $request = $server->request();
            $this->assertStringContainsString("Host: virtual.test\r\n", $request);
            $this->assertStringContainsString("Cookie: a=1; b=2\r\n", $request);
            $this->assertStringEndsWith("\r\n\r\ndata", $request);

            $second = $client->request();
            $this->assertSame('1.1', $second->getVersion());
            $this->assertArrayNotHasKey('set-cookie', $second->getHeaders());
            $request = $server->request();
            $this->assertStringStartsWith("GET / HTTP/1.1\r\n", $request);
            $this->assertStringNotContainsString('virtual.test', $request);
            $this->assertDoesNotMatchRegularExpression('/^(?:Cookie|Content-Length):/mi', $request);
            $this->assertStringEndsWith("\r\n\r\n", $request);
        } finally {
            $client->close();
            $server->close();
        }
    }

    #[TestWith(["Content-Type: Text/Event-Stream \t; charset=utf-8\r\nContent-Encoding: IDENTITY", "data: ready\n\n"])]
    #[TestWith(['Content-Type: text/event-stream', ''])]
    #[TestWith(["Content-Type: text/event-stream\r\nContent-Length: 4", 'data'])]
    public function testEventStreamsIncludeBytesReadWithHeaders(string $headers, string $body): void
    {
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use ($headers, $body): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\n{$headers}\r\nConnection: close\r\n\r\n{$body}");
            },
            ['body' => 'next'],
        ]);
        $client = new Client('127.0.0.1', $server->port);
        $client->set(['timeout' => 1]);

        try {
            $this->assertSame($body, $client->request()->body);
            $stats = $client->getStats();
            $this->assertGreaterThanOrEqual($stats['starttransfer_time'], $stats['total_time']);
            $this->assertSame(strlen($body), $stats['size_download']);
            $this->assertFalse($client->isConnected());
            $this->assertSame('next', $client->request()->body);
        } finally {
            $client->close();
            $server->close();
        }
    }

    public function testActiveExchangeOwnsTheConnection(): void
    {
        $errors = [];
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use (&$client, &$errors): void {
                foreach ([$client->request(...), $client->close(...), static fn () => $client->set(['timeout' => 1])] as $operation) {
                    try {
                        $operation();
                    } catch (LogicException $exception) {
                        $errors[] = $exception->getMessage();
                    }
                }
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
            },
        ]);
        $client = new Client('127.0.0.1', $server->port);
        $client->set(['timeout' => 1]);

        try {
            $this->assertSame('OK', $client->request()->body);
            $this->assertCount(3, $errors);
        } finally {
            $client->close();
            $server->close();
        }
    }

    #[TestWith(['timeout', -1])]
    #[TestWith(['connect_timeout', INF])]
    #[TestWith(['body_decompression', 'false'])]
    #[TestWith(['max_retries', 1])]
    #[TestWith(['ssl_verify_peer', false])]
    public function testInvalidTransferSettingsAreRejected(string $name, bool|int|float|string $value): void
    {
        $client = new Client('example.com');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($name);
        $client->set([$name => $value]);
    }

    public function testRequestAfterEmptyDownloadReturnsItsOwnBody(): void
    {
        $download = $this->temporaryDirectory . '/download';
        file_put_contents($download, 'unchanged');

        $server = LoopbackHttpServer::start([
            ['status' => 204, 'body' => ''],
            ['body' => 'response body'],
        ]);
        $client = new NativeClient('127.0.0.1', $server->port);

        try {
            $this->assertTrue($client->download('/', $download));
            $this->assertSame(204, $client->statusCode);
            $this->assertTrue($client->get('/'));
            $this->assertSame('response body', $client->body);
            $this->assertSame('unchanged', file_get_contents($download));
        } finally {
            $client->close();
        }
    }
}
