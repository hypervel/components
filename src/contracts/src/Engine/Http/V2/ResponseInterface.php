<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Http\V2;

interface ResponseInterface
{
    /**
     * Get the stream ID.
     */
    public function getStreamId(): int;

    /**
     * Get the response status code.
     */
    public function getStatusCode(): int;

    /**
     * Get the HTTP/2 error code when the peer resets the stream.
     */
    public function getResetCode(): ?int;

    /**
     * Get the response headers.
     *
     * @return array<string, list<string>|string>
     */
    public function getHeaders(): array;

    /**
     * Get the trailing fields also present in getHeaders(), or null when none were received separately.
     *
     * @return null|array<string, list<string>|string>
     */
    public function getTrailers(): ?array;

    /**
     * Get the response body.
     */
    public function getBody(): ?string;

    /**
     * Determine whether the response event ends the stream.
     */
    public function isEndStream(): bool;
}
