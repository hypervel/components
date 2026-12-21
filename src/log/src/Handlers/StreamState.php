<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers;

/**
 * @internal
 */
final class StreamState
{
    public int $writers = 0;

    /**
     * Track writers for one open file, even after the handler rotates.
     */
    public function __construct(public readonly ?int $inode)
    {
    }
}
