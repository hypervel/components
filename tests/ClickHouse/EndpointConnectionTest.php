<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConfigurationUrlParser;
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

use function array_keys;
use function array_map;
use function array_replace;
use function usleep;

class EndpointConnectionTest extends TestCase
{
    public function testARefusedConnectionAdvancesToTheNextCandidate(): void
    {
        $received = [];
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received[] = $port;
            $response->end("26.11.17.11\n");
        }, function (array &$servers) use (&$received): void {
            $selector = $this->selector($servers);
            $first = $selector->write[0]->port;
            $servers[$first]->shutdown();
            unset($servers[$first]);
            $transport = $selector->connect();

            try {
                $this->assertSame('26.11.17.11', $transport->getServerVersion());
                $this->assertSame([$selector->write[1]->port], $received);
                $this->assertTrue($transport->ping());
            } finally {
                $transport->close();
            }
        });
    }

    #[DataProvider('terminalResponses')]
    public function testConfigurationAndProtocolFailuresDoNotTryAnotherEndpoint(int $status, string $body, string $exceptionClass, int $code): void
    {
        $received = [];
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use ($status, $body, &$received): void {
            $received[] = $port;
            $response->status($status);
            $response->end($body);
        }, function (array $servers) use ($exceptionClass, $code, &$received): void {
            $selector = $this->selector($servers);

            try {
                $selector->connect();
                $this->fail('Configuration and protocol failures must be terminal.');
            } catch (Throwable $exception) {
                $this->assertInstanceOf($exceptionClass, $exception);
                $this->assertSame($code, $exception->getCode());
            }

            $this->assertSame([$selector->write[0]->port], $received);
        });
    }

    /**
     * Supply failures that cannot be resolved through endpoint failover.
     */
    public static function terminalResponses(): iterable
    {
        yield 'unsupported version' => [200, "26.10.28.11\n", InvalidArgumentException::class, 0];
        yield 'unrelated HTTP service' => [200, 'not a version', ConnectionException::class, 0];
        yield 'authentication' => [401, 'Code: 516. DB::Exception: Authentication failed.', ClickHouseException::class, 516];
        yield 'redirect' => [302, '', ClickHouseException::class, 0];
        yield 'server error' => [500, 'Code: 115. DB::Exception: Unknown setting.', ClickHouseException::class, 115];
    }

    public function testEachCandidateIsAttemptedOnceAndTheLastNativeFailureSurfaces(): void
    {
        $received = [];
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received[] = $port;
            $response->close();
        }, function (array $servers) use (&$received): void {
            $selector = $this->selector($servers);

            try {
                $selector->connect();
                $this->fail('Failed candidates must not be accepted or retried indefinitely.');
            } catch (ConnectionException $exception) {
                $this->assertSame(CURLE_GOT_NOTHING, $exception->getCode());
                $this->assertSame($selector->write[1]->url(), $exception->endpoint);
            }

            $this->assertSame([$selector->write[0]->port, $selector->write[1]->port], $received);
        });
    }

    public function testCandidatesShareTheEstablishmentBudgetInsteadOfMultiplyingIt(): void
    {
        $received = [];
        $release = new Channel(1);
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use ($release, &$received): void {
            $received[] = $port;
            $release->pop(5);
            $response->end("26.11.17.11\n");
        }, function (array $servers) use ($release, &$received): void {
            $selector = $this->selector($servers, ['connect_timeout' => 0.1]);

            try {
                $selector->connect();
                $this->fail('The second candidate must not receive a fresh connection budget.');
            } catch (ConnectionException $exception) {
                $this->assertSame(CURLE_OPERATION_TIMEDOUT, $exception->getCode());
                $this->assertSame($selector->write[1]->url(), $exception->endpoint);
                $this->assertSame([$selector->write[0]->port], $received);
            } finally {
                $release->push(true, 0);
            }
        });
    }

    #[DataProvider('cancellationModes')]
    public function testCancellationNeverAdvancesToAnotherEndpoint(bool $throwException): void
    {
        $received = [];
        $entered = new Channel(1);
        $release = new Channel(1);
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use ($entered, $release, &$received): void {
            $received[] = $port;
            $entered->push(true, 5);
            $release->pop(5);
            $response->end("26.11.17.11\n");
        }, function (array $servers) use ($throwException, $entered, $release, &$received): void {
            $selector = $this->selector($servers);
            $failure = null;
            $clientId = Coroutine::create(static function () use ($selector, &$failure): void {
                try {
                    $selector->connect()->close();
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

                $this->assertInstanceOf(CanceledException::class, $failure);
                $this->assertSame([$selector->write[0]->port], $received);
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
     * Supply the native return and exception cancellation modes.
     */
    public static function cancellationModes(): iterable
    {
        yield 'return mode' => [false];
        yield 'exception mode' => [true];
    }

    public function testMixedConnectTimeoutsUseTheMaximumCandidateBudget(): void
    {
        $received = [];
        $slowPort = null;
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use (&$received, &$slowPort): void {
            $received[] = $port;

            if ($port === $slowPort) {
                usleep(80_000);
                $response->close();

                return;
            }

            $response->end("26.11.17.11\n");
        }, function (array $servers) use (&$received, &$slowPort): void {
            $ports = array_keys($servers);
            $slowPort = $ports[0];

            do {
                $selector = $this->selector($servers, [
                    'write' => [
                        ['port' => $ports[0], 'connect_timeout' => 0.05],
                        ['port' => $ports[1], 'connect_timeout' => 1.0],
                    ],
                ]);
            } while ($selector->write[0]->port !== $slowPort);

            $transport = $selector->connect();

            try {
                $this->assertSame('26.11.17.11', $transport->getServerVersion());
                $this->assertSame([$ports[0], $ports[1]], $received);
            } finally {
                $transport->close();
            }
        });
    }

    public function testOpeningAReadEndpointDoesNotContactTheWriter(): void
    {
        $received = [];
        $this->withServers(static function (int $port, HttpRequest $request, HttpResponse $response) use (&$received): void {
            $received[] = $port;
            $response->end("26.11.17.11\n");
        }, function (array $servers) use (&$received): void {
            $ports = array_keys($servers);
            $selector = $this->selector($servers, ['read' => ['port' => $ports[0]], 'write' => ['port' => $ports[1]]]);
            $transport = $selector->connect(read: true);

            try {
                $this->assertSame('26.11.17.11', $transport->getServerVersion());
                $this->assertSame([$ports[0]], $received);
            } finally {
                $transport->close();
            }
        });
    }

    /**
     * Preserve the production candidate order while controlling each physical peer.
     *
     * @param array<int, Server> $servers
     */
    protected function selector(array $servers, array $config = []): EndpointSelector
    {
        return new EndpointSelector(array_replace([
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'database' => 'analytics',
            'username' => 'test-user',
            'password' => 'test-password',
            'write' => array_map(static fn (int $port): array => ['port' => $port], array_keys($servers)),
        ], $config), new ConfigurationUrlParser);
    }

    /**
     * Own two isolated peers whose roles are chosen after normal configuration parsing.
     *
     * @param Closure(int, HttpRequest, HttpResponse): void $handler
     * @param Closure(array<int, Server>): void $test
     */
    protected function withServers(Closure $handler, Closure $test): void
    {
        $servers = [];
        $serverIds = [];

        try {
            for ($i = 0; $i < 2; ++$i) {
                $server = new Server('127.0.0.1', 0);
                $port = $server->port;
                $server->handle('/', static function (HttpRequest $request, HttpResponse $response) use ($handler, $port): void {
                    $handler($port, $request, $response);
                });
                $servers[$port] = $server;
                $serverIds[] = Coroutine::create(static fn (): bool => $server->start());
            }

            // The array owns the listeners so a test can release one before connecting.
            unset($server);

            $test($servers);
        } finally {
            foreach ($servers as $server) {
                $server->shutdown();
            }

            foreach ($serverIds as $serverId) {
                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }
}
