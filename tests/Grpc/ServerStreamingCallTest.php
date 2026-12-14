<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Closure;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\RetryPolicy;
use Hypervel\Grpc\Client\ServerStreamingCall;
use Hypervel\Grpc\Client\StreamState;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tests\TestCase;
use LogicException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use WeakReference;

use function Hypervel\Coroutine\parallel;
use function iterator_to_array;
use function usleep;

class ServerStreamingCallTest extends TestCase
{
    public function testReadReturnsMessagesInOrderAndNullAfterCleanCompletion(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respond($state, ['first', 'second']);
        $call = $this->call($state, $deadline);

        $this->assertSame('first', $call->read()?->getValue());
        $this->assertSame('second', $call->read()?->getValue());
        $this->assertNull($call->read());
        $this->assertNull($call->read());
    }

    public function testCanceledDeserializationLeavesAnEmptyPayloadForTheNextReader(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respond($state, ['']);
        $cancellation = new CanceledException;
        $deserializations = 0;
        $call = $this->call(
            $state,
            $deadline,
            deserialize: static function (string $payload) use (&$deserializations, $cancellation): Message {
                ++$deserializations;

                if ($deserializations === 1) {
                    throw $cancellation;
                }

                $message = new StringValue;
                $message->mergeFromString($payload);

                return $message;
            },
        );

        try {
            $call->read();
            $this->fail('Expected cancellation to propagate.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame('', $call->read()?->getValue());
        $this->assertNull($call->read());
        $this->assertSame(2, $deserializations);
    }

    public function testResponsesYieldsEveryMessageAndOwnsTheReaderUntilCompletion(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respond($state, ['first', 'second']);
        $call = $this->call($state, $deadline);
        $responses = $call->responses();
        $responses->rewind();

        $this->assertSame('first', $responses->current()->getValue());

        try {
            $call->read();
            $this->fail('Expected the active response iterator to own the reader.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('one active reader', $exception->getMessage());
        }

        $responses->next();
        $this->assertSame('second', $responses->current()->getValue());
        $responses->next();
        $this->assertFalse($responses->valid());
        $this->assertNull($call->read());
    }

    public function testEmptyResponseStreamEndsCleanly(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $state->handle($this->trailersOnly(StatusCode::Ok));
        $call = $this->call($state, $deadline);

        $this->assertNull($call->read());
        $this->assertSame([], iterator_to_array($call->responses()));
    }

    public function testReadThrowsTheFinalNonOkStatusAfterDeliveredMessages(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $this->respond($state, ['partial'], StatusCode::DataLoss);
        $call = $this->call($state, $deadline);

        $this->assertSame('partial', $call->read()?->getValue());

        try {
            $call->read();
            $this->fail('Expected the final stream status to be thrown.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::DataLoss, $exception->status()->code());
        }
    }

    public function testTrailersOnlyFailureRetriesBeforeCommitment(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle($this->trailersOnly(
            StatusCode::Unavailable,
            ['grpc-retry-pushback-ms' => '0'],
        ));
        $attempts = 0;
        $call = $this->call(
            $first,
            $deadline,
            new RetryPolicy(maxAttempts: 2),
            function (int $previousAttempts, StreamState $state) use (&$attempts): void {
                ++$attempts;
                $this->respond($state, ['retried']);
            },
        );

        $this->assertSame('retried', $call->read()?->getValue());
        $this->assertNull($call->read());
        $this->assertSame(1, $attempts);
    }

    public function testTransparentlyRetriesRefusedStreamOnceWithoutPolicy(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $first = $this->state($deadline);
        $first->handle(new Response(
            1,
            -3,
            [],
            null,
            false,
            SWOOLE_HTTP2_ERROR_REFUSED_STREAM,
            hasHeaders: false,
        ));
        $recordedAttempts = [];
        $call = $this->call(
            $first,
            $deadline,
            attemptFactory: function (int $previousAttempts, StreamState $second) use (&$recordedAttempts): void {
                $recordedAttempts[] = $previousAttempts;
                $this->respond($second, ['first', 'second']);
            },
        );

        $values = [];
        foreach ($call->responses() as $message) {
            $values[] = $message->getValue();
        }

        $this->assertSame(['first', 'second'], $values);
        $this->assertSame([0], $recordedAttempts);
    }

    public function testIdleServerStreamReleasesCapturedAttemptFactoryAfterInitialHeaders(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $retained = new stdClass;
        $reference = WeakReference::create($retained);
        $call = $this->call(
            $state,
            $deadline,
            new RetryPolicy(maxAttempts: 3),
            static function () use ($retained): void {
                $retained->used = true;
            },
        );
        unset($retained);

        $this->assertNotNull($reference->get());

        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            '',
            true,
        ));

        $this->assertNull($reference->get());

        $state->handle($this->finalTrailers(StatusCode::Ok));
        $this->assertNull($call->read());
    }

    public function testInitialMetadataCommitsTheCallBeforeANonOkEnd(): void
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
            new RetryPolicy(maxAttempts: 2),
            static function () use (&$attempts): void {
                ++$attempts;
            },
        );

        $this->assertSame('committed', $call->metadata()->first('x-metadata'));

        try {
            $call->read();
            $this->fail('Expected the committed error to be thrown without retry.');
        } catch (RpcException $exception) {
            $this->assertSame(StatusCode::Unavailable, $exception->status()->code());
        }

        $this->assertSame(0, $attempts);
    }

    public function testSecondConcurrentReaderFailsWithoutBlockingTheFirst(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $call = $this->call($state, $deadline);

        $results = parallel([
            'first' => static fn (): ?Message => $call->read(),
            'second' => static function () use ($call): LogicException {
                usleep(1_000);

                try {
                    $call->read();
                } catch (LogicException $exception) {
                    return $exception;
                }

                throw new LogicException('Expected the concurrent reader to fail.');
            },
            'response' => function () use ($state): null {
                usleep(2_000);
                $this->respond($state, ['first']);

                return null;
            },
        ]);

        $this->assertSame('first', $results['first']?->getValue());
        $this->assertStringContainsString('one active reader', $results['second']->getMessage());
    }

    public function testMetadataObserverCanWaitAlongsideTheReader(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = $this->state($deadline);
        $call = $this->call($state, $deadline);

        $results = parallel([
            'message' => static fn (): ?Message => $call->read(),
            'metadata' => static fn () => $call->metadata(),
            'response' => function () use ($state): null {
                usleep(1_000);
                $this->respond($state, ['message']);

                return null;
            },
        ]);

        $this->assertSame('message', $results['message']?->getValue());
        $this->assertSame('initial', $results['metadata']->first('x-metadata'));
    }

    public function testSlowConsumerLimitBecomesResourceExhausted(): void
    {
        $deadline = Deadline::fromTimeout(null);
        $state = new StreamState($deadline, 1024, 8192, 1, 4096);
        $this->respond($state, ['first', 'second']);
        $call = $this->call($state, $deadline);

        $this->expectException(RpcException::class);
        $this->expectExceptionCode(StatusCode::ResourceExhausted->value);

        $call->read();
    }

    /**
     * @param null|Closure(int, StreamState): void $attemptFactory
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     */
    private function call(
        StreamState $state,
        Deadline $deadline,
        ?RetryPolicy $retryPolicy = null,
        ?Closure $attemptFactory = null,
        array|callable $deserialize = [StringValue::class, 'decode'],
    ): ServerStreamingCall {
        return new ServerStreamingCall(
            $state,
            '/testing.Service/ServerStream',
            'example.test:8443',
            $deserialize,
            $deadline,
            $retryPolicy,
            $attemptFactory,
        );
    }

    private function state(Deadline $deadline): StreamState
    {
        return new StreamState($deadline, 1024, 8192, 128, 4096);
    }

    /**
     * @param list<string> $messages
     */
    private function respond(
        StreamState $state,
        array $messages,
        StatusCode $status = StatusCode::Ok,
    ): void {
        $encoder = new FrameEncoder(1024);
        $body = '';

        foreach ($messages as $message) {
            $body .= $encoder->encode(
                (new StringValue)->setValue($message)->serializeToString(),
            );
        }

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'x-metadata' => 'initial',
            ],
            $body,
            true,
        ));

        if ($state->isComplete()) {
            return;
        }

        $state->handle($this->finalTrailers($status));
    }

    /**
     * @param array<string, string> $headers
     */
    private function trailersOnly(StatusCode $status, array $headers = []): Response
    {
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

    private function finalTrailers(StatusCode $status): Response
    {
        return new Response(
            1,
            0,
            ['grpc-status' => (string) $status->value],
            '',
            false,
        );
    }
}
