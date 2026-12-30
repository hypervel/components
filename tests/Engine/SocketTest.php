<?php

declare(strict_types=1);

namespace Hypervel\Tests\Engine;

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Engine\SocketInterface;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Exceptions\SocketClosedException;
use Hypervel\Engine\Exceptions\SocketConnectException;
use Hypervel\Engine\Exceptions\SocketTimeoutException;
use Hypervel\Engine\SafeSocket;
use Hypervel\Engine\Socket;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Server;
use Swoole\Coroutine\Socket as SwooleSocket;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function hrtime;
use function Hypervel\Coroutine\go;
use function pack;
use function str_repeat;
use function strlen;
use function substr;
use function swoole_coroutine_socketpair;
use function usleep;

class SocketTest extends TestCase
{
    use VerifiesDoubles;

    public function testSocketConnectFailed(): void
    {
        $server = new SwooleSocket(AF_INET, SOCK_STREAM, 0);
        $server->bind('127.0.0.1', 0);
        $port = $server->getsockname()['port'];
        $factory = new Socket\SocketFactory;
        $pending = [];

        try {
            try {
                $factory->make(new Socket\SocketOption('127.0.0.1', $port));
                $this->fail('Expected a refused connection.');
            } catch (SocketConnectException $exception) {
                $this->assertSame(SOCKET_ECONNREFUSED, $exception->getCode());
                $this->assertSame('Connection refused', $exception->getMessage());
            }

            // Leave the accept queue full so the next connection times out locally.
            $server->listen(1);
            $option = new Socket\SocketOption('127.0.0.1', $port, 0.2);
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                $pending[] = $factory->make($option);
            }

            $this->fail('Expected a connection timeout.');
        } catch (SocketConnectException $exception) {
            $this->assertSame(SOCKET_ETIMEDOUT, $exception->getCode());
            $this->assertStringContainsString('timed out', $exception->getMessage());
        } finally {
            foreach ($pending as $socket) {
                $socket->close();
            }
            $server->close();
        }
    }

    public function testSafeSocketSendAndRecvPacket(): void
    {
        $server = new Server('127.0.0.1', 0);
        $p = function (string $data): string {
            return pack('N', strlen($data)) . $data;
        };
        $server->set($this->packetProtocol());

        $this->withServer(
            $server,
            function (Server\Connection $connection, array &$serverErrors) use ($p): void {
                $socket = new SafeSocket($connection->exportSocket(), 65535);

                while (true) {
                    try {
                        $body = $socket->recvPacket();

                        if (empty($body)) {
                            $socket->close();
                            break;
                        }

                        go(function () use ($socket, $body, $p, &$serverErrors): void {
                            try {
                                $body = substr($body, 4);
                                $socket->sendAll($p($body === 'ping' ? 'pong' : $body));
                            } catch (Throwable $exception) {
                                $serverErrors[] = $exception;
                            }
                        });
                    } catch (Throwable $exception) {
                        $socket->close();

                        if (! $exception instanceof SocketClosedException) {
                            $serverErrors[] = $exception;
                        }

                        break;
                    }
                }
            },
            function (int $port) use ($p): void {
                $socket = $this->connect($port);

                try {
                    for ($i = 0; $i < 200; ++$i) {
                        $socket->sendAll($p(str_repeat('s', 10240)), 1);
                    }

                    for ($i = 0; $i < 200; ++$i) {
                        $socket->recvPacket(1);
                    }
                } finally {
                    $socket->close();
                }
            },
        );
    }

    public function testSafeSocketBroken(): void
    {
        $server = new Server('127.0.0.1', 0);
        $closed = new Channel(1);
        $p = function (string $data): string {
            return pack('N', strlen($data)) . $data;
        };
        $server->set($this->packetProtocol());

        $this->withServer(
            $server,
            function (Server\Connection $connection, array &$serverErrors) use ($p, $closed): void {
                $socket = new SafeSocket($connection->exportSocket(), 65535);

                while (true) {
                    try {
                        $body = $socket->recvPacket();

                        if (empty($body)) {
                            $socket->close();
                            break;
                        }

                        go(function () use ($socket, $body, $p, &$serverErrors): void {
                            try {
                                $body = substr($body, 4);
                                $socket->sendAll($p($body === 'ping' ? 'pong' : $body));
                            } catch (Throwable $exception) {
                                $serverErrors[] = $exception;
                            }
                        });
                    } catch (Throwable $exception) {
                        $socket->close();

                        if (! $exception instanceof SocketClosedException) {
                            $serverErrors[] = $exception;
                        }

                        break;
                    }
                }

                $closed->push(true);
            },
            function (int $port) use ($p, $closed): void {
                $socket = $this->connect($port);

                try {
                    $socket->sendAll($p(str_repeat('s', 10240)), 1);
                    $socket->recvPacket(1);
                    $socket->sendAll($p(str_repeat('s', 10240)), 1);
                    $socket->recvPacket(1);
                } finally {
                    $socket->close();
                }

                $this->assertTrue($closed->pop(0.5));
            },
        );
    }

    public function testSafeSocketBrokenDontThrow(): void
    {
        $server = new Server('127.0.0.1', 0);
        $closed = new Channel(1);
        $p = function (string $data): string {
            return pack('N', strlen($data)) . $data;
        };
        $server->set($this->packetProtocol());

        $this->withServer(
            $server,
            function (Server\Connection $connection, array &$serverErrors) use ($p, $closed): void {
                $socket = new SafeSocket($connection->exportSocket(), 65535, false);

                while (true) {
                    $body = $socket->recvPacket();

                    if (empty($body)) {
                        $socket->close();
                        break;
                    }

                    go(function () use ($socket, $body, $p, &$serverErrors): void {
                        try {
                            $body = substr($body, 4);
                            $socket->sendAll($p($body === 'ping' ? 'pong' : $body));
                        } catch (Throwable $exception) {
                            $serverErrors[] = $exception;
                        }
                    });
                }

                $closed->push(true);
            },
            function (int $port) use ($p, $closed): void {
                $socket = $this->connect($port);

                try {
                    $socket->sendAll($p(str_repeat('s', 10240)), 1);
                    $socket->recvPacket(1);
                    $socket->sendAll($p(str_repeat('s', 10240)), 1);
                    $socket->recvPacket(1);
                } finally {
                    $socket->close();
                }

                $this->assertTrue($closed->pop(0.5));
            },
        );
    }

    public function testSocketGetOption(): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->set($this->packetProtocol());

        $this->withServer(
            $server,
            fn (Server\Connection $connection) => $connection->close(),
            function (int $port): void {
                $option = new Socket\SocketOption(
                    '127.0.0.1',
                    $port,
                    protocol: $this->packetProtocol(),
                );
                $socket = (new Socket\SocketFactory)->make($option);

                try {
                    $this->assertSame($option, $socket->getSocketOption());
                } finally {
                    $socket->close();
                }
            },
        );
    }

    public function testServerHandlerExceptionSurfacesInTheParent(): void
    {
        $server = new Server('127.0.0.1', 0);
        $handled = new Channel(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('expected server handler failure');

        $this->withServer(
            $server,
            function () use ($handled): never {
                $handled->push(true);

                throw new RuntimeException('expected server handler failure');
            },
            function (int $port) use ($handled): void {
                $socket = (new Socket\SocketFactory)->make(
                    new Socket\SocketOption('127.0.0.1', $port),
                );

                try {
                    $this->assertTrue($handled->pop(0.5));
                } finally {
                    $socket->close();
                }
            },
        );
    }

    public function testClientFailureStillShutsDownTheServer(): void
    {
        $server = new Server('127.0.0.1', 0);
        $coroutinesBefore = SwooleCoroutine::stats()['coroutine_num'];

        try {
            $this->withServer(
                $server,
                fn (Server\Connection $connection) => $connection->close(),
                function (int $port): never {
                    $socket = (new Socket\SocketFactory)->make(
                        new Socket\SocketOption('127.0.0.1', $port),
                    );

                    try {
                        throw new RuntimeException('expected client failure');
                    } finally {
                        $socket->close();
                    }
                },
            );

            $this->fail('The client failure should escape the server boundary.');
        } catch (RuntimeException $exception) {
            $this->assertSame('expected client failure', $exception->getMessage());
        }

        $this->assertSame(
            $coroutinesBefore,
            SwooleCoroutine::stats()['coroutine_num'],
        );
    }

    public function testSafeSocketClosesAfterANativeSendFailure(): void
    {
        $server = new Server('127.0.0.1', 0);
        $peerClosed = new Channel(2);

        $this->withServer(
            $server,
            function (Server\Connection $connection) use ($peerClosed): void {
                $connection->close();
                $peerClosed->push(true);
            },
            function (int $port) use ($peerClosed): void {
                foreach ([true, false] as $throw) {
                    $nativeSocket = (new Socket\SocketFactory)->make(
                        new Socket\SocketOption('127.0.0.1', $port),
                    );
                    $this->assertInstanceOf(SwooleSocket::class, $nativeSocket);
                    $socket = new SafeSocket($nativeSocket, throw: $throw);

                    try {
                        $this->assertTrue($peerClosed->pop(0.5));
                        $this->driveSafeSocketToTerminalSendFailure($socket);

                        if ($throw) {
                            try {
                                $socket->sendAll('after-close');
                            } catch (SocketClosedException) {
                                continue;
                            }

                            $this->fail('A closed SafeSocket should reject later sends.');
                        } else {
                            $this->assertFalse($socket->sendAll('after-close'));
                        }
                    } finally {
                        $socket->close();
                    }
                }
            },
        );
    }

    public function testSafeSocketClosesAndReportsWhenItsLoggerFails(): void
    {
        $sendFailure = new RuntimeException('Send failed.');
        $loggingFailure = new RuntimeException('Logging failed.');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($loggingFailure));
        $container = new Container;
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('critical')->with((string) $sendFailure)->throws($loggingFailure);
        $nativeSocket = new FailingSendSocket($sendFailure);
        $socket = new SafeSocket($nativeSocket, logger: $logger);
        /** @var Channel $channel */
        $channel = (new ReflectionProperty($socket, 'channel'))->getValue($socket);
        $loop = new ReflectionProperty($socket, 'loop');

        try {
            $socket->sendAll('payload');

            $deadline = hrtime(true) + 500_000_000;

            while ($loop->getValue($socket) === true && hrtime(true) < $deadline) {
                usleep(100);
            }

            $this->assertFalse($loop->getValue($socket));
            $this->assertTrue($channel->isClosed());

            // Closing an already closed native socket fails.
            $this->assertFalse($nativeSocket->close());
        } finally {
            $nativeSocket->close();
        }
    }

    public function testCancelingAQueuedSendLeavesOtherWritesIntact(): void
    {
        [$writer, $reader] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
        $writer->setOption(SOL_SOCKET, SO_SNDBUF, 4096);
        $socket = new SafeSocket($writer, capacity: 1, throw: false);
        $payload = str_repeat('a', 131072);
        $failure = null;

        try {
            $socket->sendAll($payload, 2);
            $socket->sendAll('b', 2);
            $sender = go(static function () use ($socket, &$failure): void {
                try {
                    $socket->sendAll('c', 2);
                } catch (CanceledException $exception) {
                    $failure = $exception;
                }
            });

            $this->assertTrue(SwooleCoroutine::cancel($sender));
            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertSame($payload . 'b', $reader->recvAll(strlen($payload) + 1, 2));
            $this->assertSame(1, $socket->sendAll('d', 2));
            $this->assertSame('d', $reader->recvAll(1, 2));
        } finally {
            $socket->close();
            $reader->close();
        }
    }

    public function testCancelingTheIdleSendLoopLeavesTheSocketUsable(): void
    {
        $nativeSocket = new RecordingSendSocket;
        $socket = new SafeSocket($nativeSocket);

        try {
            $socket->sendAll('a');
            $this->assertTrue(SwooleCoroutine::cancel($nativeSocket->senderId));

            $socket->sendAll('b');
            $this->assertSame('ab', $nativeSocket->sent);
        } finally {
            $socket->close();
        }
    }

    #[TestWith(['recvAll', ''])]
    #[TestWith(['recvAll', 'x'])]
    #[TestWith(['recvPacket', ''])]
    public function testCancelingTheReaderPropagatesCancellation(string $method, string $prefix): void
    {
        [$reader, $writer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
        $socket = new SafeSocket($reader, throw: false);
        $failure = null;

        try {
            if ($prefix !== '') {
                $writer->sendAll($prefix);
            }

            $waiter = go(static function () use ($socket, $method, &$failure): void {
                try {
                    $method === 'recvAll' ? $socket->recvAll(2, 1) : $socket->recvPacket(1);
                } catch (CanceledException $exception) {
                    $failure = $exception;
                }
            });

            $this->assertTrue(SwooleCoroutine::cancel($waiter));
            $this->assertInstanceOf(CanceledException::class, $failure);
        } finally {
            $socket->close();
            $writer->close();
        }
    }

    public function testInterruptingTheSocketDoesNotCancelTheReader(): void
    {
        [$reader, $writer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
        $socket = new SafeSocket($reader);
        $failure = null;

        try {
            go(static function () use ($socket, &$failure): void {
                try {
                    $socket->recvAll(1, 1);
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            $reader->cancel();
            $this->assertInstanceOf(SocketClosedException::class, $failure);
        } finally {
            $socket->close();
            $writer->close();
        }
    }

    public function testEofAfterAReadTimeoutReportsClosure(): void
    {
        [$reader, $writer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
        $socket = new SafeSocket($reader);

        try {
            try {
                $socket->recvAll(1, 0.01);
                $this->fail('Expected the read to time out.');
            } catch (SocketTimeoutException) {
                $writer->shutdown();
            }

            $this->expectException(SocketClosedException::class);
            $socket->recvAll(1, 1);
        } finally {
            $socket->close();
            $writer->close();
        }
    }

    public function testSafeSocketPreservesAZeroStringPayload(): void
    {
        $nativeSocket = new ZeroPayloadSocket;
        $socket = new SafeSocket($nativeSocket);

        try {
            $this->assertSame('0', $socket->recvAll());
            $this->assertSame('0', $socket->recvPacket());
        } finally {
            $socket->close();
        }
    }

    /**
     * Run assertions against a test server with bounded, unconditional cleanup.
     */
    private function withServer(Server $server, callable $handler, callable $callback): void
    {
        $serverErrors = [];
        $ready = new Channel(1);
        $finished = new WaitGroup(1);

        go(function () use ($server, $handler, &$serverErrors, $ready, $finished): void {
            try {
                $server->handle(function (Server\Connection $connection) use (
                    $handler,
                    &$serverErrors,
                ): void {
                    try {
                        $handler($connection, $serverErrors);
                    } catch (Throwable $exception) {
                        $serverErrors[] = $exception;
                    }
                });
                $ready->push(true);
                $server->start();
            } catch (Throwable $exception) {
                $serverErrors[] = $exception;
            } finally {
                $finished->done();
            }
        });

        $exception = null;

        try {
            if ($ready->pop(0.5) !== true) {
                if ($serverErrors !== []) {
                    throw $serverErrors[0];
                }

                throw new RuntimeException('The Engine test server did not become ready.');
            }

            $callback($server->port);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        } finally {
            try {
                $server->shutdown();
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }

            try {
                if (! $finished->wait(1.0)) {
                    throw new RuntimeException('The Engine test server did not stop within one second.');
                }
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }

            try {
                $ready->close();
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }

        if ($serverErrors !== []) {
            throw $serverErrors[0];
        }
    }

    /**
     * Connect a packet socket to the given test server.
     */
    private function connect(int $port): SocketInterface
    {
        return (new Socket\SocketFactory)->make(new Socket\SocketOption(
            '127.0.0.1',
            $port,
            protocol: $this->packetProtocol(),
        ));
    }

    /**
     * Get the length-framed packet protocol used by these tests.
     */
    private function packetProtocol(): array
    {
        return [
            'open_length_check' => true,
            'package_max_length' => 1024 * 1024 * 2,
            'package_length_type' => 'N',
            'package_length_offset' => 0,
            'package_body_offset' => 4,
        ];
    }

    /**
     * Send until the background consumer observes the closed peer.
     */
    private function driveSafeSocketToTerminalSendFailure(SafeSocket $socket): void
    {
        /** @var Channel $channel */
        $channel = (new ReflectionProperty($socket, 'channel'))->getValue($socket);
        $loop = new ReflectionProperty($socket, 'loop');
        $deadline = hrtime(true) + 500_000_000;
        $payload = str_repeat('x', 65_536);

        while (! $channel->isClosed() && hrtime(true) < $deadline) {
            try {
                $socket->sendAll($payload, 0.05);
            } catch (SocketClosedException) {
                break;
            }

            usleep(100);
        }

        $this->assertTrue($channel->isClosed());

        while ($loop->getValue($socket) === true && hrtime(true) < $deadline) {
            usleep(100);
        }

        $this->assertFalse($loop->getValue($socket));
    }
}

class FailingSendSocket extends SwooleSocket
{
    public function __construct(private Throwable $failure)
    {
        parent::__construct(AF_INET, SOCK_STREAM, 0);
    }

    public function sendAll(string $data, float $timeout = 0): false|int
    {
        throw $this->failure;
    }
}

class RecordingSendSocket extends SwooleSocket
{
    public int $senderId = 0;

    public string $sent = '';

    public function __construct()
    {
        parent::__construct(AF_INET, SOCK_STREAM, 0);
    }

    public function sendAll(string $data, float $timeout = 0): false|int
    {
        $this->senderId = SwooleCoroutine::getCid();
        $this->sent .= $data;

        return strlen($data);
    }
}

class ZeroPayloadSocket extends SwooleSocket
{
    public function __construct()
    {
        parent::__construct(AF_INET, SOCK_STREAM, 0);
    }

    public function recvAll(int $length = 65536, float $timeout = 0): false|string
    {
        return '0';
    }

    public function recvPacket(float $timeout = 0): false|string
    {
        return '0';
    }
}
