<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Closure;
use Generator;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use IteratorAggregate;
use LogicException;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function swoole_last_error;

/**
 * A lazy, bounded bridge between an HTTP producer and its consuming coroutine.
 *
 * Response chunks flow to the consumer. An upload body is advanced by the consumer
 * too: the producer asks for each prepared chunk through the same channel, so the
 * application's source runs with the consumer's context and database connections.
 *
 * @implements IteratorAggregate<int, string>
 *
 * @phpstan-type UploadReply Channel<array{bool}|string|Throwable>
 */
class ChunkStream implements IteratorAggregate, Transient
{
    /**
     * @var null|Closure(Closure(string): bool, null|UploadReader): void
     */
    protected ?Closure $producer;

    /**
     * Response chunks, or the reply channel of a demand for the next upload chunk.
     *
     * @var null|Channel<string|UploadReply>
     */
    protected ?Channel $channel = null;

    /**
     * @var null|iterable<array-key, string>
     */
    protected ?iterable $upload;

    protected ?UploadReader $uploadReader = null;

    /**
     * @var null|Channel<never>
     */
    protected ?Channel $closeCompleted = null;

    protected ?int $producerId = null;

    protected ?Throwable $failure = null;

    protected bool $iterated = false;

    protected bool $closed = false;

    protected bool $producerFinished = false;

    /**
     * Create a stream whose producer stops when the supplied callback returns false.
     *
     * The producer receives a reader over the upload, advanced by the consumer, when one is given.
     *
     * @param Closure(Closure(string): bool, null|UploadReader): void $producer
     * @param null|Closure(): void $finalizer cleanup after producer exit; ordinary failures must be handled by the callback
     * @param null|iterable<array-key, string> $upload
     * @param bool $compressUpload whether a large upload may be compressed
     */
    public function __construct(
        Closure $producer,
        protected ?Closure $finalizer = null,
        ?iterable $upload = null,
        protected bool $compressUpload = true,
    ) {
        $this->producer = $producer;
        $this->upload = $upload;
    }

    /**
     * Give iteration ownership to the caller, without retaining its generator.
     *
     * @return Generator<int, string>
     */
    public function getIterator(): Generator
    {
        if ($this->iterated || $this->closed) {
            throw new LogicException('The ClickHouse chunk stream is closed or has already been consumed.');
        }

        $this->iterated = true;

        return $this->iterate();
    }

    /**
     * Release the producer and wait for its physical coroutine teardown.
     */
    public function close(): void
    {
        if ($this->closed) {
            if ($this->producerId !== null) {
                $completion = $this->closeCompleted ??= new Channel(1);
                $failure = null;

                try {
                    // The first closer may still be cancelling the query on the server.
                    ConnectionResolver::releaseIdleConnections();
                } catch (Throwable $exception) {
                    $failure = $exception;
                }

                while (true) {
                    try {
                        if ($completion->pop() === false && $completion->wasCanceled()) {
                            throw new CanceledException('Waiting for ClickHouse response cleanup was canceled.');
                        }

                        break;
                    } catch (CanceledException $exception) {
                        $failure = Coroutine::preferCancellation($failure, $exception);
                    }
                }

                if ($failure !== null) {
                    throw $failure;
                }
            }

            return;
        }

        // Closing the channel can resume its consumer, whose finally also calls close.
        // Only this caller may join the producer; overlapping callers await completion.
        $this->closed = true;
        $this->producer = null;

        $failure = null;

        try {
            try {
                $this->channel?->close();

                $producerId = $this->producerId;

                if ($producerId !== null) {
                    if (! $this->producerFinished && Coroutine::exists($producerId)) {
                        EngineCoroutine::cancelById($producerId, throwException: true);
                    }

                    $this->joinProducer($producerId);
                }
            } catch (Throwable $exception) {
                $failure = $exception;
            }

            // The completion marker stays set while control cleanup can suspend,
            // so every closer waits before releasing its pooled connection.
            try {
                if ($this->producerId !== null && $this->finalizer !== null) {
                    ($this->finalizer)();
                }
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }

            // The producer no longer reads the upload, so its source finishes in this coroutine.
            try {
                $this->uploadReader = null;
                $this->upload = null;
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }

            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            $this->finalizer = null;
            $this->channel = null;
            $this->producerId = null;
            $this->failure = null;
            $this->uploadReader = null;
            $this->upload = null;
            $this->closeCompleted?->close();
            $this->closeCompleted = null;
        }
    }

    /**
     * Close the stream while a failure propagates, keeping that failure primary.
     *
     * Cleanup still completes. Only its cancellation replaces a failure that is not itself a cancellation.
     */
    public function closeAfter(Throwable $failure): void
    {
        try {
            $this->close();
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception) && ! Coroutine::causedByCancellation($failure)) {
                throw $exception;
            }
        }
    }

    /**
     * Drain queued chunks before exposing a producer failure.
     *
     * @return Generator<int, string>
     */
    protected function iterate(): Generator
    {
        $failure = null;

        try {
            if ($this->closed) {
                throw new StreamClosedException('The ClickHouse response stream is closed.');
            }

            // @phpstan-ignore argument.type (only the first iteration starts the producer and closing prevents iteration)
            $this->start($this->producer);

            while (! $this->closed) {
                $chunk = $this->pop();

                if ($this->closed || $chunk === false) {
                    break;
                }

                yield $chunk;
            }

            if ($this->closed) {
                throw new StreamClosedException('The ClickHouse response stream is closed.');
            }

            if ($this->failure !== null) {
                if (Coroutine::causedByCancellation($this->failure)) {
                    throw new ChildCancellationException('The ClickHouse response producer was canceled.', previous: $this->failure);
                }

                throw $this->failure;
            }
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        } finally {
            // An upload source's finalizer can fail during cleanup; executeQuery() classifies the original failure.
            $failure === null ? $this->close() : $this->closeAfter($failure);
        }
    }

    /**
     * Keep the channel out of suspended iterator frames so close releases its queue.
     *
     * @phpstan-impure May suspend while another coroutine closes this stream.
     */
    protected function pop(): string|false
    {
        $channel = $this->channel;

        while (true) {
            // @phpstan-ignore method.nonObject (iteration stops before `close()` releases the channel)
            if ($channel->isEmpty()) {
                // Sessions taken while consuming earlier chunks must not wait on the server.
                ConnectionResolver::releaseIdleConnections();
            }

            // @phpstan-ignore method.nonObject (iteration stops before `close()` releases the channel)
            $item = $channel->pop();

            // @phpstan-ignore method.nonObject (iteration stops before `close()` releases the channel)
            if ($item === false && $channel->wasCanceled()) {
                throw new CanceledException('Consuming a ClickHouse response was canceled.');
            }

            if (! $item instanceof Channel) {
                return $item;
            }

            $this->supplyUpload($item);
        }
    }

    /**
     * Advance the upload in this consumer and answer the producer's demand.
     *
     * The first demand prepares the reader, which settles compression before
     * request headers are sent. A source failure is handed to the producer,
     * whose transfer rethrows that same exception.
     *
     * @param UploadReply $reply
     */
    protected function supplyUpload(Channel $reply): void
    {
        try {
            if ($this->uploadReader === null) {
                // @phpstan-ignore argument.type (the producer asks for an upload only when the stream has one)
                $this->uploadReader = UploadReader::fromChunks($this->upload, $this->compressUpload);
                $this->upload = null;
                $answer = [$this->uploadReader->compressed];
            } else {
                $answer = $this->uploadReader->read(PHP_INT_MAX);
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $answer = $exception;
        }

        // A producer that stopped waiting has closed its reply channel; cleanup follows.
        $reply->push($answer);
    }

    /**
     * Capture the child at entry, including failures during framework startup.
     *
     * @param Closure(Closure(string): bool, null|UploadReader): void $producer
     */
    protected function start(Closure $producer): void
    {
        $channel = $this->channel = new Channel(8);
        $uploads = $this->upload !== null;
        $this->producer = null;

        Coroutine::createOwned(
            static function () use ($producer, $channel, $uploads): void {
                $producer(
                    static function (string $chunk) use ($channel): bool {
                        if ($chunk === '') {
                            return true;
                        }

                        $pushed = $channel->push($chunk);

                        if (! $pushed && $channel->wasCanceled()) {
                            throw new CanceledException('Producing a ClickHouse response was canceled.');
                        }

                        return $pushed;
                    },
                    $uploads ? self::demandedUpload($channel) : null,
                );
            },
            function (Closure $run) use ($channel): void {
                $this->producerId = Coroutine::id();

                try {
                    $run();
                } catch (Throwable $exception) {
                    $this->failure = $exception;
                } finally {
                    $this->producerFinished = true;
                    $channel->close();
                }
            },
        );
    }

    /**
     * Create the producer's reader over upload chunks the consumer prepares on demand.
     *
     * @param Channel<string|UploadReply> $channel
     */
    protected static function demandedUpload(Channel $channel): UploadReader
    {
        // @phpstan-ignore offsetAccess.nonArray (the first reply holds the boolean compression flag)
        [$compressed] = self::demand($channel);

        // @phpstan-ignore argument.type (every reply after the first is a string)
        return new UploadReader((static function () use ($channel): Generator {
            while (($chunk = self::demand($channel)) !== '') {
                yield $chunk;
            }
            // @phpstan-ignore argument.type (the first reply holds the boolean compression flag)
        })(), $compressed);
    }

    /**
     * Ask the consumer for the next upload answer and wait for it.
     *
     * @param Channel<string|UploadReply> $channel
     * @return array{bool}|string
     */
    protected static function demand(Channel $channel): array|string
    {
        $reply = new Channel(1);

        try {
            if (! $channel->push($reply)) {
                throw $channel->wasCanceled()
                    ? new CanceledException('Producing a ClickHouse upload was canceled.')
                    : new StreamClosedException('The ClickHouse response stream is closed.');
            }

            // Answers are never false, so false always means the wait failed.
            $answer = $reply->pop();

            if ($answer === false) {
                throw $reply->wasCanceled()
                    ? new CanceledException('Producing a ClickHouse upload was canceled.')
                    : new StreamClosedException('The ClickHouse response stream is closed.');
            }

            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer;
        } finally {
            $reply->close();
        }
    }

    /**
     * Join the producer without masking a rejected native join.
     */
    protected function joinProducer(int $producerId): void
    {
        if (! Coroutine::joinUninterruptibly([$producerId])) {
            throw new RuntimeException('Could not join the ClickHouse response producer: Swoole error ' . swoole_last_error() . '.');
        }
    }
}
