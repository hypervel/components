<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Client;

use Closure;
use Hypervel\Contracts\Engine\Http\V2\ResponseInterface;
use Hypervel\Engine\Channel;
use Hypervel\Grpc\Compression;
use Hypervel\Grpc\Exceptions\ProtocolException;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Metadata;
use Hypervel\Grpc\Protocol\Deadline;
use Hypervel\Grpc\Protocol\FrameDecoder;
use Hypervel\Grpc\Protocol\MediaType;
use Hypervel\Grpc\Protocol\MetadataCodec;
use Hypervel\Grpc\Protocol\StatusCodec;
use Hypervel\Grpc\Status;
use Hypervel\Grpc\StatusCode;
use LogicException;
use SplQueue;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_diff_key;
use function array_key_exists;
use function is_string;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

/**
 * @internal
 */
final class StreamState
{
    private ?int $streamId = null;

    private bool $initialEvent = true;

    private ?int $httpStatus = null;

    private bool $grpcResponse = false;

    private bool $trailersOnly = false;

    private bool $refusedBeforeHeaders = false;

    private bool $committed = false;

    private bool $abandoned = false;

    private ?FrameDecoder $decoder = null;

    /** @var SplQueue<string> */
    private SplQueue $messages;

    private int $bufferedBytes = 0;

    private int $nonGrpcBodyBytes = 0;

    private ?Metadata $metadata = null;

    private ?Metadata $trailers = null;

    private ?Status $status = null;

    private ?Throwable $failure = null;

    private bool $hasRetryPushback = false;

    /** @var null|list<string>|string */
    private string|array|null $retryPushback = null;

    /** @var array<int, Channel<bool>> */
    private array $waiters = [];

    private int $nextWaiterId = 0;

    /** @var null|Closure(self): void */
    private ?Closure $onAbandon = null;

    private ?AttemptReplay $replay = null;

    public function __construct(
        private readonly Deadline $deadline,
        private readonly int $maxReceiveMessageSize,
        private readonly int $maxMetadataSize,
        private readonly int $maxBufferedMessages,
        private readonly int $maxBufferedBytes,
    ) {
        $this->messages = new SplQueue;
    }

    /**
     * Create a fresh attempt state sharing this call's deadline and limits.
     */
    public function nextAttempt(): self
    {
        return new self(
            $this->deadline,
            $this->maxReceiveMessageSize,
            $this->maxMetadataSize,
            $this->maxBufferedMessages,
            $this->maxBufferedBytes,
        );
    }

    /**
     * Attach the native stream identifier.
     */
    public function attachStream(int $streamId): void
    {
        if ($this->streamId !== null && $this->streamId !== $streamId) {
            throw new LogicException('The gRPC call is already attached to another HTTP/2 stream.');
        }

        $this->streamId = $streamId;
    }

    /**
     * Return the native stream identifier.
     */
    public function streamId(): ?int
    {
        return $this->streamId;
    }

    /**
     * Register the connection abandonment callback.
     *
     * @param null|Closure(self): void $callback
     */
    public function onAbandon(?Closure $callback): void
    {
        $this->onAbandon = $callback;
    }

    /**
     * Attach the replay controller to release retained request state eagerly.
     */
    public function bindReplay(AttemptReplay $replay): void
    {
        $this->replay = $replay;
    }

    /**
     * Apply one incremental HTTP/2 response event.
     */
    public function handle(ResponseInterface $response): void
    {
        if ($this->isComplete()) {
            throw new LogicException('The completed gRPC stream cannot accept another response event.');
        }

        if (($resetCode = $response->getResetCode()) !== null) {
            if ($this->initialEvent) {
                // A reset can carry earlier headers even when Swoole has not delivered any data.
                if (! $response->hasHeaders()) {
                    $this->trailersOnly = true;
                    $this->refusedBeforeHeaders = $resetCode === SWOOLE_HTTP2_ERROR_REFUSED_STREAM;
                } else {
                    $headers = $response->getHeaders();
                    $this->ensureMetadataFits($headers, initial: true);
                    $this->initializeResponse($headers, endStream: false);
                }
            }

            $this->initialEvent = false;
            $this->decoder = null;
            $this->metadata ??= Metadata::make();
            $this->trailers = Metadata::make();
            $this->status = $resetCode === SWOOLE_HTTP2_ERROR_CANCEL && $this->deadline->expired()
                ? new Status(StatusCode::DeadlineExceeded, 'The gRPC deadline was exceeded.')
                : StatusCodec::fromResetCode($resetCode);
            $this->onAbandon = null;
            $this->releaseReplayIfNotReplayable();
            $this->signalWaiters();

            return;
        }

        $headers = $response->getHeaders();
        $endStream = $response->isEndStream();
        $initialEvent = $this->initialEvent;
        $separateTrailers = $initialEvent ? $response->getTrailers() : null;
        if ($separateTrailers !== null) {
            // Swoole also merges trailers into headers, overwriting same-name initial values.
            $headers = array_diff_key($headers, $separateTrailers);
        }

        $this->ensureMetadataFits($headers, $initialEvent);
        if ($separateTrailers !== null) {
            $this->ensureMetadataFits($separateTrailers);
        }

        if ($initialEvent) {
            $this->httpStatus = $response->getStatusCode();
            $this->initializeResponse($headers, $endStream && $separateTrailers === null);
            $headers = $separateTrailers ?? $headers;
        }

        if (! $this->grpcResponse) {
            $this->handleNonGrpcBody($response->getBody());

            if ($endStream) {
                $this->trailers = Metadata::make();
                $this->status = StatusCodec::fromHttpStatus($this->httpStatus ?? 0);
                $this->onAbandon = null;
            }

            $this->initialEvent = false;
            $this->releaseReplayIfNotReplayable();
            $this->signalWaiters();

            return;
        }

        $status = StatusCodec::parse($headers, $this->httpStatus ?? 0, $endStream);
        $body = $response->getBody() ?? '';

        if ($this->trailersOnly && $body !== '') {
            throw new ProtocolException('A trailers-only gRPC response cannot contain message data.');
        }

        if ($body !== '') {
            $this->decodeFrames($body, $endStream);
        }

        if ($this->isComplete()) {
            return;
        }

        if ($endStream) {
            $this->decoder?->finish();
            $this->decoder = null;
            $this->trailers = $initialEvent && $separateTrailers === null && ! $this->trailersOnly
                ? Metadata::make()
                : MetadataCodec::decode($headers);
            $this->hasRetryPushback = array_key_exists('grpc-retry-pushback-ms', $headers);
            $this->retryPushback = $this->hasRetryPushback
                ? $headers['grpc-retry-pushback-ms']
                : null;
            $this->status = $status ?? throw new LogicException(
                'A final gRPC response event must produce a status.',
            );
            $this->onAbandon = null;
        }

        $this->initialEvent = false;
        $this->releaseReplayIfNotReplayable();
        $this->signalWaiters();
    }

    /**
     * Mark a transport or protocol failure.
     */
    public function fail(Throwable $failure, bool $abandon = false): void
    {
        if ($this->isComplete()) {
            return;
        }

        $this->failure = $failure;

        if ($abandon) {
            $this->releaseBuffers();
            $this->abandon();
        } else {
            $this->onAbandon = null;
        }

        $this->releaseReplayIfNotReplayable();
        $this->signalWaiters();
    }

    /**
     * Discard an untrusted response and replace it with a terminal failure.
     *
     * This is only valid while terminating a connection whose pending stream was
     * attached to a different identifier than the native send operation returned.
     *
     * @internal
     */
    public function discardAndFail(Throwable $failure): void
    {
        $this->initialEvent = true;
        $this->httpStatus = null;
        $this->grpcResponse = false;
        $this->trailersOnly = false;
        $this->refusedBeforeHeaders = false;
        $this->committed = false;
        $this->abandoned = true;
        $this->nonGrpcBodyBytes = 0;
        $this->metadata = null;
        $this->trailers = null;
        $this->status = null;
        $this->failure = $failure;
        $this->hasRetryPushback = false;
        $this->retryPushback = null;
        $this->onAbandon = null;
        $this->releaseBuffers();
        $this->releaseReplayIfNotReplayable();
        $this->signalWaiters();
    }

    /**
     * Expire the call when its monotonic deadline has elapsed.
     */
    public function expireIfNeeded(): bool
    {
        if ($this->isComplete() || ! $this->deadline->expired()) {
            return false;
        }

        $this->failWithStatus(new Status(
            StatusCode::DeadlineExceeded,
            'The gRPC deadline was exceeded.',
        ));

        return true;
    }

    /**
     * Mark a local protocol status and optionally abandon the native stream.
     */
    public function failWithStatus(Status $status, bool $abandon = true): void
    {
        if ($status->isOk()) {
            throw new LogicException('A locally failed gRPC stream requires a non-OK status.');
        }

        if ($this->isComplete()) {
            return;
        }

        $this->metadata ??= Metadata::make();
        $this->trailers = Metadata::make();
        $this->status = $status;
        $this->releaseBuffers();

        if ($abandon) {
            $this->abandon();
        } else {
            $this->onAbandon = null;
        }

        $this->releaseReplayIfNotReplayable();
        $this->signalWaiters();
    }

    /**
     * Wait for and return initial response metadata.
     */
    public function metadata(): Metadata
    {
        $this->await(fn (): bool => $this->metadata !== null);

        return $this->metadata ?? throw new LogicException('The response metadata is unavailable.');
    }

    /**
     * Wait for and return final trailing metadata.
     */
    public function trailers(): Metadata
    {
        $this->await(fn (): bool => $this->trailers !== null);

        return $this->trailers ?? throw new LogicException('The response trailers are unavailable.');
    }

    /**
     * Wait for and return the final gRPC status.
     */
    public function status(): Status
    {
        $this->await(fn (): bool => $this->status !== null);

        return $this->status ?? throw new LogicException('The response status is unavailable.');
    }

    /**
     * Return the final status without waiting.
     */
    public function finalStatus(): ?Status
    {
        return $this->status;
    }

    /**
     * Return the final transport or protocol failure without waiting.
     */
    public function finalFailure(): ?Throwable
    {
        return $this->failure;
    }

    /**
     * Wait for and remove the next serialized response message.
     */
    public function nextMessage(): ?string
    {
        $this->await(fn (): bool => ! $this->messages->isEmpty() || $this->status !== null);

        if ($this->messages->isEmpty()) {
            return null;
        }

        $message = $this->messages->dequeue();
        $this->bufferedBytes -= strlen($message);

        return $message;
    }

    /**
     * Determine whether response headers or a message committed the attempt.
     */
    public function committed(): bool
    {
        return $this->committed;
    }

    /**
     * Determine whether the stream ended with trailers only or a reset before initial headers.
     */
    public function trailersOnly(): bool
    {
        return $this->trailersOnly;
    }

    /**
     * Determine whether the peer refused the stream before sending initial headers.
     */
    public function refusedBeforeHeaders(): bool
    {
        return $this->refusedBeforeHeaders;
    }

    /**
     * Determine whether the call has locally abandoned its native stream.
     *
     * @phpstan-impure Another coroutine may abandon this state while this one is suspended.
     */
    public function isAbandoned(): bool // @phpstan-ignore impureMethod.pure (Another coroutine can abandon this state across a Swoole yield.)
    {
        return $this->abandoned;
    }

    /**
     * Determine whether the state has a final status or failure.
     */
    public function isComplete(): bool
    {
        return $this->status !== null || $this->failure !== null;
    }

    /**
     * Release an incomplete native stream without publishing a result.
     */
    public function abandonIfIncomplete(): void
    {
        if ($this->isComplete()) {
            return;
        }

        $this->releaseBuffers();
        $this->abandon();
        $this->releaseReplayIfNotReplayable();
    }

    /**
     * Determine whether retry pushback was present.
     */
    public function hasRetryPushback(): bool
    {
        return $this->hasRetryPushback;
    }

    /**
     * Return the raw retry-pushback value.
     *
     * @return null|list<string>|string
     */
    public function retryPushback(): string|array|null
    {
        return $this->retryPushback;
    }

    /**
     * Return the number of buffered response messages.
     */
    public function bufferedMessageCount(): int
    {
        return $this->messages->count();
    }

    /**
     * Return the buffered response payload bytes.
     */
    public function bufferedBytes(): int
    {
        return $this->bufferedBytes;
    }

    /**
     * Enforce the metadata limit for one header block.
     *
     * @param array<array-key, list<string>|string> $headers
     */
    private function ensureMetadataFits(array $headers, bool $initial = false): void
    {
        // Swoole exposes the three-digit :status field separately from the header list.
        $size = MetadataCodec::wireSize($headers) + ($initial ? strlen(':status') + 3 + 32 : 0);

        if ($size > $this->maxMetadataSize) {
            throw new ProtocolException('The peer response metadata exceeds the configured limit.');
        }
    }

    /**
     * Initialize response representation and metadata from the first event.
     *
     * @param array<array-key, list<string>|string> $headers
     */
    private function initializeResponse(array $headers, bool $endStream): void
    {
        $contentType = $headers['content-type'] ?? null;

        if ($contentType !== null && ! is_string($contentType)) {
            throw new ProtocolException('The peer returned multiple gRPC content types.');
        }

        $mediaType = is_string($contentType) ? MediaType::parse($contentType) : null;

        if ($mediaType === null) {
            $this->metadata = Metadata::make();
            $this->grpcResponse = false;
            $this->committed = ! $endStream;

            return;
        }

        if (! $mediaType->isProtobuf()) {
            throw new ProtocolException('The peer returned an unsupported gRPC representation.');
        }

        $encodingValue = $headers['grpc-encoding'] ?? Compression::Identity->value;

        if (! is_string($encodingValue) || str_contains($encodingValue, ',')) {
            throw new ProtocolException('The peer returned an invalid gRPC response encoding.');
        }

        $encoding = Compression::tryFrom(strtolower(trim($encodingValue)));

        if ($encoding === null) {
            throw new ProtocolException(
                "The peer returned unsupported gRPC response encoding [{$encodingValue}].",
            );
        }

        $this->grpcResponse = true;
        $this->trailersOnly = StatusCodec::isTrailersOnly($headers, true, $endStream);
        $this->metadata = $this->trailersOnly
            ? Metadata::make()
            : MetadataCodec::decode($headers);
        $this->committed = ! $this->trailersOnly && ! $endStream;
        $this->decoder = new FrameDecoder($encoding, $this->maxReceiveMessageSize);
    }

    /**
     * Count and discard a non-gRPC response body.
     */
    private function handleNonGrpcBody(?string $body): void
    {
        $this->nonGrpcBodyBytes += strlen($body ?? '');

        if ($this->nonGrpcBodyBytes > $this->maxReceiveMessageSize) {
            throw new ProtocolException(
                'The non-gRPC response body exceeds the configured receive limit.',
            );
        }
    }

    /**
     * Decode and buffer every completed message in a response event.
     */
    private function decodeFrames(string $body, bool $endStream): void
    {
        $decoder = $this->decoder ?? throw new LogicException(
            'The gRPC response decoder has not been initialized.',
        );

        try {
            foreach ($decoder->push($body) as $message) {
                if (
                    $this->messages->count() >= $this->maxBufferedMessages
                    || strlen($message) > $this->maxBufferedBytes - $this->bufferedBytes
                ) {
                    $this->failWithStatus(
                        new Status(
                            StatusCode::ResourceExhausted,
                            'The buffered gRPC response exceeds the configured limit.',
                        ),
                        abandon: ! $endStream,
                    );

                    break;
                }

                $this->messages->enqueue($message);
                $this->bufferedBytes += strlen($message);
                $this->committed = true;
            }
        } catch (RpcException $exception) {
            $this->failWithStatus($exception->status(), abandon: ! $endStream);
        }
    }

    /**
     * Wait until an observed state predicate becomes true.
     *
     * @param Closure(): bool $predicate
     */
    private function await(Closure $predicate): void
    {
        while (! $this->conditionMet($predicate)) {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            $this->expireIfNeeded();

            if ($this->conditionMet($predicate)) {
                return;
            }

            $waiterId = ++$this->nextWaiterId;
            $waiter = new Channel(1);
            $this->waiters[$waiterId] = $waiter;

            try {
                if ($this->conditionMet($predicate) || $this->failure !== null) {
                    continue;
                }

                $remainingSeconds = $this->deadline->remainingSeconds();

                if ($remainingSeconds === 0.0) {
                    $this->expireIfNeeded();

                    continue;
                }

                if (! $waiter->pop($remainingSeconds ?? -1) && $waiter->wasCanceled()) {
                    throw new CanceledException('Waiting for a gRPC response was canceled.');
                }
            } finally {
                unset($this->waiters[$waiterId]);
                $waiter->close();
            }
        }

        if ($this->failure !== null && ! $this->conditionMet($predicate)) {
            throw $this->failure;
        }
    }

    /**
     * Determine whether an observed state condition has been met.
     *
     * @param Closure(): bool $predicate
     * @phpstan-impure
     */
    private function conditionMet(Closure $predicate): bool
    {
        return $predicate();
    }

    /**
     * Wake every current observer without blocking the receiver.
     */
    private function signalWaiters(): void
    {
        foreach ($this->waiters as $waiter) {
            // Registered observers are already suspended on empty capacity-one channels.
            $waiter->push(true);
        }
    }

    /**
     * Release retained replay state once this stream can no longer be replayed.
     */
    private function releaseReplayIfNotReplayable(): void
    {
        if ($this->replay !== null && $this->replay->releaseIfNotReplayable($this)) {
            $this->replay = null;
        }
    }

    /**
     * Release payload and decoder memory.
     */
    private function releaseBuffers(): void
    {
        $this->messages = new SplQueue;
        $this->bufferedBytes = 0;
        $this->decoder = null;
    }

    /**
     * Retire the native stream exactly once.
     */
    private function abandon(): void
    {
        if ($this->abandoned) {
            return;
        }

        $this->abandoned = true;
        $onAbandon = $this->onAbandon;
        $this->onAbandon = null;

        if ($onAbandon !== null) {
            $onAbandon($this);
        }
    }
}
