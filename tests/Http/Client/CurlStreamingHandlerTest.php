<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client;

use Closure;
use CurlHandle;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Engine\Coroutine;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\CurlStreamingHandler;
use Hypervel\Http\Client\CurlStreamingSink;
use Hypervel\Http\Client\Events\ConnectionFailed;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\RequestException;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;
use WeakReference;

use function curl_exec;
use function curl_init;
use function curl_multi_add_handle;
use function curl_multi_close;
use function curl_multi_exec;
use function curl_multi_init;
use function curl_multi_remove_handle;
use function curl_multi_select;
use function curl_setopt_array;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function gzencode;
use function Hypervel\Coroutine\parallel;
use function iterator_to_array;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr;
use function usleep;

class CurlStreamingHandlerTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('ambiguousHosts')]
    public function testAmbiguousHostsAreRejectedBeforeConnecting(string $url, array $headers, string $message): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageIsOrContains($message);

        (new Factory)->withOptions(['stream' => true])->withHeaders($headers)->get($url);
    }

    /**
     * Provide URI and Host-header spellings that transports interpret differently.
     */
    public static function ambiguousHosts(): array
    {
        return [
            ['http://127.0.0.1.:1/', [], 'must not be written as one to four'],
            ['http://127.0.0.1:1/', ['Host' => "example.test\xc2\xa0"], 'must contain only printable ASCII'],
        ];
    }

    public function testRedirectsCookiesAndDecompressionKeepThePublicClientBehavior(): void
    {
        $server = LoopbackHttpServer::start([
            ['status' => 302, 'headers' => ['Location' => '/final', 'Set-Cookie' => 'session=test; Path=/'], 'body' => 'redirect'],
            ['headers' => ['Content-Encoding' => 'gzip'], 'body' => gzencode("{\"id\":1}\n{\"id\":2}\n")],
        ]);
        $response = (new Factory)->withOptions(['stream' => true])->get('http://127.0.0.1:' . $server->port);

        try {
            $this->assertSame(200, $response->status());
            $this->assertSame([['id' => 1], ['id' => 2]], iterator_to_array($response->jsonLines()));
            $this->assertSame('', $response->header('Content-Encoding'));
            $server->request();
            $redirected = $server->request();
            $this->assertStringStartsWith('GET /final HTTP/1.1', $redirected);
            $this->assertStringContainsString('Cookie: session=test', $redirected);
        } finally {
            $response->close();
        }
    }

    #[DataProvider('authenticationResponses')]
    public function testNativeAuthenticationExposesOnlyTheFinalPostResponse(int $initialStatus): void
    {
        $server = LoopbackHttpServer::start([
            ['status' => $initialStatus, 'headers' => ['WWW-Authenticate' => 'Digest realm="test", nonce="fixed", qop="auth", algorithm=MD5'], 'body' => 'intermediate'],
            ['body' => 'final'],
        ]);
        $headers = [];
        $stats = [];
        $response = (new Factory)->withOptions([
            'stream' => true,
            'curl' => [CURLOPT_HTTPAUTH => CURLAUTH_DIGEST, CURLOPT_USERPWD => 'account:secret'],
            'on_headers' => static function (ResponseInterface $response) use (&$headers): void {
                $headers[] = $response->getStatusCode();
            },
            'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                $stats[] = $transfer->getResponse()->getStatusCode();
            },
        ])->withBody('prompt')->post('http://127.0.0.1:' . $server->port);

        try {
            $this->assertSame([200], $headers);
            $this->assertSame([200], $stats);
            $this->assertSame('final', $response->body());
            $this->assertSame([200], $stats);
            $this->assertStringEndsWith("\r\n\r\n", $server->request());
            $this->assertStringEndsWith("\r\n\r\nprompt", $server->request());
        } finally {
            $response->close();
        }
    }

    /**
     * Provide challenge and successful negotiation responses before the real POST.
     */
    public static function authenticationResponses(): array
    {
        return [[401], [200]];
    }

    public function testDigestAuthenticationWorksThroughThePublicApi(): void
    {
        $server = LoopbackHttpServer::start([
            ['status' => 401, 'headers' => ['WWW-Authenticate' => 'Digest realm="test", nonce="fixed", qop="auth", algorithm=MD5']],
            ['body' => 'authenticated'],
        ]);
        $response = (new Factory)->withOptions(['stream' => true])->withDigestAuth('account', 'secret')
            ->withBody('prompt')->post('http://127.0.0.1:' . $server->port);

        try {
            $this->assertSame(200, $response->status());
            $this->assertSame('authenticated', $response->body());
            $server->request();
            $authenticated = $server->request();
            $this->assertStringContainsString('Authorization: Digest ', $authenticated);
            $this->assertStringEndsWith("\r\n\r\nprompt", $authenticated);
        } finally {
            $response->close();
        }
    }

    #[DataProvider('callbackFailures')]
    public function testCallbackFailureKeepsItsResponseAndCauseAndClosesTheTransfer(int $status, string $callback, bool $drain = false): void
    {
        $server = LoopbackHttpServer::start([['status' => $status, 'body' => $drain ? str_repeat('x', 65536) : 'OK']]);
        $failure = new RuntimeException('invalid provider response');
        $stats = [];
        $trailers = 0;

        try {
            (new Factory)->withOptions([
                'stream' => true,
                'on_headers' => static function (ResponseInterface $response) use ($callback, $failure, $drain): void {
                    if ($drain) {
                        $response->getBody()->getContents();
                        $response->getBody()->close();
                    }

                    if ($callback === 'on_headers') {
                        throw $failure;
                    }
                },
                'on_trailers' => static function () use ($callback, $failure, &$trailers): void {
                    ++$trailers;

                    if ($callback === 'on_trailers') {
                        throw $failure;
                    }
                },
                'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $stats[] = $transfer;
                },
            ])->get('http://127.0.0.1:' . $server->port);

            $this->fail('Expected the response callback to fail.');
        } catch (ConnectionException|RequestException $exception) {
            if ($status === 200) {
                $this->assertInstanceOf(ConnectionException::class, $exception);
                $this->assertSame("An error was encountered during the {$callback} event", $exception->getMessage());
                $this->assertSame($failure, $exception->getPrevious()->getPrevious());
            } else {
                $this->assertInstanceOf(RequestException::class, $exception);
                $this->assertSame($status, $exception->response->status());
            }
        }

        $this->assertSame($callback === 'on_trailers' ? 1 : 0, $trailers);
        $this->assertCount(1, $stats);
        $this->assertSame($status, $stats[0]->getResponse()->getStatusCode());
        $this->assertSame($failure, $stats[0]->getHandlerErrorData()->getPrevious());
        $this->assertFalse($stats[0]->getResponse()->getBody()->isReadable());
        $this->assertNotNull($server->request());
    }

    /**
     * Provide successful and failed responses rejected by response callbacks.
     */
    public static function callbackFailures(): array
    {
        return [[200, 'on_headers'], [503, 'on_headers'], [200, 'on_trailers'], [503, 'on_trailers'], [200, 'on_headers', true]];
    }

    #[TestWith([true], 'close an active transfer in on_headers')]
    #[TestWith([false], 'close the finished transfer in on_trailers')]
    public function testClosingTheBodyDuringACallbackPreservesTransferStats(bool $closeAtHeaders): void
    {
        $server = LoopbackHttpServer::start([['body' => str_repeat('x', 65536)]]);
        $events = [];
        $response = (new Factory)->withOptions([
            'stream' => true,
            'on_headers' => static function (ResponseInterface $response) use ($closeAtHeaders, &$events): void {
                if ($closeAtHeaders) {
                    $response->getBody()->close();
                } else {
                    $response->getBody()->getContents();
                }
                $events[] = 'headers';
            },
            'on_trailers' => static function (array $trailers, ResponseInterface $response) use (&$events): void {
                $response->getBody()->close();
                $events[] = 'trailers';
            },
            'on_stats' => static function () use (&$events): void {
                $events[] = 'stats';
            },
        ])->get('http://127.0.0.1:' . $server->port);

        $this->assertSame($closeAtHeaders ? ['headers', 'stats'] : ['headers', 'trailers', 'stats'], $events);
        $this->assertSame(200, $response->handlerStats()['http_code']);
        $this->assertFalse($response->toPsrResponse()->getBody()->isReadable());
    }

    public function testCancellationDuringOnHeadersPreservesCancellationWhenOnStatsThrows(): void
    {
        $server = LoopbackHttpServer::start([['body' => str_repeat('x', 65536)]]);
        $cancellation = new CanceledException('Header callback canceled.');
        $statsFailure = new RuntimeException('Stats callback failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($statsFailure));
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        $stats = [];

        try {
            (new Factory)->withOptions([
                'stream' => true,
                'on_headers' => static function (ResponseInterface $response) use ($cancellation): void {
                    $response->getBody()->close();

                    throw $cancellation;
                },
                'on_stats' => static function (TransferStats $transfer) use (&$stats, $statsFailure): void {
                    $stats[] = $transfer;

                    throw $statsFailure;
                },
            ])->get('http://127.0.0.1:' . $server->port);

            $this->fail('Expected header callback cancellation to propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertCount(1, $stats);
        $this->assertSame(200, $stats[0]->getHandlerStats()['http_code']);
        $this->assertSame($cancellation, $stats[0]->getHandlerErrorData());
        $this->assertFalse($stats[0]->getResponse()->getBody()->isReadable());
    }

    public function testLateFinalHeadersRetainTheirResponseInTheExceptionAndStatistics(): void
    {
        $server = LoopbackHttpServer::start([['status' => 503, 'headers' => ['Retry-After' => '10']]]);
        $delayed = false;
        $stats = [];

        try {
            (new Factory)->timeout(0.5)->withOptions([
                'stream' => true,
                'progress' => static function (int $total, int $received) use (&$delayed): void {
                    if ($received > 0 && ! $delayed) {
                        $delayed = true;
                        // Headers exist, but native execution returns after their deadline.
                        usleep(600000);
                    }
                },
                'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $stats[] = $transfer;
                },
            ])->get('http://127.0.0.1:' . $server->port);

            $this->fail('Expected the late response to time out.');
        } catch (ConnectionException $exception) {
            $timeout = $exception->getPrevious();
            $this->assertInstanceOf(ResponseTimeoutException::class, $timeout);
            $this->assertSame(503, $timeout->getResponse()->getStatusCode());
            $this->assertSame('10', $timeout->getResponse()->getHeaderLine('Retry-After'));
        }

        $this->assertCount(1, $stats);
        $this->assertSame($timeout, $stats[0]->getHandlerErrorData());
        $this->assertSame($timeout->getResponse(), $stats[0]->getResponse());
        $this->assertSame('Timed out while receiving the response headers', $stats[0]->getHandlerErrorData()->getMessage());
        $this->assertFalse($stats[0]->getResponse()->getBody()->isReadable());
        $this->assertTrue($stats[0]->getResponse()->getBody()->getMetadata('timed_out'));
    }

    public function testPreHeaderRetryDoesNotRecheckTheDeadlineAfterTheReplacementCallback(): void
    {
        $payload = 'payload';
        $dropped = new Channel(1);
        $server = LoopbackHttpServer::start([
            static function (Socket $client) use ($dropped, $payload): void {
                $client->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: keep-alive\r\n\r\nwarm");

                $attempt = '';
                while (! str_contains($attempt, $payload)) {
                    $chunk = $client->recv(timeout: 2);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    $attempt .= $chunk;
                }

                $dropped->push($attempt);
            },
            ['body' => 'retried'],
        ]);
        $handler = new CurlStreamingHandler(maxIdleConnections: 1);
        $client = (new Factory)->setHandler($handler);
        $warm = $client->withOptions(['stream' => true])->get('http://127.0.0.1:' . $server->port);

        try {
            $this->assertSame('warm', $warm->body());
        } finally {
            $warm->close();
        }

        // Report unseekable so libcurl returns CURLE_SEND_FAIL_REWIND on PHP 8.6+ too, while rewind() still works for Guzzle's retry.
        $body = FnStream::decorate(Utils::streamFor($payload), [
            'getSize' => static fn (): ?int => null,
            'isSeekable' => static fn (): bool => false,
        ]);
        $callbacks = 0;
        $trailers = 0;
        $response = $client->timeout(0.5)->withOptions([
            'stream' => true,
            'expect' => false,
            'headers' => ['Content-Length' => (string) strlen($payload)],
            'body' => $body,
            'on_headers' => static function () use (&$callbacks): void {
                ++$callbacks;
                usleep(600000);
            },
            'on_trailers' => static function () use (&$trailers): void {
                ++$trailers;
            },
        ])->send('PUT', 'http://127.0.0.1:' . $server->port);

        try {
            $this->assertSame('retried', $response->body());
            $this->assertSame(1, $callbacks);
            $this->assertSame(1, $trailers);
            $this->assertStringStartsWith('GET / HTTP/1.1', (string) $server->request());
            $firstAttempt = $dropped->pop(2);
            $this->assertIsString($firstAttempt);
            $this->assertStringStartsWith('PUT / HTTP/1.1', $firstAttempt);
            $this->assertStringEndsWith("\r\n\r\n" . $payload, $firstAttempt);
            $retried = $server->request();
            $this->assertIsString($retried);
            $this->assertStringStartsWith('PUT / HTTP/1.1', $retried);
            $this->assertStringEndsWith("\r\n\r\n" . $payload, $retried);
        } finally {
            $response->close();
            $dropped->close();
        }
    }

    public function testOpenStreamingHandlerStatsRedactUrlCredentials(): void
    {
        $release = new Channel(1);
        $server = LoopbackHttpServer::start([
            static function (Socket $client) use ($release): void {
                $client->sendAll(
                    "HTTP/1.1 200 OK\r\n"
                    . "Content-Length: 4\r\n"
                    . "Connection: close\r\n\r\n"
                    . 'pa'
                );
                $release->pop(2);
                $client->sendAll('rt');
            },
        ]);
        $response = (new Factory)->withOptions([
            'stream' => true,
        ])->get('http://user:secret@127.0.0.1:' . $server->port . '/stream');

        try {
            $stats = $response->handlerStats();
            $this->assertSame(200, $response->status());
            $this->assertArrayHasKey('appconnect_time', $stats);
            $this->assertStringContainsString('/stream', (string) ($stats['url'] ?? ''));
            $this->assertStringNotContainsString('secret', (string) ($stats['url'] ?? ''));

            $release->push(true);
            $this->assertSame('part', $response->body());
        } finally {
            $release->close();
            $response->close();
        }
    }

    public function testRawCallbackThrowableMarksInterruptedHandleForDiscard(): void
    {
        $server = LoopbackHttpServer::start([['body' => 'unused']]);
        $factory = new class(new CurlFactory(1)) implements CurlFactoryInterface {
            public ?bool $interrupted = null;

            /**
             * Wrap the native handle factory.
             */
            public function __construct(private CurlFactory $factory)
            {
            }

            /**
             * Create a handle through the real factory.
             */
            public function create(RequestInterface $request, array $options): EasyHandle
            {
                return $this->factory->create($request, $options);
            }

            /**
             * Record whether the handle was marked interrupted before releasing it.
             */
            public function release(EasyHandle $easy): void
            {
                $this->interrupted = $easy->interrupted;
                $this->factory->release($easy);
            }
        };
        $handler = new CurlStreamingHandler;
        (new ReflectionProperty($handler, 'factory'))->setValue($handler, $factory);
        $failure = new RuntimeException('raw callback failed');

        try {
            (new Factory)->setHandler($handler)->withOptions([
                'stream' => true,
                'curl' => [
                    CURLOPT_PREREQFUNCTION => static function () use ($failure): int {
                        throw $failure;
                    },
                ],
            ])->get('http://127.0.0.1:' . $server->port);

            $this->fail('Expected the raw cURL callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($factory->interrupted);
    }

    #[DataProvider('requestExecutionModes')]
    public function testWrappedHeaderCancellationIsNotRecoveredOrRetried(bool $async): void
    {
        $server = LoopbackHttpServer::start();
        $failure = new CanceledException('header processing canceled');
        $events = new Dispatcher;
        $events->listen(ConnectionFailed::class, fn () => $this->fail('Cancellation dispatched a connection failure.'));
        $attempts = 0;
        $request = (new Factory($events))->async($async)
            ->beforeSending(static function () use (&$attempts): void {
                ++$attempts;
            })
            ->afterResponse(fn () => $this->fail('Cancellation recovered an HTTP response.'))
            ->retry(3, when: fn () => $this->fail('Cancellation reached the retry policy.'))
            ->withOptions(['on_headers' => static fn () => throw $failure]);

        try {
            $result = $request->get('http://127.0.0.1:' . $server->port);

            if ($async) {
                $result->wait();
            }

            $this->fail('Expected the callback cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $attempts);
        $this->assertNotNull($server->request());
    }

    /**
     * Provide synchronous and promise-based request execution.
     */
    public static function requestExecutionModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('trailerBodySizes')]
    public function testCancellationDuringTrailerProcessingClosesTheBodyAndPreservesTheException(int $size): void
    {
        $server = LoopbackHttpServer::start([['body' => str_repeat('x', $size)]]);
        $ready = new Channel(1);
        $waiting = new Channel(1);
        $cancellation = null;
        $body = null;
        $trailerBody = null;
        $request = (new Factory)->withOptions([
            'stream' => true,
            'on_headers' => static function (ResponseInterface $response) use (&$body): void {
                $body = $response->getBody();
            },
            'on_trailers' => static function (array $trailers, ResponseInterface $response) use ($ready, $waiting, &$cancellation, &$trailerBody): void {
                $trailerBody = $response->getBody();
                $ready->push(Coroutine::id());

                try {
                    $waiting->pop(2);
                } catch (CanceledException $exception) {
                    $cancellation = $exception;

                    throw $exception;
                }
            },
        ]);

        try {
            $results = parallel([
                'reader' => static function () use ($request, $server): ?CanceledException {
                    try {
                        $response = $request->get('http://127.0.0.1:' . $server->port);
                        $response->body();

                        return null;
                    } catch (CanceledException $exception) {
                        return $exception;
                    }
                },
                'cancel' => function () use ($ready): void {
                    $coroutine = $ready->pop(1);
                    $this->assertIsInt($coroutine);
                    usleep(1000);
                    $this->assertTrue(Coroutine::cancelById($coroutine, true));
                },
            ]);

            $this->assertInstanceOf(CanceledException::class, $results['reader']);
            $this->assertSame($cancellation, $results['reader']);
            $this->assertSame($body, $trailerBody);
            $this->assertFalse($body->isReadable());
        } finally {
            $body?->close();
            $ready->close();
            $waiting->close();
        }
    }

    /**
     * Provide transfers completing before exposure and during consumption.
     */
    public static function trailerBodySizes(): array
    {
        return [[5], [65536]];
    }

    public function testAHandledCancellationDoesNotCancelALaterRequest(): void
    {
        $server = LoopbackHttpServer::start([['body' => 'hello']]);
        $coroutine = Coroutine::id();
        Coroutine::create(static function () use ($coroutine): void {
            usleep(10000);
            Coroutine::cancelById($coroutine);
        });

        $this->assertFalse((new Channel(1))->pop(1));
        $this->assertTrue(Coroutine::isCanceled());

        $response = (new Factory)->withOptions(['stream' => true])->get('http://127.0.0.1:' . $server->port);

        $this->assertSame('hello', $response->body());
    }

    public function testCancelingTheDelayCancelsTheRequest(): void
    {
        $coroutine = Coroutine::id();
        Coroutine::create(static function () use ($coroutine): void {
            usleep(50000);
            Coroutine::cancelById($coroutine);
        });

        try {
            // The canceled delay ends the request before it connects.
            (new Factory)->withOptions(['stream' => true, 'delay' => 1500])->get('http://127.0.0.1:1');

            $this->fail('Expected the delay cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame('The streaming request was canceled.', $exception->getMessage());
        }
    }

    #[TestWith([5, true, false], 'small response read inside on_headers')]
    #[TestWith([65536, false, false], 'drained after headers')]
    #[TestWith([65536, true, false], 'drained inside on_headers')]
    #[TestWith([65536, false, true], 'isolated transport closed early')]
    public function testRetainedBodyReleasesTheFinishedTransfer(int $size, bool $readInHeaders, bool $closeEarly): void
    {
        $payload = str_repeat('x', $size);
        $server = LoopbackHttpServer::start([['body' => $payload]]);
        $factory = new Factory;
        $handle = $request = $received = null;
        $events = [];
        $progress = 0;
        $callback = static function () use (&$progress): void {
            ++$progress;
        };
        $capture = WeakReference::create($callback);
        $curl = [CURLOPT_PREREQFUNCTION => $this->observeHandle($handle)];
        if ($closeEarly) {
            $curl[CURLOPT_RESOLVE] = ["localhost:{$server->port}:127.0.0.1"];
        }

        $response = $factory->withOptions([
            'stream' => true,
            'curl' => $curl,
            'proxy' => '',
            'progress' => $callback,
            'on_headers' => static function (ResponseInterface $response, RequestInterface $sent) use (&$events, &$request, &$received, $readInHeaders): void {
                $request = WeakReference::create($sent);
                if ($readInHeaders) {
                    $received = $response->getBody()->getContents();
                }
                $events[] = 'headers';
            },
            'on_trailers' => static function () use (&$events): void {
                $events[] = 'trailers';
            },
            'on_stats' => static function () use (&$events): void {
                $events[] = 'stats';
            },
        ])->get('http://' . ($closeEarly ? 'localhost' : '127.0.0.1') . ':' . $server->port);
        $body = $response->toPsrResponse()->getBody();
        unset($response, $callback);

        try {
            if ($closeEarly) {
                $body->close();
                $this->assertSame(['headers', 'stats'], $events);
            } else {
                $this->assertSame($payload, $received ?? $body->getContents());
                $this->assertSame($readInHeaders ? ['headers', 'trailers', 'stats'] : ['headers', 'stats', 'trailers'], $events);
                $this->assertNotNull($handle->get());
                $factory->forgetConnectionHandlers();
            }

            $this->assertNull($handle->get());
            $this->assertNull($request->get());
            $this->assertGreaterThan(0, $progress);
            $this->assertNull($capture->get());
        } finally {
            $body->close();
        }
    }

    public function testIncompleteResponseDoesNotRetainTheDiscardedHandle(): void
    {
        $server = LoopbackHttpServer::start([static function (Socket $client): void {
            $client->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 20\r\nConnection: close\r\n\r\nshort");
        }]);
        $handler = new CurlStreamingHandler;
        $handle = null;
        $request = new Request('GET', 'http://127.0.0.1:' . $server->port);

        try {
            $response = $handler($request, ['curl' => [
                CURLOPT_PREREQFUNCTION => $this->observeHandle($handle),
            ]])->wait();
            $response->getBody()->getContents();
            $this->fail('Expected the incomplete transfer to fail.');
        } catch (ResponseTransferException $exception) {
            $this->assertSame(200, $exception->getResponse()->getStatusCode());
            $this->assertNull($handle->get());
        }
    }

    /**
     * Observe the native transfer without keeping it alive.
     */
    private function observeHandle(?WeakReference &$handle): Closure
    {
        return static function (CurlHandle $native) use (&$handle): int {
            $handle = WeakReference::create($native);

            return CURL_PREREQFUNC_OK;
        };
    }

    public function testAbandonedResponseBodyIsReleasedWithoutCyclicGarbageCollection(): void
    {
        $handle = null;
        $handler = new CurlStreamingHandler;
        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $server = LoopbackHttpServer::start();
            $response = (new Factory)->setHandler($handler)->withOptions([
                'stream' => true,
                'curl' => [CURLOPT_PREREQFUNCTION => $this->observeHandle($handle)],
            ])->get('http://127.0.0.1:' . $server->port);
            $body = WeakReference::create($response->toPsrResponse()->getBody());

            unset($response);

            $this->assertNull($body->get());
            $this->assertNull($handle->get());
            $this->assertNotNull($server->request());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }
        }
    }

    public function testNativeWaitReportsDataArrivingBetweenPerformAndSelect(): void
    {
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $this->assertTrue($server->bind('127.0.0.1', 0));
        $this->assertTrue($server->listen());
        $url = 'http://127.0.0.1:' . $server->getsockname()['port'];
        $sendChunk = new Channel(1);
        $chunkSent = new Channel(1);

        try {
            parallel([
                function () use ($url, $sendChunk, $chunkSent): void {
                    $headersReceived = false;
                    $body = '';
                    $handle = curl_init($url);
                    $multi = curl_multi_init();
                    curl_setopt_array($handle, [
                        CURLOPT_PROXY => '',
                        CURLOPT_TIMEOUT => 3,
                        CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $header) use (&$headersReceived): int {
                            $headersReceived = $headersReceived || $header === "\r\n";

                            return strlen($header);
                        },
                        CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$body): int {
                            $body .= $chunk;

                            return strlen($chunk);
                        },
                    ]);
                    curl_multi_add_handle($multi, $handle);

                    try {
                        do {
                            curl_multi_exec($multi, $running);

                            if ($running && ! $headersReceived) {
                                curl_multi_select($multi, 0.1);
                            }
                        } while ($running && ! $headersReceived);

                        $this->assertTrue($headersReceived);
                        // The provider writes between perform and select and keeps the socket open.
                        foreach (['A', 'AB'] as $expectedBody) {
                            $this->assertTrue($sendChunk->push(true));
                            $this->assertTrue($chunkSent->pop(2));
                            $this->assertGreaterThan(0, curl_multi_select($multi, 0.1));
                            $this->assertSame(CURLM_OK, curl_multi_exec($multi, $running));
                            $this->assertSame($expectedBody, $body);
                        }

                        $this->assertSame(0, $running);
                    } finally {
                        $sendChunk->close();
                        curl_multi_remove_handle($multi, $handle);
                        curl_multi_close($multi);
                    }
                },
                function () use ($server, $sendChunk, $chunkSent): void {
                    $client = $server->accept(2);
                    $this->assertInstanceOf(Socket::class, $client);

                    try {
                        $request = '';

                        while (! str_contains($request, "\r\n\r\n")) {
                            $chunk = $client->recv(timeout: 2);
                            $this->assertIsString($chunk);
                            $this->assertNotSame('', $chunk);
                            $request .= $chunk;
                        }

                        $client->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n");
                        foreach (['A', 'B'] as $chunk) {
                            if ($sendChunk->pop(2) !== true) {
                                return;
                            }

                            $this->assertSame(1, $client->sendAll($chunk));
                            $chunkSent->push(true);
                        }

                        $sendChunk->pop(2);
                    } finally {
                        $client->close();
                    }
                },
            ]);
        } finally {
            $server->close();
        }
    }

    public function testEmptyWriteDoesNotPauseAnActiveStreamingSink(): void
    {
        $server = LoopbackHttpServer::start();
        $handle = curl_init('http://127.0.0.1:' . $server->port);
        $sink = new CurlStreamingSink;
        $sink->setHandle($handle);

        try {
            curl_setopt_array($handle, [
                CURLOPT_PROXY => '',
                CURLOPT_TIMEOUT => 2,
                CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $header) use ($sink): int {
                    if ($header === "\r\n") {
                        $sink->write('');
                    }

                    return strlen($header);
                },
                CURLOPT_WRITEFUNCTION => static fn (CurlHandle $handle, string $chunk): int => $sink->write($chunk),
            ]);

            $this->assertTrue(curl_exec($handle));
            $this->assertSame('OK', $sink->getContents());
        } finally {
            $sink->setHandle(null);
        }
    }

    public function testMixedReadSizesPreserveTheBodyAndItsPosition(): void
    {
        $payload = str_repeat('0123456789', 4096);
        $server = LoopbackHttpServer::start([['body' => $payload]]);
        $response = (new Factory)->withOptions(['stream' => true])->get('http://127.0.0.1:' . $server->port);

        try {
            $body = $response->toPsrResponse()->getBody();
            $received = '';

            foreach ([1, 0, 7, 8192, 13, 65536] as $length) {
                $chunk = $body->read($length);
                $this->assertLessThanOrEqual($length, strlen($chunk));
                $this->assertSame(substr($payload, strlen($received), strlen($chunk)), $chunk);
                $received .= $chunk;
                $this->assertSame(strlen($received), $body->tell());
            }

            $this->assertSame($payload, $received . $body->getContents());
            $this->assertSame(strlen($payload), $body->tell());
            $this->assertTrue($body->eof());
            $this->assertSame('', $body->read(8192));
            $this->assertSame(strlen($payload), $body->tell());
        } finally {
            $response->close();
        }
    }

    public function testSlowConsumersPauseDownloadsAndMayContinueBeyondTheHeaderTimeout(): void
    {
        $payload = str_repeat('streamed content ', 131072);
        $server = LoopbackHttpServer::start([['body' => $payload]]);
        $downloaded = 0;
        $response = (new Factory)->timeout(0.5)->withOptions([
            'stream' => true,
            'read_timeout' => 0,
            'progress' => static function (int $total, int $received) use (&$downloaded): void {
                $downloaded = $received;
            },
        ])->get('http://127.0.0.1:' . $server->port);

        try {
            $body = $response->toPsrResponse()->getBody();
            $first = $body->read(1);
            $pausedAt = $downloaded;
            $this->assertGreaterThan(0, $pausedAt);
            $this->assertLessThan(strlen($payload), $pausedAt);
            $buffer = (new ReflectionProperty($body, 'buffer'))->getValue($body);
            $pending = (new ReflectionProperty($body, 'pending'))->getValue($body);
            // BufferStream's 16 KiB high-water mark plus one CURL_MAX_WRITE_SIZE callback.
            $this->assertLessThanOrEqual(32768, $buffer->getSize() + strlen($pending));

            // Allow the origin to progress while the caller holds its first byte.
            usleep(600000);
            $this->assertSame($pausedAt, $downloaded);
            $this->assertSame($payload, $first . $body->getContents());
        } finally {
            $response->close();
        }
    }
}
