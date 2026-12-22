<?php

declare(strict_types=1);

namespace Hypervel\Ai\Responses;

use Hypervel\Ai\Responses\Concerns\HasQueuedResponseCallbacks;
use Hypervel\Foundation\Bus\PendingDispatch;

/**
 * @mixin PendingDispatch
 */
class QueuedTranscriptionResponse
{
    use HasQueuedResponseCallbacks;

    /**
     * Create a queued transcription response.
     */
    public function __construct(public PendingDispatch $dispatchable)
    {
    }

    /**
     * Proxy missing method calls to the pending dispatch instance.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->dispatchable->{$method}(...$arguments);
    }
}
