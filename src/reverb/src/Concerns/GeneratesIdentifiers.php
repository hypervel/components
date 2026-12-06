<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Concerns;

use function random_int;
use function sprintf;

trait GeneratesIdentifiers
{
    /**
     * Generate a Pusher-compatible socket ID.
     */
    protected function generateId(): string
    {
        return sprintf('%d.%d', random_int(1, 1_000_000_000), random_int(1, 1_000_000_000));
    }
}
