<?php

declare(strict_types=1);

namespace Hypervel\Engine\Exceptions;

use Throwable;

class Http2StreamException extends HttpClientException
{
    /**
     * Create a new HTTP/2 stream exception instance.
     */
    public function __construct(
        public readonly Http2StreamFailure $reason,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?int $streamId = null,
    ) {
        $requiresStreamId = match ($reason) {
            Http2StreamFailure::StreamClosed, Http2StreamFailure::Disconnected => true,
            Http2StreamFailure::Draining, Http2StreamFailure::StreamLimitReached => false,
        };

        if ($requiresStreamId && $streamId === null) {
            throw new InvalidArgumentException('An HTTP/2 stream closure or disconnect failure requires a stream identifier.');
        }

        if (! $requiresStreamId && $streamId !== null) {
            throw new InvalidArgumentException('An HTTP/2 admission rejection cannot carry a stream identifier.');
        }

        parent::__construct($message, $code, $previous);
    }
}
