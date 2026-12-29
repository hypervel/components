<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Contracts\Cache\Lock;

interface CommandMutex
{
    /** Returns null if another run holds the lock. */
    public function acquire(Command $command): ?Lock;

    public function exists(Command $command): bool;

    /** Clear the lock regardless of ownership. */
    public function forceRelease(Command $command): void;
}
