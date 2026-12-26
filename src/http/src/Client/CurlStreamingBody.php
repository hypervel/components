<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\TransferStats;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Coroutine;
use Hypervel\ObjectPool\PoolErrorReporter;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\FailureReporter;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_replace;
use function curl_multi_add_handle;
use function curl_multi_exec;
use function curl_multi_info_read;
use function curl_multi_remove_handle;
use function curl_multi_select;
use function curl_multi_strerror;
use function hrtime;
use function min;
use function stripos;
use function strlen;
use function substr;
use function swoole_clear_error;
use function swoole_last_error;

/**
 * Drive one transfer from the response consumer, including across coroutine handoff.
 *
 * @internal
 */
class CurlStreamingBody implements StreamInterface
{
    public const float DEFAULT_READ_TIMEOUT = 60.0;

    protected bool $attached = false;

    protected bool $closed = false;

    protected bool $exposed = false;

    protected bool $timedOut = false;

    protected int $position = 0;

    protected string $pending = '';

    protected int $pendingOffset = 0;

    protected ?TransferStats $completedStats = null;

    /** @var null|array<string, list<string>> */
    protected ?array $pendingTrailers = null;

    /**
     * Take ownership of a configured transfer and its bounded receive buffer.
     *
     * The handler, factory, connection and transfer are unset once released. They are
     * final because PHP forbids unsetting a hooked property.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        final protected CurlStreamingHandler $handler,
        final protected CurlFactoryInterface $factory,
        final protected CurlStreamingConnection $connection,
        final protected EasyHandle $easy,
        protected CurlStreamingSink $buffer,
        #[SensitiveParameter]
        protected array $options,
        protected float $startedAt,
        protected ?float $headerDeadline,
        protected float $readTimeout,
    ) {
    }

    /**
     * Receive the final headers and expose a caller-owned streaming body.
     */
    public function response(): ResponseInterface
    {
        $request = $this->easy->request;
        $response = null;

        try {
            // @phpstan-ignore argument.type (Guzzle still documents PHP 7's resource handle)
            $this->buffer->setHandle($this->easy->handle);

            // @phpstan-ignore argument.type (Guzzle still documents PHP 7's resource handle)
            if (curl_multi_add_handle($this->connection->handle, $this->easy->handle) !== CURLM_OK) {
                throw new RuntimeException('Unable to start the streaming request.');
            }

            $this->attached = true;
            $idleDeadline = $this->readTimeout > 0 ? $this->startedAt + $this->readTimeout : null;
            $auth = $this->options['curl'] ?? [];
            $negotiatesAuth = isset($auth[CURLOPT_HTTPAUTH]) || isset($auth[CURLOPT_PROXYAUTH]);

            while (($response = $this->advance()) === null) {
                $response = $this->easy->response;

                if ($response !== null) {
                    // libcurl may discard a 417 body, in which case Guzzle removes its content headers at completion.
                    $waitForBody = $negotiatesAuth
                        || ($response->getStatusCode() === 417 && stripos($request->getHeaderLine('Expect'), '100-continue') !== false);
                    if (! $waitForBody || ! $this->buffer->eof()) {
                        break;
                    }
                }

                $this->wait($idleDeadline, $request);
            }

            // A pre-header retry creates and exposes its own streaming response.
            if ($response->getBody() instanceof self) {
                $this->close();

                return $response;
            }

            $response = $response->withBody($this);
            $this->exposed = true;

            if ($this->headerDeadline !== null && hrtime(true) / 1e9 >= $this->headerDeadline) {
                $this->timedOut = true;

                throw new ResponseTimeoutException('Timed out while receiving the response headers', $request, $response);
            }

            $onHeaders = $this->options['on_headers'] ?? null;

            if ($onHeaders !== null) {
                try {
                    $onHeaders($response, $request);
                } catch (Throwable $exception) {
                    if (FrameworkCoroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    throw new ResponseException('An error was encountered during the on_headers event', $request, $response, $exception);
                }

                unset($this->options['on_headers']);
            }

            if ($this->pendingTrailers !== null) {
                $this->dispatchTrailers($request, $response);
            }

            $this->reportStats($request, $response);

            return $response;
        } catch (Throwable $exception) {
            try {
                $this->reportStats($request, $this->exposed ? $response : null, $exception);
            } catch (Throwable $statsException) {
                $exception = FailureReporter::preferCancellation($exception, $statsException);
            } finally {
                $this->close();
            }

            throw $exception;
        } finally {
            $this->completedStats = null;
            $this->pendingTrailers = null;
            // @phpstan-ignore isset.initializedProperty (the transfer is unset once it completes or the body is closed)
            $this->options = isset($this->easy, $this->options['on_trailers'])
                ? ['on_trailers' => $this->options['on_trailers']]
                : [];
        }
    }

    /**
     * Read available bytes without waiting to fill the requested length.
     */
    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot read a closed streaming response.');
        }

        if ($length < 0) {
            throw new RuntimeException('Length must be nonnegative.');
        }

        if ($length === 0) {
            return '';
        }

        try {
            // @phpstan-ignore isset.initializedProperty (the transfer is unset once it completes or the body is closed)
            if ($this->pending === '' && isset($this->easy) && $this->buffer->eof()) {
                $deadline = $this->readTimeout > 0 ? hrtime(true) / 1e9 + $this->readTimeout : null;
                $ready = $this->buffer->resume();
                $released = false;

                while (! $ready && $this->advance() === null && $this->buffer->eof()) {
                    if (! $released) {
                        // Sessions taken since the previous read must not wait on the provider.
                        ConnectionResolver::releaseIdleConnections();
                        $released = true;
                    }

                    $this->wait($deadline);
                }
            }

            if ($this->pending === '') {
                $chunk = $this->buffer->getContents();
                $chunkLength = strlen($chunk);

                if ($chunkLength <= $length) {
                    $this->position += $chunkLength;

                    return $chunk;
                }

                // Keep the remainder by offset so small reads don't copy it each time.
                $this->pending = $chunk;
            }

            $chunk = substr($this->pending, $this->pendingOffset, $length);
            $this->pendingOffset += strlen($chunk);

            if ($this->pendingOffset === strlen($this->pending)) {
                $this->pending = '';
                $this->pendingOffset = 0;
            }

            $this->position += strlen($chunk);

            return $chunk;
        } catch (Throwable $exception) {
            $this->close();

            throw $exception;
        }
    }

    /**
     * Drive native I/O and return the final response when the transfer completes.
     */
    protected function advance(): ?ResponseInterface
    {
        try {
            $result = curl_multi_exec($this->connection->handle, $running);
        } catch (Throwable $exception) {
            // A raw cURL callback threw; release() must discard the handle because PHP skipped its callbacks.
            $this->easy->interrupted = true;

            throw $exception;
        }

        if ($result !== CURLM_OK) {
            throw new RuntimeException('Unable to read the streaming response: ' . curl_multi_strerror($result));
        }

        $message = curl_multi_info_read($this->connection->handle);

        if ($message === false) {
            return null;
        }

        $easy = $this->easy;
        $easy->errno = $message['result'];
        $this->detachTransfer();
        $handler = $this->handler;
        $factory = $this->factory;
        unset($this->handler, $this->factory, $this->easy);

        $retry = function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler): PromiseInterface {
            if ($this->exposed) {
                return Create::rejectionFor(new RuntimeException('Cannot retry a streaming request after exposing its response.'));
            }

            $options = array_replace($this->options, $options);

            // Factory retry options contain temporary statistics and trailer collectors.
            foreach (['on_headers', 'on_stats', 'on_trailers'] as $name) {
                if (isset($this->options[$name])) {
                    $options[$name] = $this->options[$name];
                } else {
                    unset($options[$name]);
                }
            }

            if ($this->headerDeadline !== null) {
                $remaining = $this->headerDeadline - hrtime(true) / 1e9;

                if ($remaining <= 0) {
                    return Create::rejectionFor(new ConnectException('The streaming request timed out before response headers.', $request));
                }

                $options['timeout'] = $remaining;
            }

            // The replacement transfer owns callbacks and header-time statistics.
            unset($this->options['on_headers'], $this->options['on_stats'], $this->options['on_trailers']);

            return $handler($request, $options);
        };

        $stats = null;

        if (isset($easy->options['on_trailers'])) {
            // Dispatch after on_headers with the public stream, not Guzzle's writable sink.
            $easy->options['on_trailers'] = function (array $trailers): void {
                $this->pendingTrailers = $trailers;
            };
        }

        if (isset($this->options['on_stats'])) {
            $easy->options['on_stats'] = static function (TransferStats $transfer) use (&$stats): void {
                $stats = $transfer;
            };
        }

        try {
            $response = CurlFactory::finish($retry, $easy, $factory)->wait();
        } catch (TransferException $exception) {
            // Guzzle still wraps a cancellation thrown while rewinding or replaying the request body.
            // @phpstan-ignore hypervel.cancellation.exactType (restores the direct cancellation Guzzle wrapped; a deeper carrier still propagates)
            if ($exception->getPrevious() instanceof CanceledException) {
                throw $exception->getPrevious();
            }

            throw $exception;
        } finally {
            $this->completedStats = $stats;
        }

        // A header callback can drain the stream and still reject the response.
        if ($this->pendingTrailers !== null && $this->exposed && ! isset($this->options['on_headers'])) {
            $this->dispatchTrailers($easy->request, $response->withBody($this));
        }

        return $response;
    }

    /**
     * Deliver the received trailers with the streaming response.
     */
    protected function dispatchTrailers(RequestInterface $request, ResponseInterface $response): void
    {
        $trailers = $this->pendingTrailers;
        $this->pendingTrailers = null;
        $onTrailers = $this->options['on_trailers'];
        unset($this->options['on_trailers']);

        try {
            $onTrailers($trailers, $response, $request);
        } catch (Throwable $exception) {
            if (FrameworkCoroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            throw new ResponseException('An error was encountered during the on_trailers event', $request, $response, $exception);
        }
    }

    /**
     * Wait for network progress within the current phase's deadline.
     */
    protected function wait(?float &$idleDeadline, ?RequestInterface $headerRequest = null): void
    {
        $deadline = $idleDeadline;

        if ($headerRequest !== null && $this->headerDeadline !== null) {
            $deadline = $deadline === null ? $this->headerDeadline : min($deadline, $this->headerDeadline);
        }

        $remaining = $deadline === null ? 1.0 : $deadline - hrtime(true) / 1e9;

        if ($remaining <= 0) {
            $this->timedOut = true;

            if ($headerRequest !== null) {
                throw new ConnectException('The streaming request timed out before response headers.', $headerRequest);
            }

            throw new TimeoutException('The streaming response read timed out.');
        }

        // The hooked select runs no PHP code, so after clearing, a cancellation error can only come from this wait.
        swoole_clear_error();
        $selected = curl_multi_select($this->connection->handle, min(1.0, $remaining));

        if (Coroutine::isCanceled() && swoole_last_error() === SWOOLE_ERROR_CO_CANCELED) {
            throw new CanceledException('The streaming request was canceled.');
        }

        if ($selected > 0 && $this->readTimeout > 0) {
            $idleDeadline = hrtime(true) / 1e9 + $this->readTimeout;
        }
    }

    /**
     * Report streaming statistics once, at the handler-return boundary.
     */
    protected function reportStats(RequestInterface $request, ?ResponseInterface $response, ?Throwable $error = null): void
    {
        $callback = $this->options['on_stats'] ?? null;
        unset($this->options['on_stats']);
        $stats = $this->completedStats;
        $this->completedStats = null;

        if ($callback !== null) {
            $handlerStats = $stats?->getHandlerStats() ?? [];

            // @phpstan-ignore isset.initializedProperty (the transfer is unset once it completes or the body is closed)
            if (isset($this->easy)) {
                $handlerStats = CurlFactory::handlerStats($this->easy);
            }

            $handlerError = $stats?->getHandlerErrorData() ?? 0;

            $callback(new TransferStats(
                $request,
                $response ?? $stats?->getResponse(),
                hrtime(true) / 1e9 - $this->startedAt,
                $handlerError === 0 ? ($error ?? 0) : $handlerError,
                $handlerStats,
            ));
        }
    }

    /**
     * Remove the active handle before returning its native connection cache.
     */
    protected function detachTransfer(): void
    {
        // @phpstan-ignore isset.initializedProperty (the connection is unset once the transfer is detached)
        if (! isset($this->connection)) {
            return;
        }

        $connection = $this->connection;
        unset($this->connection);
        $this->buffer->setHandle(null);

        if ($this->attached) {
            $this->attached = false;

            // @phpstan-ignore argument.type (Guzzle still documents PHP 7's resource handle)
            if (curl_multi_remove_handle($connection->handle, $this->easy->handle) !== CURLM_OK) {
                throw new RuntimeException('Unable to detach the streaming request.');
            }
        }

        $this->handler->release($connection);
    }

    /**
     * Close the stream and settle its transfer without waiting for more data.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        try {
            $this->detachTransfer();
        } finally {
            // @phpstan-ignore isset.initializedProperty (the transfer is unset once it completes or the body is closed)
            if (isset($this->easy)) {
                $easy = $this->easy;
                $factory = $this->factory;
            }

            unset($this->easy, $this->handler, $this->factory);
            $this->buffer->close();
            $this->pending = '';
            $this->pendingOffset = 0;

            if ($this->pendingTrailers === null) {
                unset($this->options['on_trailers']);
            }

            if (isset($easy, $factory)) {
                try {
                    // A header callback can close an active stream before response() reports statistics.
                    if (isset($this->options['on_stats'])) {
                        $this->completedStats = new TransferStats($easy->request, handlerStats: CurlFactory::handlerStats($easy));
                    }
                } finally {
                    $factory->release($easy);
                }
            }
        }
    }

    /**
     * Detach the body, which has no PHP stream resource to return.
     */
    public function detach(): mixed
    {
        $this->close();

        return null;
    }

    /**
     * Get the unknown size of the incremental response body.
     */
    public function getSize(): ?int
    {
        return null;
    }

    /**
     * Get the number of bytes consumed by the caller.
     */
    public function tell(): int
    {
        return $this->position;
    }

    /**
     * Determine whether the completed body has been consumed.
     */
    public function eof(): bool
    {
        // @phpstan-ignore isset.initializedProperty (the transfer is unset once it completes or the body is closed)
        return ! isset($this->easy) && $this->pending === '' && $this->buffer->eof();
    }

    /**
     * Determine whether the stream can seek.
     */
    public function isSeekable(): bool
    {
        return false;
    }

    /**
     * Reject seeking on an incremental response.
     */
    #[Unsupported]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Cannot seek a streaming response.');
    }

    /**
     * Reject rewinding an incremental response.
     */
    #[Unsupported]
    public function rewind(): void
    {
        $this->seek(0);
    }

    /**
     * Determine whether the response accepts writes.
     */
    public function isWritable(): bool
    {
        return false;
    }

    /**
     * Reject writes to the response body.
     */
    #[Unsupported]
    public function write(string $string): int
    {
        throw new RuntimeException('Cannot write to a streaming response.');
    }

    /**
     * Determine whether the stream is open for reading.
     */
    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    /**
     * Read the remaining response body.
     */
    public function getContents(): string
    {
        $contents = '';

        while (! $this->eof()) {
            $contents .= $this->read(8192);
        }

        return $contents;
    }

    /**
     * Get metadata for the forward-only response stream.
     */
    public function getMetadata(?string $key = null): mixed
    {
        $metadata = ['timed_out' => $this->timedOut, 'seekable' => false, 'eof' => $this->eof()];

        return $key === null ? $metadata : ($metadata[$key] ?? null);
    }

    /**
     * Read the remaining response body as a string.
     */
    public function __toString(): string
    {
        return $this->getContents();
    }

    /**
     * Release a response abandoned by its consumer.
     */
    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable $exception) {
            PoolErrorReporter::report($exception);
        }
    }
}
