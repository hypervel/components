<?php

declare(strict_types=1);

namespace Hypervel\Coroutine\Exceptions;

use Error;
use Throwable;

/**
 * This coroutine's cancellation, carried through third-party code that catches Exception.
 *
 * A library that retries or replaces every Exception would otherwise retry a canceled
 * call or lose the cancellation. It does not catch an Error, so the failure reaches
 * Hypervel code with the cancellation still in its chain.
 */
class CancellationError extends Error
{
    /**
     * Create a new cancellation error instance.
     */
    public function __construct(Throwable $previous)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}
