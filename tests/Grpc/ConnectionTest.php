<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Engine\Http\V2\ClientInterface;
use Hypervel\Contracts\Engine\Http\V2\RequestInterface;
use Hypervel\Contracts\Engine\Http\V2\ResponseInterface;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine;
use Hypervel\Engine\Exceptions\Http2StreamException;
use Hypervel\Engine\Exceptions\Http2StreamFailure;
use Hypervel\Engine\Exceptions\HttpClientException;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\Connection;
use Hypervel\Grpc\Client\Endpoint;
use Hypervel\Grpc\Client\Request;
use Hypervel\Grpc\Client\StreamState;
use Hypervel\Grpc\Compression;
use Hypervel\Grpc\Exceptions\ConnectionException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\Protocol\Timeout;
use Hypervel\Grpc\Status;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_keys;
use function array_shift;
use function compact;
use function count;
use function Hypervel\Coroutine\parallel;
use function is_int;
use function max;
use function str_repeat;
use function usleep;

class ConnectionTest extends TestCase
{
    use VerifiesDoubles;

    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDownInCoroutine(): void
    {
        $failure = null;

        foreach ($this->connections as $connection) {
            try {
                $connection->close();
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        $this->connections = [];

        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testCreatesTheEngineClientLazilyWithSettingsAndReusesIt(): void
    {
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $connection = $this->connection($factory, settings: ['connect_timeout' => 2.5]);

        $this->assertSame([], $factory->calls);

        $first = $this->state();
        $this->start($connection, $this->request(), $first);

        $this->assertSame([
            [
                'host' => 'example.test',
                'port' => 8443,
                'ssl' => true,
                'settings' => [
                    'connect_timeout' => 2.5,
                    'write_timeout' => 60.0,
                ],
            ],
        ], $factory->calls);

        $client->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        usleep(1_000);

        $second = $this->state();
        $this->start($connection, $this->request(), $second);
        $client->respond($this->trailersOnly(3));

        $this->assertSame(StatusCode::Ok, $second->status()->code());
        $this->assertCount(1, $factory->calls);
        $this->assertTrue($connection->isAccepting());

        $connection->close();
        $this->assertSame(1, $client->closeCount);
    }

    public function testDoesNotRetainAReceiverThatCompletesDuringSynchronousStartup(): void
    {
        $client = new ConnectionTestClient;
        $client->respond($this->trailersOnly(1));
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();

        $this->start($connection, $this->request(), $state);

        $this->assertSame(StatusCode::Ok, $state->status()->code());
        $this->assertFalse(
            (new ReflectionProperty(Connection::class, 'receiving'))->getValue($connection),
        );
        $this->assertNull(
            (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))->getValue($connection),
        );
    }

    public function testReceiverPublishesItsIdentityBeforeWaitingForTransport(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $receiverCoroutineId = null;
        $client->receiveUsing(function () use ($connection, &$receiverCoroutineId): void {
            $receiverCoroutineId = (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))
                ->getValue($connection);

            $this->assertSame(Coroutine::id(), $receiverCoroutineId);
        });

        $this->start($connection, $this->request(), $this->state());

        $this->assertIsInt($receiverCoroutineId);
    }

    public function testParentCancellationDuringReceiverCreationPreservesChildOwnership(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $parentCoroutineId = null;
        $parentCancellation = null;
        $receiverBlocker = new Channel(1);
        $client->receiveUsing(static function () use (&$parentCoroutineId, $receiverBlocker): void {
            if (is_int($parentCoroutineId)) {
                Coroutine::cancelById($parentCoroutineId, throwException: true);
            }

            $receiverBlocker->pop();
        });

        $parent = Coroutine::create(function () use (
            $connection,
            &$parentCoroutineId,
            &$parentCancellation,
        ): void {
            $parentCoroutineId = Coroutine::id();

            try {
                $this->start($connection, $this->request(), $this->state());
            } catch (CanceledException $exception) {
                $parentCancellation = $exception;
            }
        });

        Coroutine::join([$parent->getId()]);

        $this->assertInstanceOf(CanceledException::class, $parentCancellation);
        $this->assertTrue((new ReflectionProperty(Connection::class, 'receiving'))->getValue($connection));
        $this->assertIsInt(
            (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))->getValue($connection),
        );

        $connection->close();

        $this->assertTrue($connection->isClosed());
        $this->assertFalse((new ReflectionProperty(Connection::class, 'receiving'))->getValue($connection));
        $this->assertNull(
            (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))->getValue($connection),
        );
    }

    public function testStoresAnInitialConnectionFailureInTheCallState(): void
    {
        $transportFailure = new HttpClientException('connection refused', 111);
        $connection = $this->connection(new ConnectionTestClientFactory($transportFailure));
        $state = $this->state();

        $this->start($connection, $this->request(), $state);

        try {
            $state->status();
            $this->fail('Expected the call state to contain the connection failure.');
        } catch (ConnectionException $exception) {
            $this->assertSame('connection refused', $exception->getMessage());
            $this->assertSame(111, $exception->transportCode());
            $this->assertSame('example.test:8443', $exception->target());
            $this->assertSame($transportFailure, $exception->getPrevious());
        }

        $this->assertTrue($connection->isClosed());
    }

    public function testCapsLazyConnectAndSendTimeoutsAndFinalizesTheRequestAfterConnect(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $factory->makeCallback = static function () use (&$now): void {
            $now = 250_000_000;
        };
        $connection = $this->connection($factory, settings: [
            'connect_timeout' => 3.0,
            'write_timeout' => 2.0,
        ]);
        $state = $this->state($deadline);

        $connection->start(
            static fn (): Request => new Request(
                '/testing.Service/Unary',
                'POST',
                '',
                ['grpc-timeout' => $deadline->encodedHeader() ?? 'expired'],
                false,
                true,
            ),
            $state,
            $deadline,
        );

        $this->assertSame(1.0, $factory->calls[0]['settings']['connect_timeout']);
        $this->assertSame(1.0, $factory->calls[0]['settings']['write_timeout']);
        $this->assertSame(0.75, $client->sendTimeouts[0]);
        $this->assertSame(
            0.75,
            Timeout::decode($client->sentRequests[0]->getHeaders()['grpc-timeout']),
        );

        $client->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $state->status()->code());
    }

    public function testConnectFailureAfterTheDeadlineReportsDeadlineExceeded(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $factory = new ConnectionTestClientFactory(new HttpClientException('connect timed out'));
        $factory->makeCallback = static function () use (&$now): void {
            $now = 1_000_000_000;
        };
        $connection = $this->connection($factory, settings: [
            'connect_timeout' => 3.0,
            'write_timeout' => 60.0,
        ]);
        $state = $this->state($deadline);

        $connection->start(fn (): Request => $this->request(), $state, $deadline);

        $this->assertSame(StatusCode::DeadlineExceeded, $state->status()->code());
        $this->assertTrue($connection->isClosed());
    }

    public function testDifferentCallDeadlineExpiresWhileWaitingForTheConnectionSemaphore(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            settings: ['connect_timeout' => 3.0, 'write_timeout' => 60.0],
        );
        $active = $this->state();
        $this->start($connection, $this->request(pipeline: true), $active);
        $client->writeUsing(static function (): void {
            usleep(50_000);
        });
        $waitingDeadline = Deadline::fromTimeout(0.01);
        $waiting = $this->state($waitingDeadline);

        parallel([
            'write' => static fn () => $connection->write(
                $active,
                'frame',
                false,
                Deadline::fromTimeout(null),
            ),
            'start' => static fn () => $connection->start(
                static fn (): Request => new Request(
                    '/testing.Service/Unary',
                    'POST',
                    '',
                    [],
                    false,
                    true,
                ),
                $waiting,
                $waitingDeadline,
            ),
        ]);

        $this->assertSame(StatusCode::DeadlineExceeded, $waiting->status()->code());
        $this->assertCount(1, $client->sentRequests);
        $this->assertTrue($connection->isAccepting());
    }

    public function testPassesTheEffectiveDeadlineToEveryNativeSendAndWrite(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            500_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $client = new ConnectionTestClient;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            settings: ['connect_timeout' => 3.0, 'write_timeout' => 2.0],
        );
        $state = $this->state($deadline);

        $this->start($connection, $this->request(pipeline: true), $state, $deadline);
        $now = 100_000_000;
        $connection->write($state, 'frame', false, $deadline);

        $this->assertSame([0.5], $client->sendTimeouts);
        $this->assertSame([0.4], $client->writeTimeouts);
    }

    public function testPassesTheBaselineTimeoutToEveryNativeOperationWithoutADeadline(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $client = new ConnectionTestClient;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            settings: ['connect_timeout' => 3.0, 'write_timeout' => 2.0],
        );
        $state = $this->state($deadline);

        $this->start($connection, $this->request(pipeline: true), $state, $deadline);
        $connection->write($state, 'frame', false, $deadline);

        $this->assertSame([2.0], $client->sendTimeouts);
        $this->assertSame([2.0], $client->writeTimeouts);
    }

    public function testDeadlineExpiringBeforeNativeSendDoesNotTerminateTheConnection(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $connection = $this->connection($factory);
        $expired = $this->state($deadline);

        $connection->start(
            function () use (&$now): Request {
                $now = 1_000_000_000;

                return $this->request();
            },
            $expired,
            $deadline,
        );

        $this->assertSame(StatusCode::DeadlineExceeded, $expired->status()->code());
        $this->assertSame([], $client->sentRequests);
        $this->assertTrue($connection->isAccepting());
        $this->assertSame(0, $client->closeCount);

        $sibling = $this->state();
        $this->start($connection, $this->request(), $sibling);
        $client->respond($this->trailersOnly(1));

        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
        $this->assertCount(1, $factory->calls);
        $this->assertCount(1, $client->sentRequests);
    }

    public function testDeadlineExpiringBeforeNativeWriteDoesNotTerminateHealthySiblingCalls(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $expired = $this->state();
        $sibling = $this->state();
        $this->start($connection, $this->request(pipeline: true), $expired);
        $this->start($connection, $this->request(pipeline: true), $sibling);
        $clockReads = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$clockReads): int {
                return ++$clockReads >= 3 ? 1_000_000_000 : 0;
            },
        );

        try {
            $connection->write($expired, 'expired', false, $deadline);
            $this->fail('Expected the local write deadline to expire.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::DeadlineExceeded, $exception->status()->code());
        }

        $this->assertSame(StatusCode::DeadlineExceeded, $expired->status()->code());
        $this->assertSame([], $client->writes);
        $this->assertFalse($connection->isClosed());
        $this->assertSame(0, $client->closeCount);

        $connection->write($sibling, 'healthy', false, Deadline::fromTimeout(null));
        $client->respond($this->trailersOnly(3));

        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
        $this->assertSame([
            ['stream_id' => 3, 'data' => 'healthy', 'end' => false],
        ], $client->writes);
    }

    public function testHalfClosingRequestBodyKeepsStreamOpenUntilTerminalResponse(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $deadline = Deadline::fromTimeout(null);

        $this->start($connection, $this->request(pipeline: true), $state, $deadline);
        $connection->write($state, '', true, $deadline);
        $client->poll();

        // Swoole keeps a locally half-closed stream registered until it returns the terminal response.
        $this->assertTrue($client->isStreamOpen(1));
        $this->assertFalse($state->isComplete());

        $client->respond($this->trailersOnly(1));

        $this->assertSame(StatusCode::Ok, $state->status()->code());
        $this->assertFalse($client->isStreamOpen(1));
    }

    public function testNativeSendFailureAtTheDeadlineReportsDeadlineAndTerminatesTheConnection(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $client = new ConnectionTestClient;
        $client->sendUsing(static function () use (&$now): int {
            $now = 1_000_000_000;

            throw new HttpClientException('send timed out');
        });
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            settings: ['connect_timeout' => 3.0, 'write_timeout' => 60.0],
        );
        $state = $this->state($deadline);

        $connection->start(fn (): Request => $this->request(), $state, $deadline);

        $this->assertSame(StatusCode::DeadlineExceeded, $state->status()->code());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    #[TestWith([false], 'direct')]
    #[TestWith([true], 'wrapped')]
    public function testNativeSendCancellationTerminatesTheConnectionAndPreservesTheCaller(bool $wrapped): void
    {
        $cancellation = $wrapped
            ? new RuntimeException('send canceled', previous: new CanceledException('cancel send'))
            : new CanceledException;
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $active = $this->state();
        $this->start($connection, $this->request(), $active);

        $client->sendUsing(static function () use ($cancellation): int {
            throw $cancellation;
        });
        $state = $this->state();

        try {
            $this->start($connection, $this->request(), $state);
            $this->fail('Expected cancellation to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertTrue($connection->isClosed());

        foreach ([$active, $state] as $failedState) {
            try {
                $failedState->status();
                $this->fail('Expected the stream to fail with its connection.');
            } catch (ConnectionException $exception) {
                $this->assertInstanceOf(ForeignCancellationException::class, $exception->getPrevious());
                $this->assertSame($cancellation, $exception->getPrevious()->getPrevious());
                $this->assertFalse(FrameworkCoroutine::causedByCancellation($exception));
            }
        }
    }

    public function testNativeWriteFailureAtTheDeadlineReportsDeadlineAndTerminatesTheConnection(): void
    {
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $client = new ConnectionTestClient;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            settings: ['connect_timeout' => 3.0, 'write_timeout' => 60.0],
        );
        $state = $this->state($deadline);
        $this->start($connection, $this->request(pipeline: true), $state, $deadline);
        $client->writeUsing(static function () use (&$now): void {
            $now = 1_000_000_000;

            throw new HttpClientException('write timed out');
        });

        try {
            $connection->write($state, 'frame', false, $deadline);
            $this->fail('Expected the deadline failure to reach the writer.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::DeadlineExceeded, $exception->status()->code());
        }

        $this->assertSame(StatusCode::DeadlineExceeded, $state->status()->code());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    #[TestWith(['none', false], 'clean close')]
    #[TestWith(['carried', false], 'close carrying cancellation')]
    #[TestWith(['ordinary', false], 'ordinary close failure')]
    #[TestWith(['none', true], 'wrapped disconnected cancellation')]
    public function testNativeWriteCancellationTerminatesTheConnectionAndPreservesTheCaller(
        string $closeFailureMode,
        bool $wrappedDisconnected,
    ): void {
        $cancellation = $wrappedDisconnected
            ? new RuntimeException('write canceled', previous: new CanceledException('cancel write'))
            : new CanceledException;
        $client = new ConnectionTestClient;

        // A secondary close failure must be reported without replacing the caller's cancellation.
        $closeFailure = match ($closeFailureMode) {
            'carried' => new RuntimeException('Close failed.', previous: new CanceledException),
            'ordinary' => new HttpClientException('Close failed.', 5),
            default => null,
        };
        $this->expectReported($closeFailure);

        if ($closeFailure !== null) {
            $client->closeUsing(static function () use ($closeFailure): void {
                throw $closeFailure;
            });
        }

        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $sibling = $this->state();
        $this->start($connection, $this->request(pipeline: true), $state);
        $this->start($connection, $this->request(), $sibling);
        $client->writeUsing(static function () use ($client, $cancellation, $wrappedDisconnected): void {
            if ($wrappedDisconnected) {
                $client->connected = false;
            }

            throw $cancellation;
        });

        try {
            $connection->write($state, 'frame', false, Deadline::fromTimeout(null));
            $this->fail('Expected cancellation to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertTrue($connection->isClosed());

        foreach ([$state, $sibling] as $failedState) {
            try {
                $failedState->status();
                $this->fail('Expected the uncertain stream to fail with its connection.');
            } catch (ConnectionException $exception) {
                $this->assertInstanceOf(ForeignCancellationException::class, $exception->getPrevious());
                $this->assertSame($cancellation, $exception->getPrevious()->getPrevious());
                $this->assertFalse(FrameworkCoroutine::causedByCancellation($exception));
            }
        }
    }

    public function testSerializesWholeSendAndWriteOperations(): void
    {
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $connection = $this->connection($factory);
        $first = $this->state();
        $this->start($connection, $this->request(pipeline: true), $first);
        $client->operationDelayMicroseconds = 2_000;

        $firstWriteEntered = new Channel(1);
        $releaseFirstWrite = new Channel(1);
        $firstWriteReleased = false;
        $order = [];
        $writeSequence = 0;
        $client->writeUsing(static function () use (
            $firstWriteEntered,
            $releaseFirstWrite,
            &$firstWriteReleased,
            &$order,
            &$writeSequence,
        ): void {
            $order[] = 'write:' . ++$writeSequence;

            if ($writeSequence === 1) {
                $firstWriteEntered->push(true);
                $firstWriteReleased = $releaseFirstWrite->pop(2.0) === true;
            }
        });
        $client->sendUsing(static function () use (&$order): int {
            $order[] = 'send:3';

            return 3;
        });

        $second = $this->state();
        $canceledStart = $this->state();
        $canceledHeadId = null;
        $canceledMiddleId = null;

        try {
            $results = parallel([
                'holder' => static function () use ($connection, $first): void {
                    $connection->write($first, 'first', false, Deadline::fromTimeout(2.0));
                },
                'canceled_head' => static function () use ($connection, $first, &$canceledHeadId): ?CanceledException {
                    $canceledHeadId = Coroutine::id();

                    try {
                        $connection->write($first, 'canceled-head', false, Deadline::fromTimeout(2.0));
                    } catch (CanceledException $exception) {
                        return $exception;
                    }

                    return null;
                },
                'surviving_write' => static function () use ($connection, $first): void {
                    $connection->write($first, 'second', false, Deadline::fromTimeout(2.0));
                },
                'canceled_middle' => function () use ($connection, $canceledStart, &$canceledMiddleId): ?CanceledException {
                    $canceledMiddleId = Coroutine::id();

                    try {
                        $connection->start(
                            fn (): Request => $this->request(),
                            $canceledStart,
                            Deadline::fromTimeout(2.0),
                        );
                    } catch (CanceledException $exception) {
                        return $exception;
                    }

                    return null;
                },
                'surviving_start' => function () use ($connection, $second): void {
                    $connection->start(
                        fn (): Request => $this->request(),
                        $second,
                        Deadline::fromTimeout(2.0),
                    );
                },
                'controller' => function () use (
                    $firstWriteEntered,
                    $releaseFirstWrite,
                    &$canceledHeadId,
                    &$canceledMiddleId,
                ): void {
                    try {
                        $this->assertTrue($firstWriteEntered->pop(1.0));
                        $this->assertIsInt($canceledHeadId);
                        $this->assertIsInt($canceledMiddleId);
                        $this->assertTrue(Coroutine::cancelById($canceledHeadId, throwException: true));
                        $this->assertTrue(Coroutine::cancelById($canceledMiddleId, throwException: true));
                        $releaseFirstWrite->push(true);
                    } finally {
                        $releaseFirstWrite->close();
                    }
                },
            ]);
        } finally {
            $firstWriteEntered->close();
            $releaseFirstWrite->close();
        }

        $this->assertTrue($firstWriteReleased);
        $this->assertInstanceOf(CanceledException::class, $results['canceled_head']);
        $this->assertInstanceOf(CanceledException::class, $results['canceled_middle']);
        $this->assertSame(1, $client->maximumConcurrentOperations);
        $this->assertSame(['write:1', 'write:2', 'send:3'], $order);

        $connection->write($first, 'after', false, Deadline::fromTimeout(2.0));

        $this->assertSame(['write:1', 'write:2', 'send:3', 'write:3'], $order);
        $this->assertSame([
            ['stream_id' => 1, 'data' => 'first', 'end' => false],
            ['stream_id' => 1, 'data' => 'second', 'end' => false],
            ['stream_id' => 1, 'data' => 'after', 'end' => false],
        ], $client->writes);
        $this->assertCount(2, $client->sentRequests);

        $client->respond($this->trailersOnly(1));
        $client->respond($this->trailersOnly(3));
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $this->assertSame(StatusCode::Ok, $second->status()->code());

        $connection->close();
    }

    public function testReceiverCanClaimThePendingStateBeforeSendReturns(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $this->start($connection, $this->request(), $first);
        $sendStarted = new Channel(1);
        $releaseSend = new Channel(1);
        $client->sendUsing(function () use ($client, $sendStarted, $releaseSend): int {
            if (count($client->sentRequests) === 2) {
                $sendStarted->push(true);
                $releaseSend->pop();

                return 3;
            }

            return 1;
        });
        $second = $this->state();

        $startCoroutine = Coroutine::create(static function () use ($connection, $second): void {
            $connection->start(
                static fn (): Request => new Request(
                    '/testing.Service/Unary',
                    'POST',
                    '',
                    [],
                    false,
                    true,
                ),
                $second,
                Deadline::fromTimeout(null),
            );
        });

        $sendStarted->pop();

        try {
            $client->respond($this->trailersOnly(3));
            $this->assertSame(StatusCode::Ok, $second->status()->code());
        } finally {
            try {
                $releaseSend->push(true);
            } finally {
                Coroutine::join([$startCoroutine->getId()]);
            }
        }

        $this->assertSame(3, $second->streamId());
        $this->assertTrue($connection->isAccepting());

        $client->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $connection->close();
    }

    public function testCompletedPendingResponseIsDiscardedWhenSendReturnsAnotherId(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $this->start($connection, $this->request(), $first);
        $sendStarted = new Channel(1);
        $releaseSend = new Channel(1);
        $client->sendUsing(function () use ($client, $sendStarted, $releaseSend): int {
            if (count($client->sentRequests) === 2) {
                $sendStarted->push(true);
                $releaseSend->pop();

                return 5;
            }

            return 1;
        });
        $second = $this->state();

        $startCoroutine = Coroutine::create(static function () use ($connection, $second): void {
            $connection->start(
                static fn (): Request => new Request(
                    '/testing.Service/Unary',
                    'POST',
                    '',
                    [],
                    false,
                    true,
                ),
                $second,
                Deadline::fromTimeout(null),
            );
        });

        $sendStarted->pop();

        try {
            $client->respond(new Response(
                3,
                200,
                [
                    'content-type' => 'application/grpc+proto',
                    'x-initial' => 'untrusted',
                ],
                (new FrameEncoder(1024))->encode('wrong-stream'),
                true,
            ));
            $client->respond(new Response(
                3,
                0,
                [
                    'grpc-status' => '0',
                    'x-trailing' => 'untrusted',
                ],
                '',
                false,
            ));
            $this->assertSame(StatusCode::Ok, $second->status()->code());
        } finally {
            try {
                $releaseSend->push(true);
            } finally {
                Coroutine::join([$startCoroutine->getId()]);
            }
        }

        foreach (
            [
                'metadata' => static fn () => $second->metadata(),
                'trailers' => static fn () => $second->trailers(),
                'status' => static fn () => $second->status(),
                'message' => static fn () => $second->nextMessage(),
            ] as $observer => $observe
        ) {
            try {
                $observe();
                $this->fail("Expected invalidated {$observer} to fail.");
            } catch (ConnectionException $exception) {
                $this->assertStringContainsString('stream identifier mismatch', $exception->getMessage());
            }
        }

        try {
            $first->status();
            $this->fail('Expected the other incomplete stream to fail with the connection.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('stream identifier mismatch', $exception->getMessage());
        }

        $this->assertSame(0, $second->bufferedMessageCount());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    public function testUnsolicitedStreamFailsEveryActiveCall(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $second = $this->state();
        $this->start($connection, $this->request(), $first);
        $this->start($connection, $this->request(), $second);

        $client->respond($this->trailersOnly(99));

        foreach ([$first, $second] as $state) {
            try {
                $state->status();
                $this->fail('Expected the unsolicited stream to fail the connection.');
            } catch (ConnectionException $exception) {
                $this->assertStringContainsString('unsolicited HTTP/2 stream [99]', $exception->getMessage());
            }
        }

        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    public function testMissingNativeStreamFailsOnlyThatCall(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $second = $this->state();
        $this->start($connection, $this->request(), $first);
        $this->start($connection, $this->request(), $second);
        // The first poll ends the recv() that overlapped $second's send(); the second is a clean idle poll.
        $client->poll();
        $client->streams[1] = false;
        $client->poll();

        try {
            $first->status();
            $this->fail('Expected the reset stream to fail.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('closed HTTP/2 stream [1]', $exception->getMessage());
            $this->assertNull($exception->transportCode());
        }

        $this->assertTrue($connection->isAccepting());
        $this->assertTrue($client->isConnected());

        $client->respond($this->trailersOnly(3));
        $this->assertSame(StatusCode::Ok, $second->status()->code());
        $connection->close();
    }

    public function testReceiverExpiresAnUnobservedDeadlineAndRetiresTheConnection(): void
    {
        $client = new ConnectionTestClient;
        $retired = 0;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            static function () use (&$retired): void {
                ++$retired;
            },
        );
        $now = 0;
        $deadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $state = $this->state($deadline);

        $this->start($connection, $this->request(), $state, $deadline);
        $receiverCoroutineId = (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))
            ->getValue($connection);
        $now = 2_000_000_000;
        $client->poll();

        $this->assertIsInt($receiverCoroutineId);
        $this->assertFalse(Coroutine::exists($receiverCoroutineId));
        $this->assertNull(
            (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))->getValue($connection),
        );
        $this->assertSame(StatusCode::DeadlineExceeded, $state->status()->code());
        $this->assertTrue($state->isAbandoned());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
        $this->assertSame(1, $retired);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCloseJoinsTheReceiverBeforeClosingItsNativeClient(bool $interrupt): void
    {
        $client = new ConnectionCloseWaitTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $this->start($connection, $this->request(), $state);
        $receiverCoroutineId = (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))
            ->getValue($connection);

        $this->assertIsInt($receiverCoroutineId);
        $this->assertTrue($client->waiting);

        if ($interrupt) {
            $cancellation = null;
            $closer = Coroutine::create(static function () use ($connection, &$cancellation): void {
                try {
                    $connection->close();
                } catch (CanceledException $exception) {
                    $cancellation = $exception;
                }
            })->getId();
            Coroutine::cancelById($closer, throwException: true);
            Coroutine::join([$closer]);
            $this->assertInstanceOf(CanceledException::class, $cancellation);
        } else {
            $connection->close();
        }

        $this->assertFalse($client->waiting);
        $this->assertTrue($client->receiverCleanupCompleted);
        $this->assertFalse(Coroutine::exists($receiverCoroutineId));
        $this->assertNull(
            (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))->getValue($connection),
        );
        $this->assertFalse(
            (new ReflectionProperty(Connection::class, 'receiving'))->getValue($connection),
        );
        $this->assertSame(1, $client->closeCount);

        try {
            $state->status();
            $this->fail('Expected close to fail the active call.');
        } catch (ConnectionException $exception) {
            $this->assertSame('The gRPC connection was closed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function testRetiringConnectionPreservesHealthyCallsUntilTheyFinish(): void
    {
        $client = new ConnectionTestClient;
        $retired = 0;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            static function () use (&$retired): void {
                ++$retired;
            },
        );
        $slow = $this->state(maxBufferedMessages: 1);
        $healthy = $this->state();
        $this->start($connection, $this->request(), $slow);
        $this->start($connection, $this->request(), $healthy);
        $frames = (new FrameEncoder(1024))->encode('one')
            . (new FrameEncoder(1024))->encode('two');

        $client->respond(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $frames,
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $slow->status()->code());
        $this->assertFalse($connection->isAccepting());
        $this->assertTrue($client->isConnected());

        $client->respond($this->trailersOnly(3));

        $this->assertSame(StatusCode::Ok, $healthy->status()->code());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
        $this->assertSame(1, $retired);
    }

    public function testDecoderReceiveLimitRetiresOnlyTheAffectedStream(): void
    {
        $client = new ConnectionTestClient;
        $retired = 0;
        $connection = $this->connection(
            new ConnectionTestClientFactory($client),
            static function () use (&$retired): void {
                ++$retired;
            },
        );
        $limited = $this->state(maxReceiveMessageSize: 64);
        $healthy = $this->state();
        $this->start($connection, $this->request(), $limited);
        $this->start($connection, $this->request(), $healthy);
        $oversizedFrame = (new FrameEncoder(1024))->encode(
            str_repeat('x', 1_000),
            Compression::Gzip,
        );

        $client->respond(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-encoding' => 'gzip',
            ],
            $oversizedFrame,
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $limited->status()->code());
        $this->assertFalse($connection->isAccepting());
        $this->assertTrue($client->isConnected());

        $client->respond($this->trailersOnly(3));

        $this->assertSame(StatusCode::Ok, $healthy->status()->code());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
        $this->assertSame(1, $retired);
    }

    public function testReceiveFailureFansOutWithoutImplicitReplay(): void
    {
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $connection = $this->connection($factory);
        $first = $this->state();
        $second = $this->state();
        $this->start($connection, $this->request(), $first);
        $this->start($connection, $this->request(), $second);

        $client->failReceive(new HttpClientException('socket lost', 104));

        foreach ([$first, $second] as $state) {
            try {
                $state->status();
                $this->fail('Expected the receive failure to fan out.');
            } catch (ConnectionException $exception) {
                $this->assertSame('socket lost', $exception->getMessage());
                $this->assertSame(104, $exception->transportCode());
            }
        }

        $this->assertCount(1, $factory->calls);
        $this->assertTrue($connection->isClosed());
    }

    #[TestWith([false], 'ordinary close failure')]
    #[TestWith([true], 'close carrying cancellation')]
    public function testReceiverReportsANativeCloseFailure(bool $carriedCancellation): void
    {
        $closeFailure = $carriedCancellation
            ? new RuntimeException('Close failed.', previous: new CanceledException)
            : new HttpClientException('Close failed.', 5);
        $this->expectReported($closeFailure);
        $client = new ConnectionTestClient;
        $client->closeUsing(static function () use ($closeFailure): void {
            throw $closeFailure;
        });
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $this->start($connection, $this->request(), $state);
        $receiverCoroutineId = (new ReflectionProperty(Connection::class, 'receiverCoroutineId'))
            ->getValue($connection);

        $client->failReceive(new HttpClientException('socket lost', 104));

        $this->assertIsInt($receiverCoroutineId);
        $this->assertFalse(Coroutine::exists($receiverCoroutineId));
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);

        try {
            $state->status();
            $this->fail('Expected the receive failure to fail the call.');
        } catch (ConnectionException $exception) {
            $this->assertSame('socket lost', $exception->getMessage());
        }
    }

    public function testWriteFailureFailsEveryStreamAndIsReportedToTheWriter(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $second = $this->state();
        $this->start($connection, $this->request(pipeline: true), $first);
        $this->start($connection, $this->request(), $second);
        $client->writeUsing(static function (): void {
            throw new HttpClientException('write failed', 32);
        });

        try {
            $connection->write($first, 'frame', false, Deadline::fromTimeout(null));
            $this->fail('Expected the write failure to reach the writer.');
        } catch (ConnectionException $exception) {
            $this->assertSame('write failed', $exception->getMessage());
            $this->assertSame(32, $exception->transportCode());
        }

        foreach ([$first, $second] as $state) {
            try {
                $state->status();
                $this->fail('Expected the write failure to fail every stream.');
            } catch (ConnectionException $exception) {
                $this->assertSame('write failed', $exception->getMessage());
            }
        }

        $this->assertTrue($connection->isClosed());
    }

    public function testCloseIsTerminalIdempotentAndRejectsLaterWork(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $active = $this->state();
        $this->start($connection, $this->request(), $active);

        $connection->close();
        $connection->close();

        try {
            $active->status();
            $this->fail('Expected close to fail the active call.');
        } catch (ConnectionException $exception) {
            $this->assertSame('The gRPC connection was closed.', $exception->getMessage());
        }

        $later = $this->state();
        $this->start($connection, $this->request(), $later);

        try {
            $later->status();
            $this->fail('Expected a closed connection to reject later work.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('closed and cannot accept', $exception->getMessage());
        }

        $this->expectException(ConnectionException::class);
        $connection->write($active, 'frame', false, Deadline::fromTimeout(null));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNativeCloseCancellationPreservesTheCallerAfterTerminalCleanup(bool $carried): void
    {
        $cancellation = $carried
            ? new RuntimeException('Close failed.', previous: new CanceledException)
            : new CanceledException;
        $client = new ConnectionTestClient;
        $client->closeUsing(static function () use ($cancellation): void {
            throw $cancellation;
        });
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $this->start($connection, $this->request(), $state);
        $caught = null;

        try {
            $connection->close();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
        $this->assertTrue($connection->isClosed());

        $this->expectException(ConnectionException::class);
        $state->status();
    }

    public function testDoesNotFailMissingStreamWhileQueuedPipelineResponsesAreDraining(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $second = $this->state();
        $this->start($connection, $this->request(), $first);
        $this->start($connection, $this->request(), $second);
        $encoder = new FrameEncoder(1024);

        // Simulate Swoole removing stream 3 while queueing pipeline chunks on stream 1 ahead of stream 3's reset.
        $client->streams[3] = false;
        $client->respond(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $encoder->encode('one'),
            true,
        ));
        $client->respond(new Response(1, 0, [], $encoder->encode('two'), true));

        $this->assertSame('one', $first->nextMessage());
        $this->assertSame('two', $first->nextMessage());
        $this->assertFalse($second->isComplete());

        $client->respond(new Response(
            3,
            -3,
            [],
            null,
            false,
            SWOOLE_HTTP2_ERROR_REFUSED_STREAM,
            hasHeaders: false,
        ));
        $client->respond(new Response(1, 0, ['grpc-status' => '0'], '', false));

        $this->assertSame(StatusCode::Unavailable, $second->status()->code());
        $this->assertTrue($second->refusedBeforeHeaders());
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $connection->close();
    }

    public function testWriteEpochInvalidatedDuringDeadlineExpirySkipsMissingStreamAuditInSamePass(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $writer = $this->state();
        $second = $this->state();
        $triggeredWrite = false;
        $now = 0;
        $clockedDeadline = Deadline::usingClock(
            1_000_000_000,
            static function () use (&$now, &$triggeredWrite, $connection, $writer): int {
                if ($now >= 1_000_000_000 && ! $triggeredWrite) {
                    $triggeredWrite = true;
                    // A concurrent write during auditStreams() advances nativeWriteEpoch before stream 3 is checked.
                    $connection->write($writer, 'chunk', false, Deadline::fromTimeout(null));
                }

                return $now;
            },
        );
        $clocked = $this->state($clockedDeadline);
        $this->start($connection, $this->request(), $clocked, $clockedDeadline);
        $this->start($connection, $this->request(), $second);
        $this->start($connection, $this->request(pipeline: true), $writer);
        $client->poll();

        $now = 1_000_000_000;
        $client->streams[3] = false;
        $client->poll();

        $this->assertSame(StatusCode::DeadlineExceeded, $clocked->status()->code());
        $this->assertTrue($triggeredWrite);
        $this->assertFalse($second->isComplete());

        $client->respond(new Response(
            3,
            -3,
            [],
            null,
            false,
            SWOOLE_HTTP2_ERROR_REFUSED_STREAM,
            hasHeaders: false,
        ));
        $client->respond($this->trailersOnly(5));

        $this->assertSame(StatusCode::Unavailable, $second->status()->code());
        $this->assertTrue($second->refusedBeforeHeaders());
        $this->assertSame(StatusCode::Ok, $writer->status()->code());
        $this->assertTrue($connection->isClosed());
    }

    public function testEndStreamDecodeFailureKeepsConnectionAcceptingAndRetirementStaysMonotonic(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state(maxBufferedMessages: 1);
        $this->start($connection, $this->request(), $state);
        $frames = (new FrameEncoder(1024))->encode('one')
            . (new FrameEncoder(1024))->encode('two');

        $client->respond(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $frames,
            false,
            trailers: ['grpc-status' => '0'],
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $state->status()->code());
        $this->assertFalse($state->isAbandoned());
        $this->assertTrue($connection->isAccepting());
        $connection->close();

        $drainingClient = new ConnectionTestClient;
        $drainingConnection = $this->connection(new ConnectionTestClientFactory($drainingClient));
        $first = $this->state();
        $second = $this->state();
        $this->start($drainingConnection, $this->request(), $first);
        $this->start($drainingConnection, $this->request(), $second);
        $drainingClient->draining = true;
        $drainingClient->respond($this->trailersOnly(1));

        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $this->assertFalse($drainingConnection->isAccepting());

        $drainingClient->respond($this->trailersOnly(3));
        $this->assertSame(StatusCode::Ok, $second->status()->code());
        $this->assertTrue($drainingConnection->isClosed());
    }

    public function testDrainingAndStreamLimitSendFailuresRespectActiveSiblings(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $first = $this->state();
        $this->start($connection, $this->request(), $first);

        $client->sendUsing(static function (): int {
            throw new Http2StreamException(Http2StreamFailure::Draining, 'connection draining');
        });
        $rejected = $this->state();
        $this->assertFalse($connection->start(fn (): Request => $this->request(), $rejected, Deadline::fromTimeout(null)));
        $this->assertFalse($rejected->isComplete());
        $this->assertFalse($connection->isAccepting());

        $client->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $this->assertTrue($connection->isClosed());

        $freshClient = new ConnectionTestClient;
        $freshClient->sendUsing(static function (): int {
            throw new Http2StreamException(Http2StreamFailure::Draining, 'server immediately draining');
        });
        $freshConnection = $this->connection(new ConnectionTestClientFactory($freshClient));
        $freshState = $this->state();
        $this->assertTrue($freshConnection->start(fn (): Request => $this->request(), $freshState, Deadline::fromTimeout(null)));

        try {
            $freshState->status();
            $this->fail('Expected fresh draining connection to fail.');
        } catch (ConnectionException $exception) {
            $this->assertSame('server immediately draining', $exception->getMessage());
        }

        $this->assertTrue($freshConnection->isClosed());

        $limitedClient = new ConnectionTestClient;
        $limitedConnection = $this->connection(new ConnectionTestClientFactory($limitedClient));
        $active = $this->state();
        $this->start($limitedConnection, $this->request(), $active);
        $limitedClient->sendUsing(static function (): int {
            throw new Http2StreamException(Http2StreamFailure::StreamLimitReached, 'too many streams', SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS);
        });
        $overflow = $this->state();
        $this->assertTrue($limitedConnection->start(fn (): Request => $this->request(), $overflow, Deadline::fromTimeout(null)));

        try {
            $overflow->status();
            $this->fail('Expected stream limit error to fail only the rejected call.');
        } catch (ConnectionException $exception) {
            $this->assertSame('too many streams', $exception->getMessage());
            $this->assertSame(SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS, $exception->transportCode());
        }

        $this->assertTrue($limitedConnection->isAccepting());
        $limitedClient->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $active->status()->code());

        $idleOverflow = $this->state();
        $this->assertTrue($limitedConnection->start(fn (): Request => $this->request(), $idleOverflow, Deadline::fromTimeout(null)));

        try {
            $idleOverflow->status();
            $this->fail('Expected idle stream limit rejection to fail the call.');
        } catch (ConnectionException $exception) {
            $this->assertSame(SWOOLE_ERROR_HTTP2_TOO_MANY_STREAMS, $exception->transportCode());
        }

        $this->assertTrue($limitedConnection->isClosed());

        $closedSendClient = new ConnectionTestClient;
        $closedSendConnection = $this->connection(new ConnectionTestClientFactory($closedSendClient));
        $sibling = $this->state();
        $this->start($closedSendConnection, $this->request(), $sibling);
        $closedSendClient->sendUsing(function () use ($closedSendClient): int {
            $closedSendClient->connected = false;
            $closedSendClient->respond(new Response(3, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));
            $closedSendClient->respond($this->trailersOnly(1));
            $closedSendClient->failReceive(new HttpClientException('eof', 0));

            throw new Http2StreamException(Http2StreamFailure::Disconnected, 'goaway during upload', 0, streamId: 3);
        });
        $refused = $this->state();
        $this->assertTrue($closedSendConnection->start(fn (): Request => $this->request(), $refused, Deadline::fromTimeout(null)));

        $this->assertSame(StatusCode::Unavailable, $refused->status()->code());
        $this->assertTrue($refused->refusedBeforeHeaders());
        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
        $this->assertTrue($closedSendConnection->isClosed());
    }

    public function testWriteOnClosedOrDisconnectedStreamAwaitsQueuedOutcomeAndPreservesSiblings(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $writer = $this->state();
        $sibling = $this->state();
        $this->start($connection, $this->request(pipeline: true), $writer);
        $this->start($connection, $this->request(), $sibling);
        $client->writeUsing(function () use ($client): void {
            $client->streams[1] = false;
            $client->respond($this->trailersOnly(1, StatusCode::PermissionDenied->value));

            throw new Http2StreamException(Http2StreamFailure::StreamClosed, 'stream closed', SWOOLE_ERROR_HTTP2_STREAM_NOT_FOUND, streamId: 1);
        });

        try {
            $connection->write($writer, 'frame', false, Deadline::fromTimeout(null));
            $this->fail('Expected LogicException signaling completed stream ownership loss.');
        } catch (LogicException $exception) {
            $this->assertSame('The gRPC call no longer owns an active HTTP/2 stream.', $exception->getMessage());
        }

        $this->assertSame(StatusCode::PermissionDenied, $writer->status()->code());
        $this->assertTrue($connection->isAccepting());
        $client->respond($this->trailersOnly(3));
        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
        $connection->close();

        $disconnectedClient = new ConnectionTestClient;
        $disconnectedConnection = $this->connection(new ConnectionTestClientFactory($disconnectedClient));
        $preWriter = $this->state();
        $preSibling = $this->state();
        $this->start($disconnectedConnection, $this->request(pipeline: true), $preWriter);
        $this->start($disconnectedConnection, $this->request(), $preSibling);
        $disconnectedClient->connected = false;

        $writeOutcome = parallel([
            'write' => static function () use ($disconnectedConnection, $preWriter): ?Throwable {
                try {
                    $disconnectedConnection->write($preWriter, 'frame', false, Deadline::fromTimeout(null));
                } catch (Throwable $throwable) {
                    return $throwable;
                }

                return null;
            },
            'deliver' => function () use ($disconnectedClient): void {
                usleep(2_000);
                $disconnectedClient->respond(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));
                $disconnectedClient->respond($this->trailersOnly(3));
            },
        ]);

        $this->assertInstanceOf(LogicException::class, $writeOutcome['write']);
        $this->assertSame(StatusCode::Unavailable, $preWriter->status()->code());
        $this->assertSame(StatusCode::Ok, $preSibling->status()->code());
        $this->assertTrue($disconnectedConnection->isClosed());

        $singleClient = new ConnectionTestClient;
        $singleConnection = $this->connection(new ConnectionTestClientFactory($singleClient));
        $singleWriter = $this->state();
        $this->start($singleConnection, $this->request(pipeline: true), $singleWriter);
        $singleClient->writeUsing(static function () use ($singleClient): void {
            $singleClient->connected = false;
            $singleClient->failReceive(new HttpClientException('recv eof', 0));

            throw new Http2StreamException(Http2StreamFailure::Disconnected, 'broken pipe during write', 32, streamId: 1);
        });

        try {
            $singleConnection->write($singleWriter, 'frame', false, Deadline::fromTimeout(null));
            $this->fail('Expected the original disconnect error to propagate to the writer.');
        } catch (ConnectionException $exception) {
            $this->assertSame('broken pipe during write', $exception->getMessage());
            $this->assertSame(32, $exception->transportCode());
        }

        $this->assertTrue($singleConnection->isClosed());
    }

    public function testEarlyTerminalResponseLeavingNativeStreamOpenRetiresSlotAndPreservesSiblings(): void
    {
        $singleClient = new ConnectionTestClient;
        $singleClient->keepStreamOpenOnEnd[1] = true;
        $retired = false;
        $singleConnection = $this->connection(
            new ConnectionTestClientFactory($singleClient),
            onRetired: static function () use (&$retired): void {
                $retired = true;
            },
        );
        $single = $this->state();
        $this->start($singleConnection, $this->request(pipeline: true), $single);
        $singleClient->respond($this->trailersOnly(1, StatusCode::PermissionDenied->value));

        $this->assertSame(StatusCode::PermissionDenied, $single->status()->code());
        $this->assertTrue($singleConnection->isClosed());
        $this->assertTrue($retired);

        $sharedClient = new ConnectionTestClient;
        $sharedClient->keepStreamOpenOnEnd[1] = true;
        $sharedConnection = $this->connection(new ConnectionTestClientFactory($sharedClient));
        $early = $this->state();
        $sibling = $this->state();
        $this->start($sharedConnection, $this->request(pipeline: true), $early);
        $this->start($sharedConnection, $this->request(), $sibling);
        $sharedClient->respond($this->trailersOnly(1, StatusCode::PermissionDenied->value));

        $this->assertSame(StatusCode::PermissionDenied, $early->status()->code());
        $this->assertFalse($sharedConnection->isAccepting());
        $this->assertFalse($sharedConnection->isClosed());

        $sharedClient->respond($this->trailersOnly(3));
        $this->assertSame(StatusCode::Ok, $sibling->status()->code());
        $this->assertTrue($sharedConnection->isClosed());
    }

    public function testAbandonedStateSkipsNativeSendAfterConnectAndSemaphoreWaits(): void
    {
        $client = new ConnectionTestClient;
        $factory = new ConnectionTestClientFactory($client);
        $connectState = $this->state();
        $factory->makeCallback = static function () use ($connectState): void {
            $connectState->abandonIfIncomplete();
        };
        $connection = $this->connection($factory);

        $this->assertTrue($connection->start(
            fn (): Request => $this->request(),
            $connectState,
            Deadline::fromTimeout(null),
        ));
        $this->assertSame([], $client->sentRequests);
        $this->assertTrue($connection->isAccepting());

        $releaseFirstSend = new Channel(1);
        $firstSendEntered = new Channel(1);
        $firstSendReleased = false;
        $client->sendUsing(static function () use ($firstSendEntered, $releaseFirstSend, &$firstSendReleased): int {
            $firstSendEntered->push(true);
            $firstSendReleased = $releaseFirstSend->pop(1.0) === true;

            return 1;
        });
        $first = $this->state();
        $queued = $this->state();

        try {
            $results = parallel([
                'first' => fn (): bool => $connection->start(
                    fn (): Request => $this->request(),
                    $first,
                    Deadline::fromTimeout(null),
                ),
                'queued' => function () use ($connection, $queued, $releaseFirstSend): array {
                    try {
                        $result = $connection->start(
                            fn (): Request => $this->request(),
                            $queued,
                            Deadline::fromTimeout(null),
                        );
                        $canceled = Coroutine::isCanceled();
                        $releaseFirstSend->push(true);

                        return [
                            'result' => $result,
                            'canceled' => $canceled,
                        ];
                    } finally {
                        $releaseFirstSend->close();
                    }
                },
                'abandon' => function () use ($queued, $firstSendEntered): void {
                    $this->assertTrue($firstSendEntered->pop(1.0));
                    $queued->abandonIfIncomplete();
                },
            ]);
        } finally {
            $firstSendEntered->close();
            $releaseFirstSend->close();
        }

        $this->assertTrue($firstSendReleased);
        $this->assertTrue($results['first']);
        $this->assertTrue($results['queued']['result']);
        $this->assertFalse($results['queued']['canceled']);
        $this->assertCount(1, $client->sentRequests);
        $client->respond($this->trailersOnly(1));
        $this->assertSame(StatusCode::Ok, $first->status()->code());
        $connection->close();
    }

    public function testTerminalResponseFailuresDoNotStrandTheTargetState(): void
    {
        $inspectClient = new class extends ConnectionTestClient {
            public function isStreamOpen(int $streamId): bool
            {
                throw new HttpClientException('native stream inspection failed', 77);
            }
        };
        $inspectClosed = new Channel(1);
        $inspectClient->closeUsing(static function () use ($inspectClosed): void {
            $inspectClosed->push(true);
        });
        $inspectConnection = $this->connection(new ConnectionTestClientFactory($inspectClient));
        $inspectTarget = $this->state();
        $inspectSibling = $this->state();
        $this->start($inspectConnection, $this->request(), $inspectTarget);
        $this->start($inspectConnection, $this->request(), $inspectSibling);
        $inspectClient->respond($this->trailersOnly(1));

        $this->assertTrue($inspectClosed->pop(1.0));
        $this->assertTrue($inspectConnection->isClosed());

        foreach ([$inspectTarget, $inspectSibling] as $state) {
            $failure = $state->finalFailure();
            $this->assertInstanceOf(ConnectionException::class, $failure);
            $this->assertSame('native stream inspection failed', $failure->getMessage());
            $this->assertSame(77, $failure->transportCode());
        }

        $handleClient = new ConnectionTestClient;
        $handleClosed = new Channel(1);
        $handleClient->closeUsing(static function () use ($handleClosed): void {
            $handleClosed->push(true);
        });
        $handleConnection = $this->connection(new ConnectionTestClientFactory($handleClient));
        $handleTarget = $this->state();
        $handleSibling = $this->state();
        $this->start($handleConnection, $this->request(), $handleTarget);
        $this->start($handleConnection, $this->request(), $handleSibling);
        $handleClient->respond(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '0',
                'x-empty' => [],
            ],
            '',
            false,
        ));

        $this->assertTrue($handleClosed->pop(1.0));
        $this->assertTrue($handleConnection->isClosed());

        foreach ([$handleTarget, $handleSibling] as $state) {
            $failure = $state->finalFailure();
            $this->assertInstanceOf(ConnectionException::class, $failure);
            $this->assertSame('A transport header must contain a non-empty list of string values.', $failure->getMessage());
        }
    }

    #[TestWith([false], 'retire after abandoned stream')]
    #[TestWith([true], 'explicit close')]
    public function testOrdinaryCloseFailureIsReportedOnRetirementAndThrownOnExplicitClose(bool $explicitClose): void
    {
        $closeFailure = new HttpClientException('Close failed.', 5);
        $this->expectReported($explicitClose ? null : $closeFailure);
        $client = new ConnectionTestClient;
        $client->closeUsing(static function () use ($closeFailure): void {
            throw $closeFailure;
        });
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $this->start($connection, $this->request(), $state);

        if ($explicitClose) {
            try {
                $connection->close();
                $this->fail('Expected explicit close to throw the native close failure.');
            } catch (ConnectionException $exception) {
                $this->assertStringContainsString('also failed to close', $exception->getMessage());
                $this->assertSame($closeFailure, $exception->getPrevious());
                $this->assertSame(5, $exception->transportCode());
            }

            $this->assertTrue($connection->isClosed());
            $this->assertSame(1, $client->closeCount);

            $this->expectException(ConnectionException::class);
            $state->status();

            return;
        }

        $state->failWithStatus(new Status(StatusCode::Cancelled, 'canceled'));
        $connection->retire();

        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
        $this->assertSame(StatusCode::Cancelled, $state->status()->code());
    }

    #[TestWith([false], 'plain cancellation')]
    #[TestWith([true], 'wrapped cleanup failure')]
    public function testCloseReportsCanceledReceiverCleanupFailureAndKeepsPlainCancellationQuiet(
        bool $wrappedCleanupFailure,
    ): void {
        $recvException = $wrappedCleanupFailure
            ? new RuntimeException('Recv cleanup failed.', previous: new CanceledException('cancel recv'))
            : new CanceledException('cancel recv');
        $this->expectReported($wrappedCleanupFailure ? $recvException : null);
        $client = new class($recvException) extends ConnectionTestClient {
            private Channel $wait;

            public function __construct(private readonly Throwable $recvException)
            {
                parent::__construct();
                $this->wait = new Channel(1);
            }

            public function recv(float $timeout = 0): ?ResponseInterface
            {
                $this->wait->pop($timeout);

                if ($this->wait->wasCanceled()) {
                    throw $this->recvException;
                }

                return null;
            }
        };
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $state = $this->state();
        $this->start($connection, $this->request(), $state);

        $connection->close();

        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    public function testQueuedWritePreservesRealTransportFailureAndAllowsReentrantClose(): void
    {
        $client = new ConnectionTestClient;
        $connection = $this->connection(new ConnectionTestClientFactory($client));
        $target = $this->state();
        $holder = $this->state();
        $this->start($connection, $this->request(pipeline: true), $target);
        $this->start($connection, $this->request(pipeline: true), $holder);

        $holderEntered = new Channel(1);
        $releaseHolder = new Channel(1);
        $holderReleased = false;
        $client->writeUsing(static function () use ($holderEntered, $releaseHolder, &$holderReleased): void {
            $holderEntered->push(true);
            $holderReleased = $releaseHolder->pop(2.0) === true;

            throw new HttpClientException('wire broke', 54);
        });

        try {
            $results = parallel([
                'holder' => static function () use ($connection, $holder): ?Throwable {
                    try {
                        $connection->write($holder, 'holder', false, Deadline::fromTimeout(null));
                    } catch (Throwable $throwable) {
                        return $throwable;
                    }

                    return null;
                },
                'queued' => static function () use ($connection, $target): ?Throwable {
                    try {
                        $connection->write($target, 'target', false, Deadline::fromTimeout(null));
                    } catch (Throwable $throwable) {
                        $connection->close();

                        return $throwable;
                    }

                    return null;
                },
                'release' => function () use ($holderEntered, $releaseHolder): void {
                    try {
                        $this->assertTrue($holderEntered->pop(1.0));
                        $releaseHolder->push(true);
                    } finally {
                        $releaseHolder->close();
                    }
                },
            ]);
        } finally {
            $holderEntered->close();
            $releaseHolder->close();
        }

        $this->assertTrue($holderReleased);
        $this->assertInstanceOf(ConnectionException::class, $results['holder']);
        $this->assertInstanceOf(ConnectionException::class, $results['queued']);
        $this->assertSame('wire broke', $results['queued']->getMessage());
        $this->assertSame(54, $results['queued']->transportCode());
        $this->assertTrue($connection->isClosed());
        $this->assertSame(1, $client->closeCount);
    }

    public function testWrappedCancellationFromCustomConnectAndReceiveIsPreservedAndIsolated(): void
    {
        $connectWrapped = new RuntimeException('connect canceled', previous: new CanceledException('cancel connect'));
        $connectFactory = new ConnectionTestClientFactory(new ConnectionTestClient);
        $connectFactory->makeCallback = static fn (): never => throw $connectWrapped;
        $connectConnection = $this->connection($connectFactory);
        $connectState = $this->state();
        $caught = null;

        try {
            $this->start($connectConnection, $this->request(), $connectState);
        } catch (Throwable $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($connectWrapped, $caught);
        $this->assertTrue($connectConnection->isClosed());

        $recvClient = new ConnectionTestClient;
        $recvClosed = new Channel(1);
        $recvClient->closeUsing(static function () use ($recvClosed): void {
            $recvClosed->push(true);
        });
        $recvConnection = $this->connection(new ConnectionTestClientFactory($recvClient));
        $recvState = $this->state();
        $this->start($recvConnection, $this->request(), $recvState);
        $recvClient->failReceive(new RuntimeException('recv canceled', previous: new CanceledException('cancel recv')));

        $this->assertTrue($recvClosed->pop(1.0));
        $this->assertInstanceOf(ConnectionException::class, $recvState->finalFailure());
        $this->assertInstanceOf(ForeignCancellationException::class, $recvState->finalFailure()->getPrevious());
        $this->assertFalse(FrameworkCoroutine::causedByCancellation($recvState->finalFailure()));
    }

    private function start(
        Connection $connection,
        Request $request,
        StreamState $state,
        ?Deadline $deadline = null,
    ): void {
        $connection->start(
            static fn (): Request => $request,
            $state,
            $deadline ?? Deadline::fromTimeout(null),
        );
    }

    private function connection(
        ClientFactoryInterface $factory,
        ?Closure $onRetired = null,
        array $settings = [],
    ): Connection {
        $connectTimeout = $settings['connect_timeout'] ?? 3.0;
        $writeTimeout = $settings['write_timeout'] ?? 60.0;
        unset($settings['connect_timeout'], $settings['write_timeout']);
        $connection = new Connection(
            $factory,
            Endpoint::parse('https://example.test:8443'),
            $connectTimeout,
            $writeTimeout,
            $settings,
            $onRetired,
        );
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * Expect the failure to be reported through the exception handler, or nothing when it is null.
     */
    private function expectReported(?Throwable $failure): void
    {
        $handler = Double::for(ExceptionHandler::class)->strict();

        if ($failure === null) {
            $handler->expects('report')->never();
        } else {
            $handler->expects('report')->with(Argument::same($failure));
        }

        $container = new Container;
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
    }

    private function state(
        ?Deadline $deadline = null,
        int $maxBufferedMessages = 128,
        int $maxReceiveMessageSize = 1024,
    ): StreamState {
        return new StreamState(
            $deadline ?? Deadline::fromTimeout(null),
            $maxReceiveMessageSize,
            8192,
            $maxBufferedMessages,
            4096,
        );
    }

    private function request(bool $pipeline = false): Request
    {
        return new Request(
            '/testing.Service/Unary',
            'POST',
            '',
            [],
            $pipeline,
            true,
        );
    }

    private function trailersOnly(int $streamId, int $status = 0): Response
    {
        return new Response(
            $streamId,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => (string) $status,
            ],
            '',
            false,
        );
    }
}

class ConnectionTestClientFactory implements ClientFactoryInterface
{
    /** @var list<array{host: string, port: int, ssl: bool, settings: array<string, mixed>}> */
    public array $calls = [];

    public int $delayMicroseconds = 0;

    public ?Closure $makeCallback = null;

    /** @var list<ClientInterface|Throwable> */
    private array $results;

    public function __construct(ClientInterface|Throwable ...$results)
    {
        $this->results = $results;
    }

    public function make(
        string $host,
        int $port = 80,
        bool $ssl = false,
        array $settings = [],
    ): ClientInterface {
        $this->calls[] = compact('host', 'port', 'ssl', 'settings');

        if ($this->delayMicroseconds > 0) {
            usleep($this->delayMicroseconds);
        }

        ($this->makeCallback ?? static function (): void {
        })();

        $result = array_shift($this->results)
            ?? throw new LogicException('No fake HTTP/2 client remains.');

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}

class ConnectionTestClient implements ClientInterface
{
    public bool $connected = true;

    public bool $draining = false;

    public int $closeCount = 0;

    public int $operationDelayMicroseconds = 0;

    public int $maximumConcurrentOperations = 0;

    /** @var array<int, bool> */
    public array $streams = [];

    /** @var array<int, true> */
    public array $keepStreamOpenOnEnd = [];

    /** @var list<RequestInterface> */
    public array $sentRequests = [];

    /** @var list<?float> */
    public array $sendTimeouts = [];

    /** @var list<array{stream_id: int, data: string, end: bool}> */
    public array $writes = [];

    /** @var list<?float> */
    public array $writeTimeouts = [];

    private int $nextStreamId = 1;

    private int $concurrentOperations = 0;

    private Channel $events;

    /** @var null|Closure(): int */
    private ?Closure $sendCallback = null;

    /** @var null|Closure(): void */
    private ?Closure $writeCallback = null;

    /** @var null|Closure(): void */
    private ?Closure $receiveCallback = null;

    /** @var null|Closure(): void */
    private ?Closure $closeCallback = null;

    public function __construct()
    {
        $this->events = new Channel(128);
    }

    public function sendUsing(Closure $callback): void
    {
        $this->sendCallback = $callback;
    }

    public function writeUsing(Closure $callback): void
    {
        $this->writeCallback = $callback;
    }

    public function receiveUsing(Closure $callback): void
    {
        $this->receiveCallback = $callback;
    }

    public function closeUsing(Closure $callback): void
    {
        $this->closeCallback = $callback;
    }

    public function respond(ResponseInterface $response): void
    {
        $this->events->push($response);
    }

    public function poll(): void
    {
        $this->events->push('poll');
    }

    public function failReceive(Throwable $throwable): void
    {
        $this->events->push($throwable);
    }

    public function send(RequestInterface $request, ?float $timeout = null): int
    {
        $this->sentRequests[] = $request;
        $this->sendTimeouts[] = $timeout;
        $this->beginOperation();

        try {
            if ($this->operationDelayMicroseconds > 0) {
                usleep($this->operationDelayMicroseconds);
            }

            $streamId = $this->sendCallback === null
                ? $this->nextStreamId
                : ($this->sendCallback)();
            $this->nextStreamId = max($this->nextStreamId + 2, $streamId + 2);
            $this->streams[$streamId] = true;

            return $streamId;
        } finally {
            $this->finishOperation();
        }
    }

    public function recv(float $timeout = 0): ?ResponseInterface
    {
        if ($this->receiveCallback !== null) {
            $callback = $this->receiveCallback;
            $this->receiveCallback = null;
            $callback();
        }

        $event = $this->events->pop($timeout);

        if ($event === false || $event === 'poll') {
            return null;
        }

        if ($event instanceof Throwable) {
            throw $event;
        }

        if ($event->isEndStream()) {
            if (! isset($this->keepStreamOpenOnEnd[$event->getStreamId()])) {
                unset($this->streams[$event->getStreamId()]);
            }
        } else {
            $this->streams[$event->getStreamId()] = true;
        }

        return $event;
    }

    public function write(
        int $streamId,
        string $data,
        bool $end = false,
        ?float $timeout = null,
    ): void {
        $this->beginOperation();

        try {
            if ($this->operationDelayMicroseconds > 0) {
                usleep($this->operationDelayMicroseconds);
            }

            ($this->writeCallback ?? static function (): void {
            })();
            $this->writes[] = [
                'stream_id' => $streamId,
                'data' => $data,
                'end' => $end,
            ];
            $this->writeTimeouts[] = $timeout;
        } finally {
            $this->finishOperation();
        }
    }

    public function close(): void
    {
        ++$this->closeCount;
        ($this->closeCallback ?? static function (): void {
        })();
        $this->connected = false;

        foreach (array_keys($this->streams) as $streamId) {
            $this->streams[$streamId] = false;
        }

        $this->events->close();
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function isDraining(): bool
    {
        return $this->connected && $this->draining;
    }

    public function isStreamOpen(int $streamId): bool
    {
        return $this->streams[$streamId] ?? false;
    }

    private function beginOperation(): void
    {
        ++$this->concurrentOperations;
        $this->maximumConcurrentOperations = max(
            $this->maximumConcurrentOperations,
            $this->concurrentOperations,
        );
    }

    private function finishOperation(): void
    {
        --$this->concurrentOperations;
    }
}

class ConnectionCloseWaitTestClient extends ConnectionTestClient
{
    public bool $waiting = false;

    public bool $receiverCleanupCompleted = false;

    public function recv(float $timeout = 0): ?ResponseInterface
    {
        $this->waiting = true;
        Coroutine::defer(function (): void {
            usleep(1000);
            $this->receiverCleanupCompleted = true;
        });

        try {
            return parent::recv($timeout);
        } finally {
            $this->waiting = false;
        }
    }

    public function close(): void
    {
        if ($this->waiting) {
            throw new HttpClientException('Coroutine socket close wait');
        }

        if (! $this->receiverCleanupCompleted) {
            throw new HttpClientException('Coroutine receiver cleanup wait');
        }

        parent::close();
    }
}
