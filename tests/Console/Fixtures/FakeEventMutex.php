<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Fixtures;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Contracts\Cache\Lock;

class FakeEventMutex implements EventMutex
{
    /**
     * Attempt to obtain an event mutex.
     */
    public function acquire(Event $event): ?Lock
    {
        return null;
    }

    /**
     * Determine if an event mutex exists.
     */
    public function exists(Event $event): bool
    {
        return false;
    }

    /**
     * Clear an event mutex.
     */
    public function forceRelease(Event $event): void
    {
    }
}
