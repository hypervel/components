<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Hypervel\Contracts\Cache\Lock;

interface EventMutex
{
    /** Returns null if another run holds the lock. */
    public function acquire(Event $event): ?Lock;

    public function exists(Event $event): bool;

    /** Clear the lock regardless of ownership. */
    public function forceRelease(Event $event): void;
}
