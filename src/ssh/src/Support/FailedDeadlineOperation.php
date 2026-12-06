<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use Throwable;

class FailedDeadlineOperation
{
    public function __construct(
        protected Throwable $throwable,
    ) {
    }

    /**
     * Get the thrown exception.
     */
    public function throwable(): Throwable
    {
        return $this->throwable;
    }
}
