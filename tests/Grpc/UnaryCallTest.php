<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Closure;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Exceptions\HttpClientException;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\RetryBackoff;
use Hypervel\Grpc\Client\RetryPolicy;
use Hypervel\Grpc\Client\StreamState;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\Contracts\GrpcOperationObserver;
use Hypervel\Grpc\Exceptions\ConnectionException;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\GrpcOperation;
use Hypervel\Grpc\GrpcOperationHandle;
use Hypervel\Grpc\GrpcOperationResult;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\Protocol\ServiceMethod;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function count;
use function Hypervel\Coroutine\parallel;
use function usleep;

class UnaryCallTest extends TestCase
{
    public function testWaitReturnsAndCachesOneDeserializedMessageForConcurrentWaiters(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $deserializations = 0;
        $call = $this->call(
            $state,
            $deadline,
            static function (string $payload) use (&$deserializations): Message {
                ++$deserializations;
                $message = new StringValue;
                $message->mergeFromString($payload);

                return $message;
            },
        );

        $results = parallel([
            'first' => static fn (): Message => $call->wait(),
            'second' => static fn (): Message => $call->wait(),
            'response' => function () use ($state): null {
                usleep(1_000);
                $this->respondSuccessfully($state, 'hello');

                return null;
            },
        ]);

        $this->assertInstanceOf(StringValue::class, $results['first']);
        $this->assertSame('hello', $results['first']->getValue());
        $this->assertSame($results['first'], $results['second']);
        $this->assertSame(1, $deserializations);
        $this->assertSame($results['first'], $call->wait());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledUnaryDeserializationCanBeResumedByAnotherWaiter(bool $cleanupThrows): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respondSuccessfully($state, 'hello');
        $cancellation = null;
        $cleanupException = new RuntimeException('Deserializer cleanup failed.');
        $blocker = new Channel(1);
        $deserializations = 0;
        $call = $this->call(
            $state,
            $deadline,
            static function (string $payload) use (&$deserializations, &$cancellation, $blocker, $cleanupThrows, $cleanupException): Message {
                ++$deserializations;

                if ($deserializations === 1) {
                    try {
                        $blocker->pop();
                    } catch (CanceledException $exception) {
                        $cancellation = $exception;

                        throw $exception;
                    } finally {
                        if ($cleanupThrows) {
                            usleep(1000);

                            throw $cleanupException;
                        }
                    }
                }

                $message = new StringValue;
                $message->mergeFromString($payload);

                return $message;
            },
        );

        $failure = null;
        $waiter = EngineCoroutine::create(static function () use ($call, &$failure): void {
            try {
                $call->wait();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
            EngineCoroutine::join([$waiter->getId()], 1);
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $this->assertSame($cleanupThrows ? $cleanupException : $cancellation, $failure);
            $this->assertSame('hello', $call->wait()->getValue());
            $this->assertSame(2, $deserializations);
        } finally {
            $blocker->close();
            EngineCoroutine::join([$waiter->getId()], 1);
        }
    }

    public function testCancellingOneMetadataWaiterDoesNotFailTheCall(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $call = $this->call($state, $deadline);
        $cancellation = null;
        $waiter = EngineCoroutine::create(function () use ($call, &$cancellation): void {
            try {
                $call->metadata();
            } catch (CanceledException $exception) {
                $cancellation = $exception;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $this->assertFalse($state->isComplete());
        } finally {
            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }

        $this->respondSuccessfully($state, 'hello');

        $this->assertSame('hello', $call->wait()->getValue());
    }

    public function testCancelPublishesOneStableCanceledOutcome(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $abandonments = 0;
        $state->onAbandon(static function () use (&$abandonments): void {
            ++$abandonments;
        });
        $call = $this->call($state, $deadline);

        $call->cancel();
        $call->cancel();

        $this->assertSame(StatusCode::Cancelled, $call->status()->code());
        $this->assertSame(1, $abandonments);

        try {
            $call->wait();
            $this->fail('Expected the canceled call to fail.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::Cancelled, $exception->status()->code());
        }
    }

    public function testCancelMapsARetryableCompletedAttemptAcrossEveryObserver(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: [
                'grpc-retry-pushback-ms' => '0',
                'x-trailer' => 'trailing',
            ],
        ));
        $attempts = 0;
        $call = $this->call(
            $state,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
        );

        $call->cancel();

        $this->assertNull($call->metadata()->first('x-trailer'));
        $this->assertSame('trailing', $call->trailers()->first('x-trailer'));
        $this->assertSame(StatusCode::Cancelled, $call->status()->code());
        $this->assertSame(0, $attempts);

        try {
            $call->wait();
            $this->fail('Expected the canceled call to fail.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::Cancelled, $exception->status()->code());
        }
    }

    #[TestWith([null])]
    #[TestWith(['failure'], 'observer failure')]
    #[TestWith(['cancellation'], 'observer cancellation')]
    public function testDroppingAnUnfinishedCallFinishesObservationWithoutAResultAndReleasesResources(?string $observerFailure): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $abandonments = 0;
        $state->onAbandon(static function () use (&$abandonments): void {
            ++$abandonments;
        });
        $observer = new UnaryCallGrpcOperationObserverStub;
        $observer->failure = match ($observerFailure) {
            'failure' => new RuntimeException('observer failed'),
            'cancellation' => new CanceledException,
            default => null,
        };
        $operationHandle = new GrpcOperationHandle(
            new UnaryCallGrpcOperationStub,
            [[$observer, null]],
        );
        $call = $this->call($state, $deadline, operationHandle: $operationHandle);

        unset($call);

        $this->assertSame(1, $abandonments);
        $this->assertTrue($state->isAbandoned());
        $this->assertCount(1, $observer->results);
        $this->assertNull($observer->results[0]->status);
        $this->assertNull($observer->results[0]->exception);
        $this->assertTrue($operationHandle->isFinished());
    }

    public function testDroppingACompletedCallFinishesObservationWithItsTransportResult(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $observer = new UnaryCallGrpcOperationObserverStub;
        $call = $this->call(
            $state,
            $deadline,
            operationHandle: new GrpcOperationHandle(new UnaryCallGrpcOperationStub, [[$observer, null]]),
        );

        unset($call);

        $this->assertFalse($state->isAbandoned());
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Unavailable, $observer->results[0]->status?->code());
    }

    public function testWaitRejectsAResponseWithoutAMessage(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle($this->trailersOnly(status: StatusCode::Ok));
        $call = $this->call($state, $deadline);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIsOrContains('must contain exactly one message');

        $call->wait();
    }

    public function testWaitRejectsMultipleResponseMessagesAndStoresTheProtocolFailure(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $encoder = new FrameEncoder(1024);
        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $encoder->encode($this->serialized('first'))
                . $encoder->encode($this->serialized('second')),
            true,
        ));
        $state->handle($this->finalTrailers(StatusCode::Ok));
        $call = $this->call($state, $deadline);

        try {
            $call->wait();
            $this->fail('Expected multiple unary response messages to fail.');
        } catch (ProtocolException $exception) {
            $this->assertStringContainsString('cannot contain multiple messages', $exception->getMessage());
        }

        $this->expectException(ProtocolException::class);
        $call->status();
    }

    public function testWaitThrowsMetadataRichRpcExceptionForANonOkStatus(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => (string) StatusCode::NotFound->value,
                'grpc-message' => 'missing',
                'x-trailing' => 'value',
            ],
            '',
            false,
        ));
        $call = $this->call($state, $deadline);

        try {
            $call->wait();
            $this->fail('Expected the peer RPC error to be thrown.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::NotFound, $exception->status()->code());
            $this->assertSame('missing', $exception->getMessage());
            $this->assertSame('value', $exception->trailers()->first('x-trailing'));
            $this->assertSame('/testing.Service/Unary', $exception->method());
            $this->assertSame('example.test:8443', $exception->target());
        }
    }

    public function testMetadataStatusTrailersAndPeerRemainObservable(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respondSuccessfully($state, 'hello');
        $call = $this->call($state, $deadline);

        $this->assertSame('initial', $call->metadata()->first('x-metadata'));
        $this->assertSame('trailing', $call->trailers()->first('x-trailer'));
        $this->assertSame(StatusCode::Ok, $call->status()->code());
        $this->assertSame('example.test:8443', $call->peer());
    }

    public function testTransportFailuresAreStoredForEveryObserver(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $failure = new ConnectionException(
            'example.test:8443',
            'socket lost',
            104,
            new HttpClientException('socket lost', 104),
        );
        $state->fail($failure);
        $observer = new UnaryCallGrpcOperationObserverStub;
        $operationHandle = new GrpcOperationHandle(
            new UnaryCallGrpcOperationStub,
            [[$observer, null]],
        );
        $call = $this->call($state, $deadline, operationHandle: $operationHandle);

        foreach (['wait', 'metadata', 'status', 'trailers'] as $method) {
            try {
                $call->{$method}();
                $this->fail("Expected {$method} to rethrow the transport failure.");
            } catch (ConnectionException $exception) {
                $this->assertSame($failure, $exception);
            }
        }

        $call->cancel();

        $this->assertCount(1, $observer->results);
        $this->assertSame($failure, $observer->results[0]->exception);
    }

    public function testTrailersOnlyRetryTransitionsToASecondAttempt(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: ['grpc-retry-pushback-ms' => '0'],
        ));
        $previousAttempts = [];
        $observer = new UnaryCallGrpcOperationObserverStub;
        $operationHandle = new GrpcOperationHandle(
            new UnaryCallGrpcOperationStub,
            [[$observer, null]],
        );
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: function (int $attempts, StreamState $state) use (&$previousAttempts): void {
                $previousAttempts[] = $attempts;
                $this->respondSuccessfully($state, 'retried');
            },
            operationHandle: $operationHandle,
        );

        $response = $call->wait();

        $this->assertInstanceOf(StringValue::class, $response);
        $this->assertSame('retried', $response->getValue());
        $this->assertSame([1], $previousAttempts);
        $this->assertTrue($operationHandle->isFinished());
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Ok, $observer->results[0]->status?->code());
        $this->assertNull($observer->results[0]->exception);
        $this->assertSame(2, $observer->results[0]->attemptCount);
    }

    public function testMetadataRetriesAResetOnlyUntilInitialHeadersArrive(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_INTERNAL_ERROR));
        $retries = 0;
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 3, initialBackoff: 0.001, retryableStatusCodes: [StatusCode::Internal]),
            attemptFactory: static function (int $previousAttempts, StreamState $state) use (&$retries): void {
                ++$retries;
                $state->handle(new Response(3, -3, [
                    'content-type' => 'application/grpc',
                    'x-request-id' => 'started',
                ], null, false, SWOOLE_HTTP2_ERROR_INTERNAL_ERROR));
            },
        );

        $this->assertSame(['x-request-id' => ['started']], $call->metadata()->all());
        $this->assertSame(StatusCode::Internal, $call->status()->code());
        $this->assertSame(1, $retries);
    }

    public function testWaiterCancellationDuringRetryBackoffRestoresTheBackoffSequence(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $policy = new RetryPolicy(
            maxAttempts: 2,
            initialBackoff: 60,
            maxBackoff: 60,
        );
        $backoff = new RetryBackoff($policy, new Randomizer(new Mt19937(1234)));
        $waiterCompleted = new Channel(1);
        $cancellation = null;
        $failure = null;
        $attempts = 0;
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: function (int $previousAttempts, StreamState $state) use (&$attempts): void {
                ++$attempts;
                $this->respondSuccessfully($state, 'retried');
            },
            retryBackoff: $backoff,
        );

        $waiter = EngineCoroutine::create(static function () use (
            $call,
            $waiterCompleted,
            &$cancellation,
            &$failure,
        ): void {
            try {
                $call->status();
            } catch (CanceledException $exception) {
                $cancellation = $exception;
            } catch (Throwable $throwable) {
                $failure = $throwable;
            } finally {
                $waiterCompleted->push(true);
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
            $this->assertTrue($waiterCompleted->pop(1));
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $this->assertNull($failure);
            $this->assertSame(0, $backoff->checkpoint());
            $this->assertSame(0, $attempts);
        } finally {
            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledRetryDoesNotPreventALaterRetry(bool $cleanupThrows): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $policy = new RetryPolicy(maxAttempts: 2, initialBackoff: 0.001, maxBackoff: 0.001);
        $backoff = new RetryBackoff($policy, new Randomizer(new Mt19937(1234)));
        $factoryStarted = new Channel(2);
        $releaseFactory = new Channel(1);
        $waiterCompleted = new Channel(1);
        $cancellation = null;
        $failure = null;
        $attempts = 0;
        $cleanupException = new RuntimeException('Retry preparation cleanup failed.');
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: function (int $previousAttempts, StreamState $state) use (
                $factoryStarted,
                $releaseFactory,
                &$attempts,
                $cleanupThrows,
                $cleanupException,
            ): void {
                try {
                    $factoryStarted->push(true);
                    $releaseFactory->pop();
                } catch (CanceledException $exception) {
                    try {
                        throw $exception;
                    } finally {
                        if ($cleanupThrows) {
                            usleep(1000);

                            throw $cleanupException;
                        }
                    }
                }
                ++$attempts;
                $this->respondSuccessfully($state, 'retried');
            },
            retryBackoff: $backoff,
        );
        $waiter = EngineCoroutine::create(static function () use (
            $call,
            $waiterCompleted,
            &$cancellation,
            &$failure,
        ): void {
            try {
                $call->status();
            } catch (CanceledException $exception) {
                $cancellation = $exception;
            } catch (Throwable $throwable) {
                $failure = $throwable;
            } finally {
                $waiterCompleted->push(true);
            }
        });

        try {
            $this->assertTrue($factoryStarted->pop(1));
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
            $this->assertTrue($waiterCompleted->pop(1));
            EngineCoroutine::join([$waiter->getId()], 1);
            if ($cleanupThrows) {
                $this->assertSame($cleanupException, $failure);
                $this->assertInstanceOf(CanceledException::class, $failure->getPrevious());
            } else {
                $this->assertInstanceOf(CanceledException::class, $cancellation);
                $this->assertNull($failure);
            }
            $this->assertSame(0, $backoff->checkpoint());
            $this->assertSame(0, $attempts);

            $this->assertTrue($releaseFactory->push(true));
            $this->assertSame(StatusCode::Ok, $call->status()->code());
            $this->assertTrue($factoryStarted->pop(1));
            $this->assertSame(1, $attempts);
        } finally {
            $releaseFactory->push(true, 0.001);

            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }
    }

    public function testCancelWakesARetryBackoffWithoutStartingAnotherAttempt(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $attempts = 0;
        $status = null;
        $failure = null;
        $waiterCompleted = new Channel(1);
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(
                maxAttempts: 2,
                initialBackoff: 60,
                maxBackoff: 60,
            ),
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
        );
        $waiter = EngineCoroutine::create(static function () use (
            $call,
            $waiterCompleted,
            &$status,
            &$failure,
        ): void {
            try {
                $status = $call->status();
            } catch (Throwable $throwable) {
                $failure = $throwable;
            } finally {
                $waiterCompleted->push(true);
            }
        });

        try {
            $this->assertCancellationReturnsPromptly($call);
            $this->assertTrue($waiterCompleted->pop(1));

            $this->assertNull($failure);
            $this->assertSame(StatusCode::Cancelled, $status?->code());
            $this->assertSame(0, $attempts);
            $this->assertFalse(EngineCoroutine::exists($waiter->getId()));
        } finally {
            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }
    }

    public function testCancelDuringAttemptCreationAbandonsTheUnpublishedAttempt(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: ['grpc-retry-pushback-ms' => '0'],
        ));
        $factoryStarted = new Channel(1);
        $releaseFactory = new Channel(1);
        $waiterCompleted = new Channel(1);
        $replacement = null;
        $status = null;
        $failure = null;
        $observer = new UnaryCallGrpcOperationObserverStub;
        $operationHandle = new GrpcOperationHandle(
            new UnaryCallGrpcOperationStub,
            [[$observer, null]],
        );
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: static function (int $previousAttempts, StreamState $state) use (
                $factoryStarted,
                $releaseFactory,
                &$replacement,
            ): void {
                $replacement = $state;
                $factoryStarted->push(true);
                $releaseFactory->pop();
            },
            operationHandle: $operationHandle,
        );
        $waiter = EngineCoroutine::create(static function () use (
            $call,
            $waiterCompleted,
            &$status,
            &$failure,
        ): void {
            try {
                $status = $call->status();
            } catch (Throwable $throwable) {
                $failure = $throwable;
            } finally {
                $waiterCompleted->push(true);
            }
        });

        try {
            $this->assertTrue($factoryStarted->pop(1));
            $this->assertCancellationReturnsPromptly($call);
            $this->assertInstanceOf(StreamState::class, $replacement);
            $this->assertTrue($replacement->isAbandoned());
            $this->assertTrue($releaseFactory->push(true));
            $this->assertTrue($waiterCompleted->pop(1));
        } finally {
            $releaseFactory->push(true, 0.001);

            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }

        $this->assertNull($failure);
        $this->assertSame(StatusCode::Cancelled, $status?->code());
        $this->assertInstanceOf(StreamState::class, $replacement);
        $this->assertTrue($replacement->isAbandoned());
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Cancelled, $observer->results[0]->status?->code());
        $this->assertSame(1, $observer->results[0]->attemptCount);
    }

    public function testLogicalCancellationSuppressesAnOrdinaryFailureFromTheUnpublishedAttemptFactory(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: [
                'grpc-retry-pushback-ms' => '0',
                'x-trailer' => 'trailing',
            ],
        ));
        $factoryStarted = new Channel(1);
        $releaseFactory = new Channel(1);
        $waiterCompleted = new Channel(1);
        $factoryFailure = new RuntimeException('Attempt creation failed.');
        $status = null;
        $waiterFailure = null;
        $observer = new UnaryCallGrpcOperationObserverStub;
        $operationHandle = new GrpcOperationHandle(
            new UnaryCallGrpcOperationStub,
            [[$observer, null]],
        );
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            // First-party factories do not currently throw after yielding; this pins the internal seam's cancellation invariant.
            attemptFactory: static function () use (
                $factoryStarted,
                $releaseFactory,
                $factoryFailure,
            ): never {
                $factoryStarted->push(true);
                $releaseFactory->pop();

                throw $factoryFailure;
            },
            operationHandle: $operationHandle,
        );
        $waiter = EngineCoroutine::create(static function () use (
            $call,
            $waiterCompleted,
            &$status,
            &$waiterFailure,
        ): void {
            try {
                $status = $call->status();
            } catch (Throwable $throwable) {
                $waiterFailure = $throwable;
            } finally {
                $waiterCompleted->push(true);
            }
        });

        try {
            $this->assertTrue($factoryStarted->pop(1));
            $this->assertCancellationReturnsPromptly($call);
            $this->assertTrue($releaseFactory->push(true));
            $this->assertTrue($waiterCompleted->pop(1));
        } finally {
            $releaseFactory->push(true, 0.001);

            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }

        $this->assertNull($waiterFailure);
        $this->assertSame(StatusCode::Cancelled, $status?->code());
        $this->assertNull($call->metadata()->first('x-trailer'));
        $this->assertSame('trailing', $call->trailers()->first('x-trailer'));
        $this->assertSame(StatusCode::Cancelled, $call->status()->code());

        try {
            $call->wait();
            $this->fail('Expected the canceled call to fail.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::Cancelled, $exception->status()->code());
        }

        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Cancelled, $observer->results[0]->status?->code());
        $this->assertSame(1, $observer->results[0]->attemptCount);
    }

    public function testConcurrentObserversCreateOnlyOneRetryAttempt(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: ['grpc-retry-pushback-ms' => '0'],
        ));
        $attempts = 0;
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: function (int $previousAttempts, StreamState $state) use (&$attempts): void {
                ++$attempts;
                usleep(1_000);
                $this->respondSuccessfully($state, 'retried');
            },
        );

        $results = parallel([
            'status' => static fn () => $call->status(),
            'wait' => static fn () => $call->wait(),
        ]);

        $this->assertSame(StatusCode::Ok, $results['status']->code());
        $this->assertSame('retried', $results['wait']->getValue());
        $this->assertSame(1, $attempts);
    }

    public function testRetryFactoryFailureWakesEveryConcurrentObserver(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: ['grpc-retry-pushback-ms' => '0'],
        ));
        $failure = new RuntimeException('attempt factory failed');
        $attempts = 0;
        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: static function () use (&$attempts, $failure): never {
                ++$attempts;
                usleep(1_000);

                throw $failure;
            },
        );

        $results = parallel([
            'status' => static function () use ($call): RuntimeException {
                try {
                    $call->status();
                } catch (RuntimeException $exception) {
                    return $exception;
                }

                throw new RuntimeException('Expected status to observe the factory failure.');
            },
            'wait' => static function () use ($call): RuntimeException {
                try {
                    $call->wait();
                } catch (RuntimeException $exception) {
                    return $exception;
                }

                throw new RuntimeException('Expected wait to observe the factory failure.');
            },
        ]);

        $this->assertSame($failure, $results['status']);
        $this->assertSame($failure, $results['wait']);
        $this->assertSame(1, $attempts);
    }

    public function testDeadlineExpiryDuringBackoffPublishesOneTerminalReplacement(): void
    {
        $now = 1_000_000_000;
        $deadline = Deadline::usingClock(
            1_010_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $attempts = 0;

        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: function (int $previousAttempts, StreamState $state) use (&$attempts, &$now): void {
                ++$attempts;
                $now = 1_010_000_000;
                $this->assertTrue($state->expireIfNeeded());
                usleep(1_000);
            },
        );

        $results = parallel([
            'status' => static fn (): StatusCode => $call->status()->code(),
            'wait' => static function () use ($call): StatusCode {
                try {
                    $call->wait();
                } catch (RpcException $exception) {
                    return $exception->status()->code();
                }

                throw new RuntimeException('Expected wait to observe the expired deadline.');
            },
        ]);

        $this->assertSame(StatusCode::DeadlineExceeded, $results['status']);
        $this->assertSame(StatusCode::DeadlineExceeded, $results['wait']);
        $this->assertSame(1, $attempts);
    }

    public function testCommittedFailureIsNeverRetried(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'x-metadata' => 'committed',
            ],
            '',
            true,
        ));
        $state->handle($this->finalTrailers(StatusCode::Unavailable));
        $attempts = 0;
        $call = $this->call(
            $state,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
        );

        $this->assertSame(StatusCode::Unavailable, $call->status()->code());
        $this->assertSame(0, $attempts);
    }

    public function testMalformedRetryPushbackStopsTheRetry(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle($this->trailersOnly(
            status: StatusCode::Unavailable,
            headers: ['grpc-retry-pushback-ms' => 'invalid'],
        ));
        $attempts = 0;
        $call = $this->call(
            $state,
            $deadline,
            retryPolicy: new RetryPolicy(maxAttempts: 2),
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
        );

        $this->assertSame(StatusCode::Unavailable, $call->status()->code());
        $this->assertSame(0, $attempts);
    }

    public function testValidRetryPushbackResetsAnAdvancedBackoffSequenceOnThePolicyPath(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $policy = new RetryPolicy(
            maxAttempts: 4,
            initialBackoff: 0.001,
            maxBackoff: 0.002,
            backoffMultiplier: 2,
        );
        $backoff = new RetryBackoff($policy, new Randomizer(new Mt19937(1234)));
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(status: StatusCode::Unavailable));
        $checkpoints = [];

        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: function (int $previousAttempts, StreamState $state) use (&$checkpoints, $backoff): void {
                $checkpoints[] = $backoff->checkpoint();

                if ($previousAttempts === 1) {
                    $state->handle($this->trailersOnly(
                        status: StatusCode::Unavailable,
                        headers: ['grpc-retry-pushback-ms' => '0'],
                    ));

                    return;
                }

                if ($previousAttempts === 2) {
                    $state->handle($this->trailersOnly(status: StatusCode::Unavailable));

                    return;
                }

                $this->respondSuccessfully($state, 'reset-ok');
            },
            retryBackoff: $backoff,
        );

        $response = $call->wait();

        $this->assertInstanceOf(StringValue::class, $response);
        $this->assertSame('reset-ok', $response->getValue());
        $this->assertSame([1, 0, 1], $checkpoints);
    }

    public function testTransparentlyRetriesRefusedStreamOnceWithoutPolicyOrBackoff(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->refusedStream());
        $observer = new UnaryCallGrpcOperationObserverStub;
        $recordedAttempts = [];

        $call = $this->call(
            $first,
            $deadline,
            attemptFactory: function (int $previousAttempts, StreamState $second) use (&$recordedAttempts): void {
                $recordedAttempts[] = $previousAttempts;
                $this->respondSuccessfully($second, 'recovered');
            },
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$observer, null]],
            ),
        );

        $response = $call->wait();

        $this->assertInstanceOf(StringValue::class, $response);
        $this->assertSame('recovered', $response->getValue());
        $this->assertSame([0], $recordedAttempts);
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Ok, $observer->results[0]->status?->code());
        $this->assertSame(2, $observer->results[0]->attemptCount);

        $doubleRefused = $this->state($deadline);
        $doubleRefused->handle($this->refusedStream());
        $doubleObserver = new UnaryCallGrpcOperationObserverStub;
        $doubleAttempts = 0;

        $doubleCall = $this->call(
            $doubleRefused,
            $deadline,
            attemptFactory: function (int $previousAttempts, StreamState $next) use (&$doubleAttempts): void {
                ++$doubleAttempts;
                $next->handle($this->refusedStream());
            },
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$doubleObserver, null]],
            ),
        );

        $this->assertSame(StatusCode::Unavailable, $doubleCall->status()->code());
        $this->assertSame(1, $doubleAttempts);
        $this->assertCount(1, $doubleObserver->results);
        $this->assertSame(2, $doubleObserver->results[0]->attemptCount);

        foreach (
            [
                $this->trailersOnly(StatusCode::Unavailable),
                $this->refusedStream(hasHeaders: true),
            ] as $nonTransparentResponse
        ) {
            $state = $this->state($deadline);
            $state->handle($nonTransparentResponse);
            $attempts = 0;

            $nonRetried = $this->call(
                $state,
                $deadline,
                attemptFactory: function () use (&$attempts, $deadline): StreamState {
                    ++$attempts;

                    return $this->state($deadline);
                },
            );

            $this->assertSame(StatusCode::Unavailable, $nonRetried->status()->code());
            $this->assertSame(0, $attempts);
        }
    }

    public function testTransparentAndPolicyRetriesCombineInBothOrderingsWithoutChangingPreviousAttempts(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $policy = new RetryPolicy(
            maxAttempts: 2,
            initialBackoff: 0.001,
            maxBackoff: 0.001,
            retryableStatusCodes: [StatusCode::Unavailable],
        );

        $transparentFirst = $this->state($deadline);
        $transparentFirst->handle($this->refusedStream());
        $backoff = new RetryBackoff($policy, new Randomizer(new Mt19937(1)));
        $observer = new UnaryCallGrpcOperationObserverStub;
        $recordedAttempts = [];
        $backoffAtFirstFactory = null;

        $call = $this->call(
            $transparentFirst,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: function (int $previousAttempts, StreamState $next) use (
                &$recordedAttempts,
                &$backoffAtFirstFactory,
                $backoff,
            ): void {
                $recordedAttempts[] = $previousAttempts;

                if (count($recordedAttempts) === 1) {
                    $backoffAtFirstFactory = $backoff->checkpoint();
                    $next->handle($this->refusedStream());

                    return;
                }

                $this->respondSuccessfully($next, 'after-policy');
            },
            retryBackoff: $backoff,
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$observer, null]],
            ),
        );

        $response = $call->wait();

        $this->assertInstanceOf(StringValue::class, $response);
        $this->assertSame('after-policy', $response->getValue());
        $this->assertSame([0, 1], $recordedAttempts);
        $this->assertSame(0, $backoffAtFirstFactory);
        $this->assertSame(1, $backoff->checkpoint());
        $this->assertCount(1, $observer->results);
        $this->assertSame(3, $observer->results[0]->attemptCount);

        $policyFirst = $this->state($deadline);
        $policyFirst->handle($this->trailersOnly(StatusCode::Unavailable));
        $policyObserver = new UnaryCallGrpcOperationObserverStub;
        $policyAttempts = [];
        $policyBackoff = new RetryBackoff($policy, new Randomizer(new Mt19937(2)));
        $backoffOnTransparent = null;

        $policyFirstCall = $this->call(
            $policyFirst,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: function (int $previousAttempts, StreamState $next) use (
                &$policyAttempts,
                &$backoffOnTransparent,
                $policyBackoff,
            ): void {
                $policyAttempts[] = $previousAttempts;

                if (count($policyAttempts) === 1) {
                    $next->handle($this->refusedStream());

                    return;
                }

                $backoffOnTransparent = $policyBackoff->checkpoint();
                $this->respondSuccessfully($next, 'after-transparent');
            },
            retryBackoff: $policyBackoff,
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$policyObserver, null]],
            ),
        );

        $secondResponse = $policyFirstCall->wait();

        $this->assertInstanceOf(StringValue::class, $secondResponse);
        $this->assertSame('after-transparent', $secondResponse->getValue());
        $this->assertSame([1, 1], $policyAttempts);
        $this->assertSame(1, $backoffOnTransparent);
        $this->assertCount(1, $policyObserver->results);
        $this->assertSame(3, $policyObserver->results[0]->attemptCount);
    }

    public function testExpiredDeadlineBeforeTransparentRetrySkipsFactoryAndReportsDeadlineConsistently(): void
    {
        $now = 1_000_000_000;
        $deadline = Deadline::usingClock(
            1_010_000_000,
            static function () use (&$now): int {
                return $now;
            },
        );
        $first = $this->state($deadline);
        $first->handle($this->refusedStream());
        $observer = new UnaryCallGrpcOperationObserverStub;
        $attempts = 0;

        $call = $this->call(
            $first,
            $deadline,
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$observer, null]],
            ),
        );

        $now = 1_010_000_000;

        try {
            $call->wait();
            $this->fail('Expected the expired deadline to fail before retrying.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::DeadlineExceeded, $exception->status()->code());
        }

        $this->assertSame(StatusCode::DeadlineExceeded, $call->status()->code());
        $this->assertSame(0, $attempts);
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::DeadlineExceeded, $observer->results[0]->status?->code());
        $this->assertSame(1, $observer->results[0]->attemptCount);
    }

    public function testLogicalCancellationAfterRefusedStreamSkipsTransparentRetry(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->refusedStream());
        $observer = new UnaryCallGrpcOperationObserverStub;
        $attempts = 0;

        $call = $this->call(
            $first,
            $deadline,
            attemptFactory: static function () use (&$attempts): void {
                ++$attempts;
            },
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$observer, null]],
            ),
        );

        $call->cancel();

        $this->assertSame(StatusCode::Cancelled, $call->status()->code());
        $this->assertSame(0, $attempts);
        $this->assertCount(1, $observer->results);
        $this->assertSame(StatusCode::Cancelled, $observer->results[0]->status?->code());
        $this->assertSame(1, $observer->results[0]->attemptCount);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledTransparentRetryCanBeResumedByAnotherWaiter(bool $cleanupThrows): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->refusedStream());
        $blocker = new Channel(1);
        $cleanupException = new RuntimeException('Transparent retry cleanup failed.');
        $recordedAttempts = [];
        $cancellation = null;

        $call = $this->call(
            $first,
            $deadline,
            attemptFactory: function (int $previousAttempts, StreamState $second) use (
                &$recordedAttempts,
                &$cancellation,
                $blocker,
                $cleanupThrows,
                $cleanupException,
            ): void {
                $recordedAttempts[] = $previousAttempts;

                if (count($recordedAttempts) === 1) {
                    try {
                        $blocker->pop();
                    } catch (CanceledException $exception) {
                        $cancellation = $exception;

                        throw $exception;
                    } finally {
                        if ($cleanupThrows) {
                            usleep(1_000);

                            throw $cleanupException;
                        }
                    }
                }

                $this->respondSuccessfully($second, 'resumed');
            },
        );

        $failure = null;
        $waiter = EngineCoroutine::create(static function () use ($call, &$failure): void {
            try {
                $call->wait();
            } catch (Throwable $throwable) {
                $failure = $throwable;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId(), throwException: true));
            EngineCoroutine::join([$waiter->getId()]);
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $this->assertSame($cleanupThrows ? $cleanupException : $cancellation, $failure);
        } finally {
            $blocker->close();

            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }

        $response = $call->wait();

        $this->assertInstanceOf(StringValue::class, $response);
        $this->assertSame('resumed', $response->getValue());
        $this->assertSame([0, 0], $recordedAttempts);
    }

    #[TestWith([false], 'transparent retry')]
    #[TestWith([true], 'policy retry')]
    public function testWaiterCancellationAfterStartedRetryPublishesTransportFailureWithoutReplaying(bool $usePolicy): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($usePolicy
            ? $this->trailersOnly(StatusCode::Unavailable, ['grpc-retry-pushback-ms' => '0'])
            : $this->refusedStream());
        $policy = $usePolicy ? new RetryPolicy(maxAttempts: 3) : null;
        $observer = new UnaryCallGrpcOperationObserverStub;
        $attempts = 0;
        $ownerCancellation = new CanceledException('Send canceled.');
        $transportFailure = new ConnectionException('example.test:8443', 'Send terminated after cancellation.');

        $call = $this->call(
            $first,
            $deadline,
            retryPolicy: $policy,
            attemptFactory: static function (int $previousAttempts, StreamState $state) use (
                &$attempts,
                $ownerCancellation,
                $transportFailure,
            ): never {
                ++$attempts;
                $state->fail($transportFailure);

                throw $ownerCancellation;
            },
            operationHandle: new GrpcOperationHandle(
                new UnaryCallGrpcOperationStub,
                [[$observer, null]],
            ),
        );

        try {
            $call->wait();
            $this->fail('Expected the canceled waiter to receive CanceledException.');
        } catch (CanceledException $exception) {
            $this->assertSame($ownerCancellation, $exception);
        }

        try {
            $call->wait();
            $this->fail('Expected the next waiter to observe the failed replacement attempt.');
        } catch (ConnectionException $exception) {
            $this->assertSame($transportFailure, $exception);
        }

        $this->assertSame(1, $attempts);
        $this->assertCount(1, $observer->results);
        $this->assertSame($transportFailure, $observer->results[0]->exception);
        $this->assertSame(2, $observer->results[0]->attemptCount);
    }

    public function testReleasesCapturedAttemptFactoryEagerlyWhenReplayIsRuledOut(): void
    {
        $deadline = Deadline::fromTimeout(null);

        $headersState = $this->state($deadline);
        [$headersCall, $headersReference] = $this->trackedReplayCall($headersState, $deadline);
        $this->assertNotNull($headersReference->get());
        $headersState->handle(new Response(1, 200, ['content-type' => 'application/grpc+proto'], '', true));
        $this->assertNull($headersReference->get());
        $headersCall->cancel();

        $nonRetryableState = $this->state($deadline);
        [$nonRetryableCall, $nonRetryableReference] = $this->trackedReplayCall(
            $nonRetryableState,
            $deadline,
            new RetryPolicy(maxAttempts: 2, retryableStatusCodes: [StatusCode::Unavailable]),
        );
        $nonRetryableState->handle($this->trailersOnly(StatusCode::InvalidArgument));
        $this->assertNull($nonRetryableReference->get());
        $this->assertSame(StatusCode::InvalidArgument, $nonRetryableCall->status()->code());

        $pushbackState = $this->state($deadline);
        [$pushbackCall, $pushbackReference] = $this->trackedReplayCall(
            $pushbackState,
            $deadline,
            new RetryPolicy(maxAttempts: 2, retryableStatusCodes: [StatusCode::Unavailable]),
        );
        $pushbackState->handle($this->trailersOnly(
            StatusCode::Unavailable,
            ['grpc-retry-pushback-ms' => '-1'],
        ));
        $this->assertNull($pushbackReference->get());
        $pushbackCall->cancel();
        $this->assertSame(StatusCode::Unavailable, $pushbackCall->status()->code());

        $finalAttemptFirst = $this->state($deadline);
        $finalAttemptSecond = null;
        [$finalAttemptCall, $finalAttemptReference] = $this->trackedReplayCall(
            $finalAttemptFirst,
            $deadline,
            onAttempt: static function (StreamState $state) use (&$finalAttemptSecond): void {
                $finalAttemptSecond = $state;
            },
        );
        $finalAttemptFirst->handle($this->refusedStream());
        $this->assertNotNull($finalAttemptReference->get());
        $results = parallel([
            'wait' => static fn (): Message => $finalAttemptCall->wait(),
            'verify' => function () use (&$finalAttemptSecond, $finalAttemptReference): bool {
                usleep(2_000);
                $released = $finalAttemptReference->get() === null;
                $this->assertInstanceOf(StreamState::class, $finalAttemptSecond);
                $this->respondSuccessfully($finalAttemptSecond, 'done');

                return $released;
            },
        ]);
        $this->assertTrue($results['verify']);
        $this->assertInstanceOf(StringValue::class, $results['wait']);
        $this->assertSame('done', $results['wait']->getValue());

        $canceledState = $this->state($deadline);
        [$canceledCall, $canceledReference] = $this->trackedReplayCall($canceledState, $deadline);
        $canceledState->handle($this->refusedStream());
        $this->assertNotNull($canceledReference->get());
        $canceledCall->cancel();
        $this->assertNull($canceledReference->get());

        $droppedState = $this->state($deadline);
        [$droppedCall, $droppedReference] = $this->trackedReplayCall($droppedState, $deadline);
        $droppedCallReference = WeakReference::create($droppedCall);
        unset($droppedCall);
        $this->assertNull($droppedCallReference->get());
        $this->assertNull($droppedReference->get());
    }

    public function testDeserializerFailureBecomesTheCallProtocolFailure(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respondSuccessfully($state, 'hello');
        $failure = new RuntimeException('decoder failed');
        $call = $this->call(
            $state,
            $deadline,
            static function () use ($failure): Message {
                throw $failure;
            },
        );

        try {
            $call->wait();
            $this->fail('Expected the response deserializer to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }

        $this->expectException(ProtocolException::class);
        $call->status();
    }

    /**
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param null|Closure(int, StreamState): void $attemptFactory
     */
    private function call(
        StreamState $state,
        Deadline $deadline,
        array|callable $deserialize = [StringValue::class, 'decode'],
        ?RetryPolicy $retryPolicy = null,
        ?Closure $attemptFactory = null,
        ?RetryBackoff $retryBackoff = null,
        ?GrpcOperationHandle $operationHandle = null,
    ): UnaryCall {
        return new UnaryCall(
            $state,
            '/testing.Service/Unary',
            'example.test:8443',
            $deserialize,
            $deadline,
            $retryPolicy,
            $attemptFactory,
            $retryBackoff,
            operationHandle: $operationHandle,
        );
    }

    private function state(Deadline $deadline): StreamState
    {
        return new StreamState($deadline, 1024, 8192, 128, 4096);
    }

    private function respondSuccessfully(StreamState $state, string $value): void
    {
        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'x-metadata' => 'initial',
            ],
            (new FrameEncoder(1024))->encode($this->serialized($value)),
            true,
        ));
        $state->handle($this->finalTrailers(
            StatusCode::Ok,
            ['x-trailer' => 'trailing'],
        ));
    }

    /**
     * @param array<string, string> $headers
     */
    private function trailersOnly(
        StatusCode $status,
        array $headers = [],
    ): Response {
        return new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => (string) $status->value,
                ...$headers,
            ],
            '',
            false,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function finalTrailers(
        StatusCode $status,
        array $headers = [],
    ): Response {
        return new Response(
            1,
            0,
            [
                'grpc-status' => (string) $status->value,
                ...$headers,
            ],
            '',
            false,
        );
    }

    private function refusedStream(bool $hasHeaders = false): Response
    {
        return new Response(
            1,
            -3,
            [],
            null,
            false,
            SWOOLE_HTTP2_ERROR_REFUSED_STREAM,
            hasHeaders: $hasHeaders,
        );
    }

    /**
     * @param null|Closure(StreamState): void $onAttempt
     * @return array{UnaryCall, WeakReference<stdClass>}
     */
    private function trackedReplayCall(
        StreamState $state,
        Deadline $deadline,
        ?RetryPolicy $retryPolicy = null,
        ?Closure $onAttempt = null,
    ): array {
        $retained = new stdClass;
        $reference = WeakReference::create($retained);
        $call = $this->call(
            $state,
            $deadline,
            retryPolicy: $retryPolicy,
            attemptFactory: static function (int $previousAttempts, StreamState $nextState) use ($retained, $onAttempt): void {
                $retained->used = true;

                if ($onAttempt !== null) {
                    $onAttempt($nextState);
                }
            },
        );

        return [$call, $reference];
    }

    private function serialized(string $value): string
    {
        return (new StringValue)->setValue($value)->serializeToString();
    }

    private function assertCancellationReturnsPromptly(UnaryCall $call): void
    {
        $completed = new Channel(1);
        $failure = null;
        $coroutine = EngineCoroutine::create(static function () use ($call, $completed, &$failure): void {
            try {
                $call->cancel();
            } catch (Throwable $throwable) {
                $failure = $throwable;
            } finally {
                $completed->push(true);
            }
        });

        try {
            $this->assertTrue($completed->pop(1));
            $this->assertNull($failure);
        } finally {
            if (EngineCoroutine::exists($coroutine->getId())) {
                EngineCoroutine::cancelById($coroutine->getId(), throwException: true);
            }
        }
    }
}

class UnaryCallGrpcOperationStub implements GrpcOperation
{
    public function serviceMethod(): ?ServiceMethod
    {
        return null;
    }
}

class UnaryCallGrpcOperationObserverStub implements GrpcOperationObserver
{
    /** @var list<GrpcOperationResult> */
    public array $results = [];

    public ?Throwable $failure = null;

    public function starting(GrpcOperation $operation): null
    {
        return null;
    }

    public function finished(
        GrpcOperation $operation,
        mixed $token,
        GrpcOperationResult $result,
    ): void {
        $this->results[] = $result;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
