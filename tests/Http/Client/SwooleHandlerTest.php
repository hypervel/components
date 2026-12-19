<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Http\Client\SwooleHandler;
use Hypervel\Http\Client\UnsupportedTransportException;
use Hypervel\Support\Sleep;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionClass;
use Swoole\Coroutine\Socket;

use function array_fill_keys;
use function base64_encode;
use function getenv;
use function Hypervel\Coroutine\parallel;
use function putenv;
use function str_repeat;

class SwooleHandlerTest extends TestCase
{
    use VerifiesDoubles;

    public function testEveryGuzzleOptionIsRecognizedAndOnlyThePreparedRequestIsSent(): void
    {
        $server = LoopbackHttpServer::start();
        $request = new Request('POST', "http://127.0.0.1:{$server->port}/path?x=1", [
            'HoSt' => 'virtual.test',
            'Cookie' => ['first=1', 'second=2'],
        ], "a\0b");

        // Guzzle additions must be explicitly classified, even when inactive.
        $options = array_fill_keys((new ReflectionClass(RequestOptions::class))->getConstants(), null);
        try {
            $response = (new SwooleHandler(0))($request, [
                'synchronous' => true, 'multiplex' => Multiplexing::NONE, 'proxy' => '',
                'connect_timeout' => 0, 'timeout' => 0, 'stream' => false, 'debug' => false,
            ] + $options)->wait();

            $this->assertSame('OK', (string) $response->getBody());
            $wire = $server->request();
            $this->assertStringStartsWith("POST /path?x=1 HTTP/1.1\r\nHost: virtual.test\r\n", $wire);
            $this->assertStringContainsString("Cookie: first=1; second=2\r\n", $wire);
            $this->assertStringEndsWith("\r\n\r\na\0b", $wire);
        } finally {
            $server->close();
        }
    }

    #[TestWith(['on_stats must be callable', ['on_stats' => false]])]
    #[TestWith(['verify', ['verify' => __DIR__ . '/missing-ca.pem']])]
    #[TestWith(['cert', ['cert' => __DIR__ . '/missing-client.pem', 'ssl_key' => __FILE__]])]
    #[TestWith(['ssl_key', ['cert' => __FILE__, 'ssl_key' => __DIR__ . '/missing-key.pem'], 'http'])]
    #[TestWith(['cert_type', ['cert_type' => true]])]
    public function testRawHandlerRejectsInvalidOptionsBeforeDelay(string $message, array $options, string $scheme = 'https'): void
    {
        Sleep::fake();
        $request = new Request('GET', "{$scheme}://127.0.0.1:1/");
        try {
            (new SwooleHandler)($request, $options + ['synchronous' => true, 'delay' => 5000, 'proxy' => ''])->wait();
            $this->fail('Expected an invalid request option to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertStringNotContainsString(__DIR__, $exception->getMessage());
            Sleep::assertNeverSlept();
        }
    }

    #[DataProvider('unsupportedOptions')]
    public function testUnsupportedOptionsRejectBeforeDispatch(string $option, mixed $value): void
    {
        $request = new Request('GET', 'http://127.0.0.1:1/');
        $promise = (new SwooleHandler)($request, [$option => $value] + [
            'proxy' => '',
            'synchronous' => true,
            'on_stats' => fn () => $this->fail('Unexpected transfer.'),
        ]);

        $this->assertSame(PromiseInterface::REJECTED, $promise->getState());
        try {
            $promise->wait();
            $this->fail("Expected [{$option}] to be rejected.");
        } catch (UnsupportedTransportException $exception) {
            $this->assertStringContainsString($option, $exception->getMessage());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    /**
     * Provide live options that cannot be honored by Swoole.
     */
    public static function unsupportedOptions(): iterable
    {
        foreach (['on_headers', 'on_trailers', 'progress'] as $option) {
            yield $option => [$option, static fn () => null];
        }
        yield ['stream', true];
        yield ['stream_context', []];
        yield ['read_timeout', 0];
        yield ['sink', 'secret'];
        yield ['debug', true];
        yield ['proxy', 'http://secret:password@example.test'];
        yield ['proxy_tls', ['verify' => false]];
        yield ['curl', [CURLOPT_TIMEOUT => 1]];
        yield ['crypto_groups', ['X25519']];
        yield ['force_ip_resolve', 'v4'];
        yield ['protocols', ['https']];
        yield ['multiplex', Multiplexing::EAGER];
        yield ['verify', __DIR__];
        yield ['cert', ['path', 'secret']];
        yield ['ssl_key_type', 'DER'];
        yield ['auth', ['name', 'secret', 'ntlm']];
        yield ['hypervel_unrecognized', null];
    }

    #[DataProvider('unsupportedRequests')]
    public function testUnsupportedPreparedRequestsNeverReachTheServer(Request $request, string $feature): void
    {
        $this->expectException(UnsupportedTransportException::class);
        $this->expectExceptionMessage($feature);
        (new SwooleHandler)($request, [
            'proxy' => '',
            'synchronous' => true,
            'on_stats' => fn () => $this->fail('Unexpected transfer.'),
        ])->wait();
    }

    /**
     * Provide unsupported PSR messages, including ones a middleware can create.
     */
    public static function unsupportedRequests(): iterable
    {
        $uri = 'http://127.0.0.1:1/';
        yield [new Request('GET', $uri, version: '2'), 'version'];
        yield [new Request('GET', 'http://127.0.0.1:0/'), 'port zero'];
        yield [new Request('GET', 'http://user:secret@127.0.0.1:1/'), 'URI credentials'];
        yield [new Request('CONNECT', $uri), 'CONNECT'];
        yield [new Request('HEAD', $uri, ['Content-Length' => '1']), 'HEAD Content-Length'];
        yield [new Request('POST', $uri, ['Transfer-Encoding' => 'chunked']), 'Transfer-Encoding'];
        yield [new Request('GET', $uri, ['Upgrade' => 'h2c']), 'Upgrade'];
        yield [new Request('GET', $uri, ['Proxy-Authorization' => 'Basic secret']), 'Proxy-Authorization'];
        yield [new Request('GET', $uri, ['X-Field' => ['one', 'two']]), 'repeated X-Field'];
        yield [new Request('POST', $uri, ['Content-Type' => 'multipart/form-data; boundary=abc']), 'multipart'];
        yield [new Request('POST', $uri, [], new NoSeekStream(Utils::streamFor('body'))), 'streaming request body'];
        yield [new Request('POST', $uri, [], (new HttpFactory)->createStreamFromFile(__FILE__)), 'file'];
    }

    public function testRedirectsPreserveCookiesOnlyForTheLogicalRequest(): void
    {
        $server = LoopbackHttpServer::start([
            ['status' => 302, 'headers' => ['Set-Cookie' => 'id=1; Path=/', 'Location' => '/final']],
            ['body' => 'followed'],
            [],
        ]);
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole', 'base_uri' => "http://127.0.0.1:{$server->port}/"]);
        try {
            $response = $factory->connection('api')->withBasicAuth('user', 'password')->asForm()->post('start', ['x' => 'a b']);
            $this->assertSame('followed', $response->body());
            $wire = $server->request();
            $this->assertStringContainsString('Authorization: Basic ' . base64_encode('user:password'), $wire);
            $this->assertStringEndsWith("\r\n\r\nx=a+b", $wire);
            $second = $server->request();
            $this->assertStringStartsWith('GET /final ', $second);
            $this->assertStringContainsString("Cookie: id=1\r\n", $second);
            $factory->connection('api')->get('another');
            $this->assertDoesNotMatchRegularExpression('/^Cookie:/mi', $server->request());
        } finally {
            $server->close();
        }
    }

    public function testIpv6ConnectsToTheAddressAndPreservesTheBracketedAuthority(): void
    {
        $server = new Socket(AF_INET6, SOCK_STREAM, 0);
        try {
            $this->assertTrue($server->bind('::1', 0));
            $this->assertTrue($server->listen());
            $authority = '[::1]:' . $server->getsockname()['port'];
            [$response, $wire] = parallel([
                static fn () => (new Factory)->transport(HttpTransport::Swoole)->withOptions(['proxy' => ''])->get("http://{$authority}/"),
                static function () use ($server): string {
                    $client = $server->accept(2);
                    try {
                        $request = $client->recv(timeout: 2);
                        $client->sendAll("HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");

                        return $request;
                    } finally {
                        $client->close();
                    }
                },
            ]);
            $this->assertSame(204, $response->status());
            $this->assertStringContainsString("Host: {$authority}\r\n", $wire);
        } finally {
            $server->close();
        }
    }

    public function testEnvironmentProxyMustBeBypassedBeforeDirectDispatch(): void
    {
        $server = LoopbackHttpServer::start();
        $uri = "http://127.0.0.1:{$server->port}/";
        $proxy = getenv('http_proxy', true);
        $bypass = getenv('no_proxy', true);
        $handler = new SwooleHandler;

        try {
            putenv('http_proxy=http://proxy.invalid');
            putenv('no_proxy=other.test');
            try {
                $handler(new Request('GET', $uri), ['synchronous' => true])->wait();
                $this->fail('Expected a refusal instead of a direct connection.');
            } catch (UnsupportedTransportException $exception) {
                $this->assertStringContainsString('proxy', $exception->getMessage());
            }

            putenv('no_proxy=127.0.0.1');
            $this->assertSame(200, $handler(new Request('GET', $uri), ['synchronous' => true])->wait()->getStatusCode());
        } finally {
            putenv($proxy === false ? 'http_proxy' : 'http_proxy=' . $proxy);
            putenv($bypass === false ? 'no_proxy' : 'no_proxy=' . $bypass);
            $server->close();
        }
    }

    public function testDigestChallengeWithholdsTheBodyUntilAuthentication(): void
    {
        $server = LoopbackHttpServer::start([
            ['status' => 401, 'headers' => ['WWW-Authenticate' => 'Digest realm="test", nonce="fixed", qop="auth", algorithm=MD5']],
            [],
        ]);

        try {
            $response = (new Factory)->transport(HttpTransport::Swoole)->withDigestAuth('account', 'secret')
                ->withBody('prompt')->post("http://127.0.0.1:{$server->port}/");
            $this->assertSame(200, $response->status());
            $this->assertStringEndsWith("\r\n\r\n", $server->request());
            $wire = $server->request();
            $this->assertStringContainsString('Authorization: Digest ', $wire);
            $this->assertStringEndsWith("\r\n\r\nprompt", $wire);
        } finally {
            $server->close();
        }
    }

    public function testMiddlewareRetriesRewindTheOriginalBodyAndReportEachAttempt(): void
    {
        $server = LoopbackHttpServer::start([['status' => 503], ['body' => 'retried']]);
        $handler = (new Factory)->registerConnection('api', ['transport' => 'swoole'])->getConnectionHandler('api');
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::retry(static fn (int $retries): bool => $retries === 0, static fn (): int => 0));
        $stats = [];

        try {
            $response = (new Client(['handler' => $stack]))->post("http://127.0.0.1:{$server->port}/", [
                'body' => 'original',
                'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $stats[] = $transfer->getResponse()->getStatusCode();
                },
            ]);
            $this->assertSame('retried', (string) $response->getBody());
            $this->assertSame([503, 200], $stats);
            $this->assertStringEndsWith("\r\n\r\noriginal", $server->request());
            $this->assertStringEndsWith("\r\n\r\noriginal", $server->request());
        } finally {
            $server->close();
        }
    }

    public function testLargeBodyRequiresDisablingExpectBeforeDispatch(): void
    {
        $server = LoopbackHttpServer::start();
        $body = str_repeat('x', 1048576);
        $url = "http://127.0.0.1:{$server->port}/";
        $factory = new Factory;

        try {
            try {
                $factory->transport(HttpTransport::Swoole)->withBody($body)->post($url);
                $this->fail('Expected the generated Expect header to be rejected.');
            } catch (UnsupportedTransportException $exception) {
                $this->assertStringContainsString('Expect', $exception->getMessage());
            }

            $factory->transport(HttpTransport::Swoole)->withOptions(['expect' => false])->withBody($body)->post($url);
            $this->assertStringEndsWith("\r\n\r\n" . $body, $server->request());
        } finally {
            $server->close();
        }
    }

    public function testCustomFactoriesReceiveTheResponseAfterTheTransfer(): void
    {
        $server = LoopbackHttpServer::start([['body' => 'payload', 'headers' => ['X-Test' => 'one']]]);
        $streams = Double::for(StreamFactoryInterface::class)->strict();
        $streams->expects('createStream')->with('payload')->returns(Utils::streamFor('custom'));
        $responses = Double::for(ResponseFactoryInterface::class)->strict();
        $responses->expects('createResponse')->with(200)->returns(new Response(200, ['X-Test' => 'factory']));
        $request = new Request('GET', "http://127.0.0.1:{$server->port}/");

        try {
            $response = (new SwooleHandler)($request, [
                'synchronous' => true, 'stream_factory' => $streams->instance(), 'response_factory' => $responses->instance(),
            ])->wait();

            $this->assertSame('custom', (string) $response->getBody());
            $this->assertSame(['factory', 'one'], $response->getHeader('X-Test'));
        } finally {
            $server->close();
        }
    }

    public function testHeadAndBodylessResponsesRetainRepresentationHeaders(): void
    {
        $server = LoopbackHttpServer::start([
            static fn (Socket $socket) => $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 4096\r\nConnection: close\r\n\r\n"),
            static fn (Socket $socket) => $socket->sendAll("HTTP/1.1 304 Not Modified\r\nContent-Encoding: gzip\r\nContent-Length: 4096\r\nConnection: close\r\n\r\n"),
        ]);

        try {
            foreach (['HEAD', 'GET'] as $method) {
                $response = (new Factory)->transport(HttpTransport::Swoole)->send($method, "http://127.0.0.1:{$server->port}");
                $this->assertSame('', $response->body());
                $this->assertSame('gzip', $response->header('Content-Encoding'));
                $this->assertSame('4096', $response->header('Content-Length'));
            }
        } finally {
            $server->close();
        }
    }

    public function testAnUnsolicitedProtocolSwitchCannotReuseTheSocket(): void
    {
        $received = null;
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use (&$received): void {
                $socket->sendAll("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: example\r\n\r\nother protocol");
                $received = $socket->recv(1, 1);
            },
            ['body' => 'fresh'],
        ]);
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole', 'base_uri' => "http://127.0.0.1:{$server->port}"]);
        try {
            $response = $factory->connection('api')->get('/');
            $this->assertSame(101, $response->status());
            $this->assertSame('example', $response->header('Upgrade'));
            $this->assertSame('', $response->body());
            $next = $factory->connection('api')->get('/');
            $this->assertSame('', $received);
            $this->assertSame('fresh', $next->body());
            $this->assertNotSame($response->handlerStats()['local_port'], $next->handlerStats()['local_port']);
        } finally {
            $server->close();
        }
    }

    public function testLiteralResponseAndInterimHeaders(): void
    {
        $server = LoopbackHttpServer::start([
            static function (Socket $socket): void {
                $socket->sendAll("HTTP/1.1 103 Early Hints\r\nLink: ignored\r\n\r\n"
                    . "HTTP/1.0 200 Custom Phrase\r\nX-Test: A\r\nX-TEST: B\r\nContent-Length: 3\r\n\r\na\0b");
            },
        ]);
        try {
            $response = (new Factory)->transport(HttpTransport::Swoole)->get("http://127.0.0.1:{$server->port}");
            $this->assertSame('1.0', $response->toPsrResponse()->getProtocolVersion());
            $this->assertSame('OK', $response->reason());
            $this->assertSame(['A', 'B'], $response->headers()['x-test']);
            $this->assertArrayNotHasKey('link', $response->headers());
            $this->assertSame("a\0b", $response->body());
        } finally {
            $server->close();
        }
    }

    #[TestWith(["HTTP/1.1 500 Failed\r\nContent-Length: 20\r\n\r\nshort"])]
    #[TestWith(["HTTP/1.1 600 Invalid\r\nContent-Length: 0\r\n\r\n"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\na"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n1\r\na\r\n0\r\nBad Name: trailer\r\n\r\n"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 3\r\n\r\nbad"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nContent-Encoding: x-gzip\r\nContent-Length: 3\r\n\r\nbad"])]
    #[TestWith(["HTTP/1.1 200 OK\r\nContent-Encoding: gzip, br\r\nContent-Length: 3\r\n\r\nbad"])]
    public function testInvalidTransfersHaveNoCompleteResponse(string $bytes): void
    {
        $server = LoopbackHttpServer::start([static fn (Socket $socket) => $socket->sendAll($bytes)]);
        $stats = [];
        try {
            (new Factory)->transport(HttpTransport::Swoole)->withOptions([
                'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $stats[] = $transfer;
                },
            ])->get("http://127.0.0.1:{$server->port}");
            $this->fail('Expected a failed transfer.');
        } catch (ConnectionException $exception) {
            $this->assertInstanceOf(NetworkException::class, $exception->getPrevious());
            $this->assertCount(1, $stats);
            $this->assertSame($exception->getPrevious(), $stats[0]->getHandlerErrorData());
            $this->assertNull($stats[0]->getResponse());
        } finally {
            $server->close();
        }
    }
}
