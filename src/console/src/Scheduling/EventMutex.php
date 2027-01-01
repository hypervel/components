<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Lock;

final readonly class EventMutex
{
    public function __construct(private CacheManager $cache)
    {
    }

    public function acquire(Event $event): ?Lock
    {
        $lock = $this->lock($event);

        return $lock->acquire() ? $lock : null;
    }

    public function exists(Event $event): bool
    {
        return $this->lock($event)->isLocked();
    }

    public function forceRelease(Event $event): void
    {
        $this->lock($event)->forceRelease();
    }

    private function lock(Event $event): Lock
    {
        return $this->cache->coordinationStore()->lock($event->mutexName(), $event->expiresAt * 60);
    }
}
