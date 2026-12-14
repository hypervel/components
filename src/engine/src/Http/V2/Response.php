<?php

declare(strict_types=1);

namespace Hypervel\Engine\Http\V2;

use Hypervel\Contracts\Engine\Http\V2\ResponseInterface;

class Response implements ResponseInterface
{
    protected bool $hasHeaders;

    /**
     * Create a new HTTP/2 response instance.
     *
     * @param array<array-key, list<string>|string> $headers
     * @param null|array<array-key, list<string>|string> $trailers
     */
    public function __construct(
        protected int $streamId,
        protected int $statusCode,
        protected array $headers,
        protected ?string $body,
        protected bool $pipeline,
        protected ?int $resetCode = null,
        protected ?array $trailers = null,
        ?bool $hasHeaders = null,
    ) {
        $this->hasHeaders = $hasHeaders ?? ($headers !== [] || ($resetCode === null && $statusCode !== 0));
    }

    /**
     * Get the stream ID.
     */
    public function getStreamId(): int
    {
        return $this->streamId;
    }

    /**
     * Get the HTTP status code.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Get the HTTP/2 error code when the peer resets the stream.
     */
    public function getResetCode(): ?int
    {
        return $this->resetCode;
    }

    /**
     * Determine whether the response event carries a header block.
     */
    public function hasHeaders(): bool
    {
        return $this->hasHeaders;
    }

    /**
     * Get the response headers.
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Get the trailing fields also present in getHeaders(), or null when none were received separately.
     */
    public function getTrailers(): ?array
    {
        return $this->trailers;
    }

    /**
     * Get the response body.
     */
    public function getBody(): ?string
    {
        return $this->body;
    }

    /**
     * Determine whether the response event ends the stream.
     */
    public function isEndStream(): bool
    {
        return ! $this->pipeline;
    }
}
