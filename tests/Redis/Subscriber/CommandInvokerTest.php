<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis\Subscriber;

use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coordinator\Timer;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Redis\Subscriber\CommandBuilder;
use Hypervel\Redis\Subscriber\CommandInvoker;
use Hypervel\Redis\Subscriber\Connection;
use Hypervel\Redis\Subscriber\Exceptions\ServerException;
use Hypervel\Redis\Subscriber\Exceptions\SocketException;
use Hypervel\Redis\Subscriber\Message;
use Hypervel\Tests\Redis\Fixtures\RespServer;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function fread;
use function fwrite;
use function Hypervel\Coroutine\go;
use function strlen;
use function usleep;

class CommandInvokerTest extends TestCase
{
    use VerifiesDoubles;

    public function testInvokeSendsCommandAndCollectsDecodedResults(): void
    {
        $command = CommandBuilder::build(['subscribe', 'foo']);
        $server = new RespServer;
        $server->start(function ($client) use ($command): void {
            RespServer::readExact($client, strlen($command));
            fwrite($client, "*3\r\n$9\r\nsubscribe\r\n$3\r\nfoo\r\n:1\r\n");
            fread($client, 1);
        });
        $invoker = new CommandInvoker(new Connection($server->endpoint()));

        try {
            $this->assertSame(
                [['subscribe', 'foo', 1]],
                $invoker->invoke(['subscribe', 'foo'], 1),
            );
        } finally {
            $invoker->interrupt();
            $server->wait();
        }
    }

    public function testInvokeInterruptsAndPreservesSendFailure(): void
    {
        $exception = new SocketException('Connection lost');
        $connection = new ControlledConnection($exception);
        $invoker = new CommandInvoker($connection);

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the send failure to be rethrown.');
        } catch (SocketException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertTrue($connection->wasClosed());
        $this->assertFalse($invoker->channel()->pop(0.01));
    }

    public function testChannelReturnsMessageChannel(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        try {
            $this->assertInstanceOf(Channel::class, $invoker->channel());
        } finally {
            $invoker->interrupt();
        }
    }

    public function testInterruptIsIdempotentAndClosesAllChannels(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        $this->assertTrue($invoker->interrupt());
        $this->assertTrue($invoker->interrupt());
        $this->assertSame(1, $connection->closeCount);
        $this->assertFalse($invoker->channel()->pop(0.01));
    }

    public function testShutdownWatcherInterruptsOnWorkerExit(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        CoordinatorManager::until(Constants::WORKER_EXIT)->resume();

        $this->assertTrue($connection->wasClosed());
        $this->assertTrue($invoker->channel()->isClosed());
        $this->assertSame(1, $connection->receiveCount);

        $lateConnection = new ControlledConnection;
        new CommandInvoker($lateConnection);

        $this->assertTrue($lateConnection->wasClosed());
        $this->assertSame(0, $lateConnection->receiveCount);
    }

    public function testSimplePongDoesNotPoisonTheNextAcknowledgement(): void
    {
        $ping = CommandBuilder::build('ping');
        $subscribe = CommandBuilder::build(['subscribe', 'foo']);
        $server = new RespServer;
        $server->start(function ($client) use ($ping, $subscribe): void {
            RespServer::readExact($client, strlen($ping));
            fwrite($client, "+PONG\r\n");
            RespServer::readExact($client, strlen($subscribe));
            fwrite($client, "*3\r\n$9\r\nsubscribe\r\n$3\r\nfoo\r\n:1\r\n");
            fread($client, 1);
        });
        $invoker = new CommandInvoker(new Connection($server->endpoint()));

        try {
            $this->assertSame('pong', $invoker->ping());
            $this->assertSame(
                [['subscribe', 'foo', 1]],
                $invoker->invoke(['subscribe', 'foo'], 1),
            );
        } finally {
            $invoker->interrupt();
            $server->wait();
        }
    }

    public function testArrayPongRoutesAfterSubscription(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        try {
            $connection->pushResponse(['subscribe', 'foo', 1]);
            $this->assertSame(
                [['subscribe', 'foo', 1]],
                $invoker->invoke(['subscribe', 'foo'], 1),
            );

            $connection->pushResponse(['pong', '']);
            $this->assertSame('pong', $invoker->ping());
        } finally {
            $invoker->interrupt();
        }
    }

    public function testAllUnsubscribeAcknowledgementAcceptsANullChannel(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        try {
            $connection->pushResponse(['unsubscribe', null, 0]);

            $this->assertSame(
                [['unsubscribe', null, 0]],
                $invoker->invoke(['unsubscribe'], 1),
            );
        } finally {
            $invoker->interrupt();
        }
    }

    public function testSubscribeAcknowledgementRejectsANullChannel(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $connection->pushResponse(['subscribe', null, 0]);

        $this->expectException(SocketException::class);
        $this->expectExceptionMessageIsOrContains('malformed Redis subscribe acknowledgement');

        $invoker->invoke(['subscribe'], 1);
    }

    public function testReceiveRoutesMessagesAndPatternMessages(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        try {
            $connection->pushResponse(['message', 'foo', "hello\0world"]);
            $connection->pushResponse(['pmessage', 'foo.*', 'foo.bar', 'data']);

            $message = $invoker->channel()->pop(1.0);
            $patternMessage = $invoker->channel()->pop(1.0);

            $this->assertEquals(
                new Message(channel: 'foo', payload: "hello\0world"),
                $message,
            );
            $this->assertEquals(
                new Message(channel: 'foo.bar', payload: 'data', pattern: 'foo.*'),
                $patternMessage,
            );
        } finally {
            $invoker->interrupt();
        }
    }

    public function testServerFailurePropagatesToWaitingCommand(): void
    {
        $exception = new ServerException('ERR authentication failed');
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $connection->pushResponse($exception);

        try {
            $invoker->invoke(['auth', 'secret'], 1);
            $this->fail('Expected the server failure to propagate.');
        } catch (ServerException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testReceiveFailureClosesEveryChannelAndRemainsPrimary(): void
    {
        $exception = new SocketException('truncated response');
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $connection->pushResponse($exception);

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the receive failure to propagate.');
        } catch (SocketException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertTrue($connection->wasClosed());
        $this->assertFalse($invoker->channel()->pop(0.01));
    }

    public function testImmediateReceiveFailureReleasesTheShutdownWatcherAndPreventsSending(): void
    {
        $exception = new SocketException('truncated response');
        $connection = new ControlledConnection;
        $connection->pushResponse($exception);
        $timers = Timer::stats()['num'];

        $invoker = new CommandInvoker($connection);

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the receive failure to propagate.');
        } catch (SocketException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertTrue($connection->wasClosed());
        $this->assertSame($timers, Timer::stats()['num']);
        $this->assertSame(0, $connection->sendCount);
    }

    public function testPingAfterReceiveFailureRethrowsTheCauseWithoutSending(): void
    {
        $exception = new SocketException('truncated response');
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $connection->pushResponse($exception);
        $this->waitUntil(fn (): bool => $connection->wasClosed());

        try {
            $invoker->ping();
            $this->fail('Expected the receive failure to propagate.');
        } catch (SocketException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(0, $connection->sendCount);
    }

    public function testInvokeAfterCloseThrowsANamedFailureWithoutSending(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $invoker->interrupt();

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the closed connection failure to propagate.');
        } catch (SocketException $exception) {
            $this->assertSame('The Redis subscriber connection is closed.', $exception->getMessage());
        }

        $this->assertSame(0, $connection->sendCount);
    }

    public function testPingAfterCloseThrowsANamedFailureWithoutSending(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $invoker->interrupt();

        try {
            $invoker->ping();
            $this->fail('Expected the closed connection failure to propagate.');
        } catch (SocketException $exception) {
            $this->assertSame('The Redis subscriber connection is closed.', $exception->getMessage());
        }

        $this->assertSame(0, $connection->sendCount);
    }

    public function testInvokeBlockedAcrossCloseThrowsTheChannelFailure(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $result = new Channel(1);
        go(function () use ($invoker, $result): void {
            try {
                $invoker->invoke(['subscribe', 'foo'], 1);
            } catch (Throwable $exception) {
                $result->push($exception);
            }
        });

        $this->waitUntil(fn (): bool => $connection->sendCount === 1);
        $invoker->interrupt();
        $exception = $result->pop(1.0);

        $this->assertInstanceOf(SocketException::class, $exception);
        $this->assertSame(
            'The Redis subscriber command acknowledgement channel was closed.',
            $exception->getMessage(),
        );
        $this->assertSame(1, $connection->sendCount);
    }

    #[TestWith(['subscribe', false])]
    #[TestWith(['subscribe', true])]
    #[TestWith(['ping', false])]
    public function testCancelingAReplyWaitInterruptsTheConnection(string $command, bool $throw): void
    {
        $connection = new class extends ControlledConnection {
            /**
             * Fail after closing the transport.
             */
            public function close(): void
            {
                parent::close();
                throw new RuntimeException('Cleanup failed.');
            }
        };
        $invoker = new CommandInvoker($connection);
        $failure = null;

        try {
            $reader = go(static function () use ($invoker, $command, &$failure): void {
                try {
                    $command === 'ping' ? $invoker->ping() : $invoker->invoke(['subscribe', 'foo'], 1);
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            $this->assertTrue(EngineCoroutine::cancelById($reader, $throw));
            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertTrue($connection->wasClosed());

            try {
                $invoker->ping();
                $this->fail('The interrupted connection accepted another command.');
            } catch (SocketException $exception) {
                $this->assertSame('The Redis subscriber connection is closed.', $exception->getMessage());
            }

            $this->assertSame(1, $connection->sendCount);
        } finally {
            $invoker->interrupt();
        }
    }

    public function testConcurrentCommandsDoNotReadEachOthersReplies(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $results = [];

        try {
            go(static function () use ($invoker, &$results): void {
                $results['subscribe'] = $invoker->invoke(['subscribe', 'a', 'b'], 2);
            });
            go(static function () use ($invoker, &$results): void {
                $results['unsubscribe'] = $invoker->invoke(['unsubscribe', 'c'], 1);
            });

            $connection->pushResponse(['subscribe', 'a', 1]);
            $this->waitUntil(fn (): bool => $connection->receiveCount === 1);

            // The second command is not sent while the first still awaits a reply.
            $this->assertSame(1, $connection->sendCount);

            $connection->pushResponse(['subscribe', 'b', 2]);
            $this->waitUntil(fn (): bool => $connection->sendCount === 2);
            $connection->pushResponse(['unsubscribe', 'c', 1]);
            $this->waitUntil(fn (): bool => isset($results['unsubscribe']));

            $this->assertSame([['subscribe', 'a', 1], ['subscribe', 'b', 2]], $results['subscribe']);
            $this->assertSame([['unsubscribe', 'c', 1]], $results['unsubscribe']);
        } finally {
            $invoker->interrupt();
        }
    }

    public function testInterruptFailsACallerWaitingForItsTurn(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $failure = null;

        go(static function () use ($invoker): void {
            try {
                $invoker->invoke(['subscribe', 'a'], 1);
            } catch (Throwable) {
                // The first caller's own failure is covered by the close tests.
            }
        });
        go(static function () use ($invoker, &$failure): void {
            try {
                $invoker->ping();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        $invoker->interrupt();
        $this->waitUntil(fn (): bool => $failure !== null);

        $this->assertInstanceOf(SocketException::class, $failure);
        $this->assertSame('The Redis subscriber connection is closed.', $failure->getMessage());
        $this->assertSame(1, $connection->sendCount);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancelingACallerWaitingForItsTurnLeavesTheConnectionOpen(bool $throw): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $result = null;
        $failure = null;

        try {
            go(static function () use ($invoker, &$result): void {
                $result = $invoker->invoke(['subscribe', 'a'], 1);
            });
            $waiting = go(static function () use ($invoker, &$failure): void {
                try {
                    $invoker->ping();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            $this->assertTrue(EngineCoroutine::cancelById($waiting, $throw));
            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertFalse($connection->wasClosed());

            $connection->pushResponse(['subscribe', 'a', 1]);
            $this->waitUntil(fn (): bool => $result !== null);

            $this->assertSame([['subscribe', 'a', 1]], $result);
            $this->assertSame(1, $connection->sendCount);
        } finally {
            $invoker->interrupt();
        }
    }

    public function testAcknowledgementTimeoutInterruptsWhileIdleReceiveIsUnbounded(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection, timeout: 0.01);

        usleep(20_000);
        $this->assertFalse($connection->wasClosed());

        $this->expectException(SocketException::class);
        $this->expectExceptionMessageIsOrContains('Timed out waiting');

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
        } finally {
            $this->assertTrue($connection->wasClosed());
        }
    }

    public function testPingTimeoutInterruptsTheConnection(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        $this->expectException(SocketException::class);
        $this->expectExceptionMessageIsOrContains('PONG');

        try {
            $invoker->ping(0.01);
        } finally {
            $this->assertTrue($connection->wasClosed());
        }
    }

    public function testZeroPingTimeoutWaitsWithoutPolling(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);

        go(function () use ($connection): void {
            usleep(10_000);
            $connection->pushResponse('PONG');
        });

        try {
            $this->assertSame('pong', $invoker->ping(0));
        } finally {
            $invoker->interrupt();
        }
    }

    public function testMessageCapacityFailureLogsOnceAndRemainsPrimaryWhenLoggingFails(): void
    {
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('error')->throws(new RuntimeException('logger failed'));
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection, $logger);
        $messageChannel = Double::for(Channel::class)->strict();
        $messageChannel->expects('push')->with(Argument::type(Message::class), 30.0)->returns(false);
        $messageChannel->expects('timedOut')->returns(true);
        $messageChannel->expects('close')->returns(true);
        (new ReflectionProperty(CommandInvoker::class, 'messageChannel'))
            ->setValue($invoker, $messageChannel);
        $connection->pushResponse(['message', 'foo', 'payload']);

        $this->waitUntil(fn (): bool => $connection->wasClosed());

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the channel-capacity failure to propagate.');
        } catch (SocketException $exception) {
            $this->assertStringContainsString('remained full for 30 seconds', $exception->getMessage());
        }
    }

    public function testConcurrentMessageChannelCloseIsTerminalWithoutLoggingCapacityFailure(): void
    {
        $logger = Double::for(StdoutLoggerInterface::class)->strict();
        $logger->expects('error')->never();
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection, $logger);
        $messageChannel = $invoker->channel();

        for ($index = 0; $index < $messageChannel->capacity(); ++$index) {
            $messageChannel->push(new Message('buffer', (string) $index));
        }

        $result = new Channel(1);
        go(function () use ($invoker, $result): void {
            try {
                $invoker->invoke(['subscribe', 'foo'], 1);
            } catch (Throwable $exception) {
                $result->push($exception);
            }
        });

        $this->waitUntil(fn (): bool => $connection->sendCount === 1);

        $connection->pushResponse(['message', 'foo', 'payload']);
        $this->waitUntil(fn (): bool => $connection->receiveCount === 1);
        $messageChannel->close();

        $exception = $result->pop(1.0);

        $this->assertInstanceOf(SocketException::class, $exception);
        $this->assertSame(
            'The Redis subscriber message channel was closed.',
            $exception->getMessage(),
        );
        $this->assertTrue($connection->wasClosed());
    }

    public function testClosedResultChannelTerminatesRoutingWithoutASecondReceive(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $resultChannel = (new ReflectionProperty(CommandInvoker::class, 'resultChannel'))
            ->getValue($invoker);
        $resultChannel->push('occupied');
        $connection->pushResponse(['subscribe', 'foo', 1]);
        $this->waitUntil(fn (): bool => $connection->receiveCount === 1);
        $resultChannel->close();
        $this->waitUntil(fn (): bool => $connection->wasClosed());

        try {
            $invoker->invoke(['subscribe', 'foo'], 1);
            $this->fail('Expected the result channel failure to propagate.');
        } catch (SocketException $exception) {
            $this->assertSame(
                'The Redis subscriber command acknowledgement channel was closed.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, $connection->receiveCount);
    }

    public function testClosedPingChannelTerminatesRoutingWithoutASecondReceive(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $pingChannel = (new ReflectionProperty(CommandInvoker::class, 'pingChannel'))
            ->getValue($invoker);
        $pingChannel->push('occupied');
        $connection->pushResponse('PONG');
        $this->waitUntil(fn (): bool => $connection->receiveCount === 1);
        $pingChannel->close();
        $this->waitUntil(fn (): bool => $connection->wasClosed());

        try {
            $invoker->ping();
            $this->fail('Expected the PING channel failure to propagate.');
        } catch (SocketException $exception) {
            $this->assertSame(
                'The Redis subscriber PING channel was closed.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, $connection->receiveCount);
    }

    public function testMalformedResponseTerminatesTheSubscriberWithItsCause(): void
    {
        $connection = new ControlledConnection;
        $invoker = new CommandInvoker($connection);
        $connection->pushResponse(['message', 'foo', new stdClass]);

        $this->expectException(SocketException::class);
        $this->expectExceptionMessageIsOrContains('malformed Redis message');

        $invoker->invoke(['subscribe', 'foo'], 1);
    }

    /**
     * Wait for a test condition.
     */
    private function waitUntil(callable $condition): void
    {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            if ($condition()) {
                return;
            }

            usleep(1_000);
        }

        $this->fail('Timed out waiting for the test condition.');
    }
}

class ControlledConnection extends Connection
{
    private readonly Channel $responses;

    private bool $wasClosed = false;

    public int $closeCount = 0;

    public int $receiveCount = 0;

    public int $sendCount = 0;

    public function __construct(private ?Throwable $sendFailure = null)
    {
        $this->responses = new Channel(10);
    }

    public function send(string $data): bool
    {
        ++$this->sendCount;

        if ($this->sendFailure !== null) {
            throw $this->sendFailure;
        }

        return true;
    }

    public function receive(): mixed
    {
        $response = $this->responses->pop();
        ++$this->receiveCount;

        if ($response instanceof Throwable) {
            throw $response;
        }

        if ($response === false) {
            throw new SocketException('Connection closed.');
        }

        return $response;
    }

    public function pushResponse(mixed $response): void
    {
        $this->responses->push($response);
    }

    public function close(): void
    {
        if ($this->wasClosed) {
            return;
        }

        $this->wasClosed = true;
        ++$this->closeCount;
        $this->responses->close();
    }

    public function wasClosed(): bool
    {
        return $this->wasClosed;
    }
}
