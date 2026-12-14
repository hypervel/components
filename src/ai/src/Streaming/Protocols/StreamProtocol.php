<?php

declare(strict_types=1);

namespace Hypervel\Ai\Streaming\Protocols;

use Generator;
use Hypervel\Ai\Exceptions\StreamErrorException;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\IterableStreamedResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function json_encode;

abstract class StreamProtocol
{
    protected bool $started = false;

    protected bool $errored = false;

    protected ?Throwable $exception = null;

    /**
     * Get the protocol parts that represent the given response's events.
     */
    abstract protected function parts(StreamableAgentResponse $response): Generator;

    /**
     * Get the protocol parts that terminate a stream interrupted by an exception.
     */
    abstract protected function maskedErrorParts(): Generator;

    /**
     * Get the response headers for the protocol.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        return [
            'Cache-Control' => 'no-cache, no-transform',
            'Content-Type' => 'text/event-stream',
        ];
    }

    /**
     * Create an HTTP response that represents the given response using the protocol.
     */
    public function response(StreamableAgentResponse $response): Response
    {
        /** @var IterableStreamedResponse $stream */
        $stream = response()->stream(function () use ($response): Generator {
            try {
                foreach ($this->parts($response) as $part) {
                    yield $this->encode($part);
                }
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                $this->exception = $e;

                // A stream error exception carries a provider error the stream already surfaced, so only report anything else...
                if (! $e instanceof StreamErrorException) {
                    report($e);
                }

                // The response is already streaming, so surface a masked terminal error part instead of re-throwing, unless an error part was already sent...
                if (! $this->errored) {
                    foreach ($this->maskedErrorParts() as $part) {
                        yield $this->encode($part);
                    }
                }
            }

            if (($terminator = $this->terminator()) !== null) {
                yield $terminator;
            }
        }, headers: $this->headers());

        return $stream->cancelOnDisconnect();
    }

    /**
     * Get the raw frame that terminates the stream, if any.
     */
    protected function terminator(): ?string
    {
        return null;
    }

    /**
     * Encode the given protocol part as a server-sent event line.
     *
     * @param array<string, mixed> $part
     */
    protected function encode(array $part): string
    {
        return 'data: ' . $this->json($part) . "\n\n";
    }

    /**
     * Encode the given value as JSON, substituting bytes a provider streamed as invalid UTF-8.
     */
    protected function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
