<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

trait CancelableEvent
{
    public private(set) bool $canceled = false;

    public function cancel(): void
    {
        $this->canceled = true;
    }
}
