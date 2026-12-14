<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc;

use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Http\V2\Response;
use Hypervel\Grpc\Client\StreamState;
use Hypervel\Grpc\Compression;
use Hypervel\Grpc\Exceptions\ConnectionException;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Protocol\FrameEncoder;
use Hypervel\Grpc\Status;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakReference;

use function Hypervel\Coroutine\parallel;
use function pack;
use function str_repeat;
use function substr;
use function usleep;

class StreamStateTest extends TestCase
{
    public function testProcessesInitialMetadataFramesAndFinalTrailersAcrossEvents(): void
    {
        $state = $this->state();
        $frame = (new FrameEncoder(1024))->encode('hello');

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'x-initial' => 'one',
            ],
            substr($frame, 0, 3),
            true,
        ));
        $state->handle(new Response(1, 0, [], substr($frame, 3), true));
        $state->handle(new Response(
            1,
            0,
            [
                'grpc-status' => '0',
                'x-trailing' => 'two',
            ],
            '',
            false,
        ));

        $this->assertSame(['x-initial' => ['one']], $state->metadata()->all());
        $this->assertSame('hello', $state->nextMessage());
        $this->assertNull($state->nextMessage());
        $this->assertSame(StatusCode::Ok, $state->status()->code());
        $this->assertSame(['x-trailing' => ['two']], $state->trailers()->all());
        $this->assertTrue($state->committed());
        $this->assertFalse($state->trailersOnly());
    }

    #[TestWith([SWOOLE_HTTP2_ERROR_REFUSED_STREAM, false, StatusCode::Unavailable])]
    #[TestWith([SWOOLE_HTTP2_ERROR_CANCEL, false, StatusCode::Cancelled])]
    #[TestWith([SWOOLE_HTTP2_ERROR_CANCEL, true, StatusCode::DeadlineExceeded])]
    public function testRemoteResetEndsTheStream(int $resetCode, bool $expired, StatusCode $status): void
    {
        $state = $this->state($expired ? Deadline::fromPeerTimeout(0) : null);

        $state->handle(new Response(1, -3, [], null, false, $resetCode));

        $this->assertSame($status, $state->status()->code());
        $this->assertSame([], $state->metadata()->all());
    }

    public function testTracksRefusedStreamBeforeHeadersOnlyWhenNoHeadersArrived(): void
    {
        $beforeHeaders = $this->state();
        $beforeHeaders->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));

        $this->assertSame(StatusCode::Unavailable, $beforeHeaders->status()->code());
        $this->assertTrue($beforeHeaders->refusedBeforeHeaders());
        $this->assertTrue($beforeHeaders->trailersOnly());
        $this->assertFalse($beforeHeaders->committed());

        $beforeHeaders->discardAndFail(new ConnectionException('example.test:443', 'stream mismatch'));
        $this->assertFalse($beforeHeaders->refusedBeforeHeaders());

        $statusOnlyHeaders = $this->state();
        $statusOnlyHeaders->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: true));

        $this->assertSame(StatusCode::Unavailable, $statusOnlyHeaders->status()->code());
        $this->assertFalse($statusOnlyHeaders->refusedBeforeHeaders());
        $this->assertFalse($statusOnlyHeaders->trailersOnly());
        $this->assertTrue($statusOnlyHeaders->committed());

        $afterHeaders = $this->state();
        $afterHeaders->handle(new Response(1, 200, ['content-type' => 'application/grpc+proto'], '', true));
        $afterHeaders->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_REFUSED_STREAM, hasHeaders: false));

        $this->assertSame(StatusCode::Unavailable, $afterHeaders->status()->code());
        $this->assertFalse($afterHeaders->refusedBeforeHeaders());
        $this->assertTrue($afterHeaders->committed());

        $otherReset = $this->state();
        $otherReset->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_ENHANCE_YOUR_CALM, hasHeaders: false));

        $this->assertSame(StatusCode::ResourceExhausted, $otherReset->status()->code());
        $this->assertFalse($otherReset->refusedBeforeHeaders());
        $this->assertTrue($otherReset->trailersOnly());
    }

    public function testResetDiscardsAnIncompleteFrame(): void
    {
        $state = $this->state();
        $state->handle(new Response(1, 200, ['content-type' => 'application/grpc'], "\x00", true));
        $state->handle(new Response(1, -3, [], null, false, SWOOLE_HTTP2_ERROR_INTERNAL_ERROR));

        $this->assertSame(StatusCode::Internal, $state->status()->code());
        $this->assertNull($state->nextMessage());
    }

    public function testClassifiesFinalFirstEventAsTrailersOnly(): void
    {
        $state = $this->state();

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '14',
                'grpc-message' => 'Unavailable',
                'grpc-retry-pushback-ms' => '250',
                'x-trailing' => 'value',
            ],
            '',
            false,
        ));

        $this->assertTrue($state->metadata()->isEmpty());
        $this->assertSame(['x-trailing' => ['value']], $state->trailers()->all());
        $this->assertSame(StatusCode::Unavailable, $state->status()->code());
        $this->assertTrue($state->trailersOnly());
        $this->assertFalse($state->committed());
        $this->assertTrue($state->hasRetryPushback());
        $this->assertSame('250', $state->retryPushback());
    }

    public function testReleasesTheAbandonmentCallbackAfterGrpcCompletionWithoutInvokingIt(): void
    {
        $state = $this->state();
        $invocations = 0;
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '0',
            ],
            '',
            false,
        ));

        $this->assertSame(StatusCode::Ok, $state->status()->code());
        $this->assertSame(0, $invocations);
        $this->assertNull($callbackOwner->get());
    }

    public function testReleasesTheAbandonmentCallbackAfterNonGrpcCompletionWithoutInvokingIt(): void
    {
        $state = $this->state();
        $invocations = 0;
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);

        $state->handle(new Response(
            1,
            503,
            ['content-type' => 'text/plain'],
            'unavailable',
            false,
        ));

        $this->assertSame(StatusCode::Unavailable, $state->status()->code());
        $this->assertSame(0, $invocations);
        $this->assertNull($callbackOwner->get());
    }

    public function testRejectsMessageDataInATrailersOnlyResponse(): void
    {
        $state = $this->state();

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIs('A trailers-only gRPC response cannot contain message data.');

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '0',
            ],
            (new FrameEncoder(1024))->encode('unexpected'),
            false,
        ));
    }

    public function testDecodesNegotiatedGzipAndRejectsUnknownEncoding(): void
    {
        $state = $this->state();
        $frame = (new FrameEncoder(1024))->encode('compressed', Compression::Gzip);

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-encoding' => 'gzip',
            ],
            $frame,
            true,
        ));
        $state->handle(new Response(1, 0, ['grpc-status' => '0'], '', false));

        $this->assertSame('compressed', $state->nextMessage());

        $unknown = $this->state();

        try {
            $unknown->handle(new Response(
                1,
                200,
                [
                    'content-type' => 'application/grpc+proto',
                    'grpc-encoding' => 'snappy',
                ],
                '',
                true,
            ));
            $this->fail('Expected the unknown response encoding to be rejected.');
        } catch (ProtocolException $exception) {
            $this->assertSame(
                'The peer returned unsupported gRPC response encoding [snappy].',
                $exception->getMessage(),
            );
        }
    }

    public function testNonGrpcResponsesDiscardBoundedBodiesAndUseHttpFallback(): void
    {
        $state = $this->state();

        $state->handle(new Response(
            1,
            503,
            [
                'content-type' => 'text/html',
                'grpc-status' => '0',
            ],
            'proxy ',
            true,
        ));
        $state->handle(new Response(1, 0, ['grpc-status' => '0'], 'error', false));

        $this->assertTrue($state->metadata()->isEmpty());
        $this->assertTrue($state->trailers()->isEmpty());
        $this->assertSame(StatusCode::Unavailable, $state->status()->code());
        $this->assertTrue($state->committed());
        $this->assertNull($state->nextMessage());
    }

    public function testRejectsAnOversizedNonGrpcBody(): void
    {
        $state = $this->state(maxReceiveMessageSize: 4);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIs(
            'The non-gRPC response body exceeds the configured receive limit.',
        );

        $state->handle(new Response(
            1,
            502,
            ['content-type' => 'text/plain'],
            '12345',
            false,
        ));
    }

    public function testRejectsRecognizedUnsupportedGrpcRepresentationsBeforeFraming(): void
    {
        foreach (['application/grpc+json', 'application/grpc+custom'] as $contentType) {
            $state = $this->state();

            try {
                $state->handle(new Response(
                    1,
                    200,
                    ['content-type' => $contentType],
                    'not a frame',
                    false,
                ));
                $this->fail('Expected the unsupported gRPC representation to be rejected.');
            } catch (ProtocolException $exception) {
                $this->assertSame(
                    'The peer returned an unsupported gRPC representation.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testExplicitGrpcStatusOverridesANon200HttpStatus(): void
    {
        $state = $this->state();

        $state->handle(new Response(
            1,
            503,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '0',
            ],
            '',
            false,
        ));

        $this->assertSame(StatusCode::Ok, $state->status()->code());
    }

    public function testReturnsTheFinalStatusAndFailureWithoutWaiting(): void
    {
        $state = $this->state();

        $this->assertNull($state->finalStatus());
        $this->assertNull($state->finalFailure());

        $state->failWithStatus(new Status(StatusCode::Cancelled, 'cancelled'));

        $this->assertSame(StatusCode::Cancelled, $state->finalStatus()?->code());
        $this->assertNull($state->finalFailure());

        $state = $this->state();
        $failure = new ConnectionException('example.test:443', 'connection lost');
        $state->fail($failure);

        $this->assertNull($state->finalStatus());
        $this->assertSame($failure, $state->finalFailure());
    }

    public function testEnforcesTheMetadataLimitSeparatelyForCoalescedHeaderBlocks(): void
    {
        $trailers = ['grpc-status' => '14', 'x-final' => str_repeat('a', 40)];
        $response = new Response(1, 200, ['content-type' => 'application/grpc'] + $trailers, '', false, trailers: $trailers);
        $state = $this->state(maxMetadataSize: 128);
        $state->handle($response);
        $this->assertSame(StatusCode::Unavailable, $state->status()->code());

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIs('The peer response metadata exceeds the configured limit.');
        $this->state(maxMetadataSize: 110)->handle($response);
    }

    #[TestWith([null])]
    #[TestWith([SWOOLE_HTTP2_ERROR_CANCEL])]
    public function testRejectsAnOversizedObservableHeaderBlock(?int $resetCode): void
    {
        $state = $this->state(maxMetadataSize: 128);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageIs('The peer response metadata exceeds the configured limit.');

        $state->handle(new Response(
            1,
            $resetCode === null ? 200 : -3,
            [
                'content-type' => 'application/grpc+proto',
                'x-large' => str_repeat('a', 128),
            ],
            '',
            $resetCode === null,
            $resetCode,
        ));
    }

    public function testMessageAndByteCapsAbandonOnlyTheSlowCallAndReleaseBuffers(): void
    {
        $abandoned = 0;
        $state = $this->state(maxBufferedMessages: 1, maxBufferedBytes: 16);
        $state->onAbandon(function () use (&$abandoned): void {
            ++$abandoned;
        });
        $body = (new FrameEncoder(1024))->encode('first')
            . (new FrameEncoder(1024))->encode('second');

        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $body,
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $state->status()->code());
        $this->assertTrue($state->isAbandoned());
        $this->assertSame(1, $abandoned);
        $this->assertSame(0, $state->bufferedMessageCount());
        $this->assertSame(0, $state->bufferedBytes());
    }

    public function testFinalEventDecodeFailureCompletesWithoutAbandoningTheStream(): void
    {
        $invocations = 0;
        $state = $this->state(maxBufferedMessages: 1, maxBufferedBytes: 16);
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);
        $body = (new FrameEncoder(1024))->encode('first')
            . (new FrameEncoder(1024))->encode('second');

        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            $body,
            false,
            trailers: ['grpc-status' => '0'],
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $state->status()->code());
        $this->assertFalse($state->isAbandoned());
        $this->assertSame(0, $invocations);
        $this->assertNull($callbackOwner->get());
    }

    public function testBufferExhaustionStopsBeforeDecodingLaterFrames(): void
    {
        $abandoned = 0;
        $state = $this->state(maxBufferedBytes: 8);
        $state->onAbandon(function () use (&$abandoned): void {
            ++$abandoned;
        });
        $encoder = new FrameEncoder(1024);
        // The third frame is invalid and would fail if decoding continued past exhaustion.
        $body = $encoder->encode('first')
            . $encoder->encode('second')
            . pack('CN', 1, 3) . 'bad';

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-encoding' => 'gzip',
            ],
            $body,
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $state->status()->code());
        $this->assertTrue($state->isAbandoned());
        $this->assertSame(1, $abandoned);
        $this->assertSame(0, $state->bufferedMessageCount());
        $this->assertSame(0, $state->bufferedBytes());
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('oversizedGrpcFrames')]
    public function testReceiveLimitBecomesLocalResourceExhaustedWithoutEscaping(
        array $headers,
        string $body,
        string $message,
    ): void {
        $abandoned = 0;
        $state = $this->state(maxReceiveMessageSize: 64);
        $state->onAbandon(function () use (&$abandoned): void {
            ++$abandoned;
        });

        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto', ...$headers],
            $body,
            true,
        ));

        $this->assertSame(StatusCode::ResourceExhausted, $state->status()->code());
        $this->assertSame($message, $state->status()->message());
        $this->assertTrue($state->isAbandoned());
        $this->assertSame(1, $abandoned);
        $this->assertSame(0, $state->bufferedMessageCount());
        $this->assertSame(0, $state->bufferedBytes());
    }

    /**
     * Return frames that exceed the receive limit before and after decompression.
     *
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function oversizedGrpcFrames(): iterable
    {
        yield 'declared wire payload' => [
            [],
            pack('CN', 0, 65),
            'The inbound gRPC message exceeds the configured limit.',
        ];
        yield 'decompressed payload' => [
            ['grpc-encoding' => 'gzip'],
            (new FrameEncoder(1024))->encode(str_repeat('x', 1_000), Compression::Gzip),
            'The decompressed gRPC message exceeds the configured limit.',
        ];
    }

    public function testConsumingAMessageDecrementsBufferedBytes(): void
    {
        $state = $this->state();

        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            (new FrameEncoder(1024))->encode('hello'),
            true,
        ));

        $this->assertSame(5, $state->bufferedBytes());
        $this->assertSame('hello', $state->nextMessage());
        $this->assertSame(0, $state->bufferedBytes());
    }

    public function testConcurrentMetadataAndStatusObserversWakeWithoutBlockingTheReceiver(): void
    {
        $state = $this->state();

        $results = parallel([
            'metadata' => static fn () => $state->metadata()->first('x-initial'),
            'status' => static fn () => $state->status()->code(),
            'receiver' => static function () use ($state): bool {
                usleep(5_000);
                $state->handle(new Response(
                    1,
                    200,
                    [
                        'content-type' => 'application/grpc+proto',
                        'x-initial' => 'value',
                    ],
                    '',
                    true,
                ));
                usleep(5_000);
                $state->handle(new Response(1, 0, ['grpc-status' => '0'], '', false));

                return true;
            },
        ]);

        $this->assertSame('value', $results['metadata']);
        $this->assertSame(StatusCode::Ok, $results['status']);
        $this->assertTrue($results['receiver']);
    }

    public function testNonThrowingCancellationStopsOnlyTheCurrentWaiter(): void
    {
        $state = $this->state();
        $cancellation = null;
        $waiter = EngineCoroutine::create(function () use ($state, &$cancellation): void {
            try {
                $state->metadata();
            } catch (CanceledException $exception) {
                $cancellation = $exception;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($waiter->getId()));
            $this->assertInstanceOf(CanceledException::class, $cancellation);
            $this->assertSame('Waiting for a gRPC response was canceled.', $cancellation->getMessage());
            $this->assertFalse($state->isComplete());
        } finally {
            if (EngineCoroutine::exists($waiter->getId())) {
                EngineCoroutine::cancelById($waiter->getId(), throwException: true);
            }
        }

        $state->handle(new Response(
            1,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'grpc-status' => '0',
            ],
            '',
            false,
        ));

        $this->assertTrue($state->metadata()->isEmpty());
    }

    public function testTransportFailureWakesWaitersAndPreservesAlreadyBufferedMessages(): void
    {
        $state = $this->state();
        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            (new FrameEncoder(1024))->encode('received'),
            true,
        ));
        $failure = new ConnectionException('example.test:443', 'connection lost', 104);

        $results = parallel([
            'status' => static function () use ($state): Throwable {
                try {
                    $state->status();

                    throw new RuntimeException('Expected the status observer to fail.');
                } catch (ConnectionException $exception) {
                    return $exception;
                }
            },
            'receiver' => static function () use ($state, $failure): bool {
                usleep(5_000);
                $state->fail($failure);

                return true;
            },
        ]);

        $this->assertSame($failure, $results['status']);
        $this->assertNull($state->finalStatus());
        $this->assertSame('received', $state->nextMessage());

        try {
            $state->nextMessage();
            $this->fail('Expected the transport failure after buffered messages were consumed.');
        } catch (ConnectionException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testReleasesTheAbandonmentCallbackAfterANonAbandoningFailure(): void
    {
        $state = $this->state();
        $invocations = 0;
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);

        $this->assertNotNull($callbackOwner->get());

        $state->fail(new ConnectionException('example.test:443', 'connection lost'));

        $this->assertSame(0, $invocations);
        $this->assertNull($callbackOwner->get());
    }

    public function testInvokesTheAbandonmentCallbackOnceAndReleasesIt(): void
    {
        $state = $this->state();
        $invocations = 0;
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);
        $status = new Status(
            StatusCode::DeadlineExceeded,
            'The gRPC deadline was exceeded.',
        );

        $this->assertNotNull($callbackOwner->get());

        $state->failWithStatus($status);
        $state->failWithStatus($status);

        $this->assertSame(1, $invocations);
        $this->assertNull($callbackOwner->get());
    }

    public function testAbandonsAnIncompleteStreamWithoutPublishingAResult(): void
    {
        $state = $this->state();
        $invocations = 0;
        $callbackOwner = $this->trackAbandonmentCallback($state, $invocations);
        $state->handle(new Response(
            1,
            200,
            ['content-type' => 'application/grpc+proto'],
            (new FrameEncoder(1024))->encode('buffered'),
            true,
        ));

        $this->assertNotNull($callbackOwner->get());

        $state->abandonIfIncomplete();
        $state->abandonIfIncomplete();

        $this->assertSame(1, $invocations);
        $this->assertTrue($state->isAbandoned());
        $this->assertFalse($state->isComplete());
        $this->assertSame(0, $state->bufferedMessageCount());
        $this->assertSame(0, $state->bufferedBytes());
        $this->assertNull($callbackOwner->get());
    }

    public function testDiscardedResponseStateExposesOnlyTheReplacementFailure(): void
    {
        $state = $this->state();
        $state->attachStream(7);
        $state->handle(new Response(
            7,
            200,
            [
                'content-type' => 'application/grpc+proto',
                'x-initial' => 'one',
            ],
            (new FrameEncoder(1024))->encode('untrusted'),
            true,
        ));
        $state->handle(new Response(
            7,
            0,
            [
                'grpc-status' => '0',
                'grpc-retry-pushback-ms' => '250',
                'x-trailing' => 'two',
            ],
            '',
            false,
        ));
        $failure = new ConnectionException('example.test:443', 'stream identifier mismatch');

        $state->discardAndFail($failure);

        foreach (
            [
                'metadata' => static fn () => $state->metadata(),
                'trailers' => static fn () => $state->trailers(),
                'status' => static fn () => $state->status(),
                'message' => static fn () => $state->nextMessage(),
            ] as $observer => $observe
        ) {
            try {
                $observe();
                $this->fail("Expected the {$observer} observer to fail.");
            } catch (ConnectionException $exception) {
                $this->assertSame($failure, $exception);
            }
        }

        $this->assertSame(7, $state->streamId());
        $this->assertFalse($state->committed());
        $this->assertFalse($state->trailersOnly());
        $this->assertTrue($state->isAbandoned());
        $this->assertFalse($state->hasRetryPushback());
        $this->assertNull($state->retryPushback());
        $this->assertSame(0, $state->bufferedMessageCount());
        $this->assertSame(0, $state->bufferedBytes());
    }

    public function testAnExpiredDeadlineProducesLocalStatusAndAbandonsTheStream(): void
    {
        $now = 2_000_000_000;
        $deadline = Deadline::usingClock(1_000_000_000, static fn (): int => $now);
        $state = $this->state(deadline: $deadline);

        $this->assertTrue($state->expireIfNeeded());
        $this->assertSame(StatusCode::DeadlineExceeded, $state->status()->code());
        $this->assertTrue($state->metadata()->isEmpty());
        $this->assertTrue($state->trailers()->isEmpty());
        $this->assertTrue($state->isAbandoned());
    }

    private function state(
        ?Deadline $deadline = null,
        int $maxReceiveMessageSize = 1024,
        int $maxMetadataSize = 8192,
        int $maxBufferedMessages = 128,
        int $maxBufferedBytes = 4096,
    ): StreamState {
        return new StreamState(
            $deadline ?? Deadline::fromTimeout(null),
            $maxReceiveMessageSize,
            $maxMetadataSize,
            $maxBufferedMessages,
            $maxBufferedBytes,
        );
    }

    private function trackAbandonmentCallback(StreamState $state, int &$invocations): WeakReference
    {
        $owner = new stdClass;
        $reference = WeakReference::create($owner);
        $state->onAbandon(function () use (&$invocations, $owner): void {
            // Retain the owner until StreamState releases this callback.
            $owner->invoked = true;
            ++$invocations;
        });

        return $reference;
    }
}
