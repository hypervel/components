<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\TransferStats;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Tests\Http\Fixtures\LoopbackHttpServer;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http\Server;
use Swoole\Coroutine\Socket;
use Swoole\Http\Request;
use Swoole\Http\Response;

use function gzencode;
use function hrtime;
use function str_repeat;
use function strlen;
use function usleep;

class SwooleConnectionTest extends TestCase
{
    use VerifiesDoubles;

    public function testNestedStatsCanReuseTheSocketAndChangeDecoding(): void
    {
        $encoded = gzencode("decoded\0data");
        $server = new Server('127.0.0.1', 0, false, false);
        $server->set(['http_compression' => false]);
        $server->handle('/', static function (Request $request, Response $response) use ($encoded): void {
            $response->header('Content-Encoding', 'gzip');
            $response->end($encoded);
        });
        EngineCoroutine::create(fn () => $server->start());
        $factory = (new Factory)->registerConnection('api', [
            'base_uri' => "http://127.0.0.1:{$server->port}", 'transport' => 'swoole', 'max_idle_handles' => 1,
        ]);
        $raw = null;
        try {
            $decoded = $factory->connection('api')->withOptions([
                'decode_content' => 'gzip',
                'on_stats' => static function () use ($factory, &$raw): void {
                    $raw = $factory->connection('api')->withOptions(['decode_content' => false])->get('/');
                },
            ])->get('/');

            $this->assertSame("decoded\0data", $decoded->body());
            $this->assertSame('gzip', $decoded->header('x-encoded-content-encoding'));
            $this->assertSame((string) strlen($encoded), $decoded->header('x-encoded-content-length'));
            $this->assertArrayNotHasKey('content-length', $decoded->headers());
            $this->assertArrayNotHasKey('content-encoding', $decoded->headers());
            $this->assertSame($encoded, $raw->body());
            $this->assertSame('gzip', $raw->header('Content-Encoding'));
            $this->assertSame($raw->handlerStats()['local_port'], $decoded->handlerStats()['local_port']);
        } finally {
            $factory->forgetConnectionHandlers();
            $server->shutdown();
        }
    }

    public function testIdleCapacityIsSharedAcrossOriginsButNotAcrossNames(): void
    {
        $servers = [new Server('127.0.0.1', 0, false, false), new Server('127.0.0.1', 0, false, false)];
        foreach ($servers as $server) {
            $server->handle('/', static function (Request $request, Response $response): void {
                $response->end($request->server['request_uri'] === '/large' ? str_repeat('x', 1048577) : 'ok');
            });
            EngineCoroutine::create(fn () => $server->start());
        }

        $config = ['transport' => 'swoole', 'max_idle_handles' => 1];
        $factory = (new Factory)->registerConnection('api', $config)->registerConnection('other', $config);
        $send = static fn (int $origin, string $name = 'api', string $path = '/') => $factory->connection($name)
            ->get("http://127.0.0.1:{$servers[$origin]->port}{$path}");
        try {
            $first = $send(0)->handlerStats()['local_port'];
            $this->assertNotSame($first, $send(0, 'other')->handlerStats()['local_port']);
            $this->assertSame($first, $send(0)->handlerStats()['local_port']);
            $send(1);
            $large = $send(0, path: '/large');
            $this->assertSame(1048577, strlen($large->body()));
            $this->assertNotSame($first, $large->handlerStats()['local_port']);
            $this->assertNotSame($large->handlerStats()['local_port'], $send(0)->handlerStats()['local_port']);
        } finally {
            $factory->forgetConnectionHandlers();
            foreach ($servers as $server) {
                $server->shutdown();
            }
        }
    }

    public function testAReplacedHandlerClosesItsActiveSocketOnlyAfterTheResponse(): void
    {
        $factory = new Factory;
        $closed = new Channel(1);
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use ($factory, $closed): void {
                $factory->registerConnection('api');
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\ndone");
                $closed->push($socket->recv(timeout: 1));
            },
        ]);
        $factory->registerConnection('api', ['transport' => 'swoole']);
        try {
            $response = $factory->connection('api')->get("http://127.0.0.1:{$server->port}");
            $this->assertSame('done', $response->body());
            $this->assertSame('', $closed->pop(2));
        } finally {
            $factory->forgetConnectionHandlers();
            $server->close();
            $closed->close();
        }
    }

    public function testStartupTimeoutHasNoEvidenceFromThePreviousTransfer(): void
    {
        $server = LoopbackHttpServer::start([
            static fn (Socket $socket) => $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nwarm"),
        ]);
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole', 'base_uri' => "http://127.0.0.1:{$server->port}"]);
        $stats = null;
        try {
            $this->assertSame('warm', $factory->connection('api')->get('/')->body());
            Coroutine::afterCreated(static function (): void {
                // Exhaust the deadline synchronously, before the child starts native I/O.
                $until = hrtime(true) + 5_000_000;
                while (hrtime(true) < $until);
            });

            $factory->connection('api')->timeout(0.001)->withOptions([
                'on_stats' => static function (TransferStats $transfer) use (&$stats): void {
                    $stats = $transfer->getHandlerStats();
                },
            ])->get('/next');
            $this->fail('Expected startup to exhaust the deadline.');
        } catch (ConnectionException $exception) {
            $this->assertInstanceOf(ConnectTimeoutException::class, $exception->getPrevious());
            $this->assertArrayNotHasKey('request_size', $stats);
            $this->assertArrayNotHasKey('pretransfer_time', $stats);
        } finally {
            $factory->forgetConnectionHandlers();
            $server->close();
        }
    }

    #[TestWith([0.05, 1])]
    #[TestWith([0.05, 0])]
    #[TestWith([0, 0.05])]
    public function testHandshakeIsBoundedByTheFirstActiveDeadline(float $connect, float $total): void
    {
        $socket = $this->listen();
        try {
            (new Factory)->transport(HttpTransport::Swoole)->connectTimeout($connect)->timeout($total)
                ->get('https://127.0.0.1:' . $socket->getsockname()['port']);
            $this->fail('Expected a TLS handshake timeout.');
        } catch (ConnectionException $exception) {
            $this->assertInstanceOf(ConnectTimeoutException::class, $exception->getPrevious());
        } finally {
            $socket->close();
        }
    }

    public function testARefusedConnectionIsNotATimeout(): void
    {
        $socket = new Socket(AF_INET, SOCK_STREAM, 0);
        $socket->bind('127.0.0.1', 0);

        try {
            (new Factory)->transport(HttpTransport::Swoole)->get('http://127.0.0.1:' . $socket->getsockname()['port']);
            $this->fail('Expected a refused connection.');
        } catch (ConnectionException $exception) {
            $this->assertSame(ConnectException::class, $exception->getPrevious()::class);
            $this->assertSame(SOCKET_ECONNREFUSED, $exception->getPrevious()->getPrevious()->getCode());
        } finally {
            $socket->close();
        }
    }

    public function testAConnectedRequestCanOutliveTheConnectDeadline(): void
    {
        $server = LoopbackHttpServer::start([['delay' => 0.1]]);
        try {
            $response = (new Factory)->transport(HttpTransport::Swoole)->connectTimeout(0.025)->timeout(2)
                ->get("http://127.0.0.1:{$server->port}");
            $this->assertSame('OK', $response->body());
        } finally {
            $server->close();
        }
    }

    #[TestWith(["Content-Length: 99999\r\n"])]
    #[TestWith(["Content-Type: text/event-stream\r\n"])]
    public function testPartialDataDoesNotExtendTheTotalOrPoisonTheNextRequest(string $headers): void
    {
        $finished = false;
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use ($headers, &$finished): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\n{$headers}\r\n");
                for ($index = 0; $index < 30; ++$index) {
                    if ($socket->sendAll('x') === false) {
                        return;
                    }
                    usleep(10000);
                }
                $finished = true;
            },
            ['body' => 'recovered'],
        ]);
        $factory = (new Factory)->registerConnection('api', ['transport' => 'swoole', 'base_uri' => "http://127.0.0.1:{$server->port}"]);
        try {
            try {
                $factory->connection('api')->timeout(0.075)->get('/slow');
                $this->fail('Expected a response timeout.');
            } catch (ConnectionException $exception) {
                $this->assertInstanceOf(NetworkTimeoutException::class, $exception->getPrevious());
                $this->assertFalse($finished);
            }
            $this->assertSame('recovered', $factory->connection('api')->get('/fast')->body());
        } finally {
            $server->close();
        }
    }

    #[TestWith(['delay'])]
    #[TestWith(['handshake'])]
    #[TestWith(['upload'])]
    #[TestWith(['receive'])]
    public function testParentCancellationStopsTheActivePhaseAndSkipsRetry(string $phase): void
    {
        $socket = $this->listen();
        $parent = Coroutine::id();
        $attempts = [];
        $request = (new Factory)->transport(HttpTransport::Swoole)->timeout(2)
            ->retry(2, when: fn () => $this->fail('Cancellation reached the retry predicate.'))
            ->withOptions([
                'delay' => $phase === 'delay' ? 1500 : 0,
                'expect' => false,
                'on_stats' => static function (TransferStats $stats) use (&$attempts): void {
                    $attempts[] = $stats->getHandlerStats();
                },
            ]);
        if ($phase === 'upload') {
            $request->withBody(str_repeat('x', 8 * 1024 * 1024));
        }
        $url = ($phase === 'handshake' ? 'https' : 'http') . '://127.0.0.1:' . $socket->getsockname()['port'];
        $peer = Coroutine::create(static function () use ($phase, $socket, $parent): void {
            if ($phase === 'delay') {
                Coroutine::sleep(0.075);
                EngineCoroutine::cancelById($parent);

                return;
            }

            $client = $socket->accept(1);
            if ($client === false) {
                return;
            }
            try {
                if (strlen((string) $client->recv(1, 1)) === 1) {
                    EngineCoroutine::cancelById($parent);
                }
            } finally {
                $client->close();
            }
        });
        try {
            $request->post($url);
            $this->fail('Expected cancellation.');
        } catch (CanceledException) {
            $this->assertCount($phase === 'delay' ? 0 : 1, $attempts);
            $this->assertSame($phase === 'upload' || $phase === 'receive', isset($attempts[0]['pretransfer_time']));
            $this->assertSame($phase === 'receive', isset($attempts[0]['request_size']));
        } finally {
            $socket->close();
            Coroutine::join([$peer], 2);
        }
    }

    public function testEventStreamCancellationSurvivesThrowingStats(): void
    {
        $parent = Coroutine::id();
        $failure = new RuntimeException('Stats failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure));
        Container::getInstance()->instance(ExceptionHandler::class, $handler);
        $server = LoopbackHttpServer::start([
            static function (Socket $socket) use ($parent): void {
                $socket->sendAll("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\ndata: first\n\n");
                usleep(25000);
                EngineCoroutine::cancelById($parent, throwException: true);
            },
        ]);
        $error = null;
        try {
            (new Factory)->transport(HttpTransport::Swoole)->timeout(2)->withOptions([
                'on_stats' => static function (TransferStats $transfer) use (&$error, $failure): void {
                    $error = $transfer->getHandlerErrorData();
                    throw $failure;
                },
            ])->get("http://127.0.0.1:{$server->port}");
            $this->fail('Expected cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($exception, $error);
        } finally {
            $server->close();
        }
    }

    /**
     * Accept TCP connections in the kernel without reading any bytes.
     */
    private function listen(): Socket
    {
        $socket = new Socket(AF_INET, SOCK_STREAM, 0);
        $this->assertTrue($socket->bind('127.0.0.1', 0));
        $this->assertTrue($socket->listen());

        return $socket;
    }
}
