<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use DateTimeInterface;
use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Lock;

final readonly class SchedulingMutex
{
    public function __construct(private CacheManager $cache)
    {
    }

    public function create(Event $event, DateTimeInterface $time): bool
    {
        return $this->lock($event, $time)->acquire();
    }

    public function exists(Event $event, DateTimeInterface $time): bool
    {
        return $this->lock($event, $time)->isLocked();
    }

    private function lock(Event $event, DateTimeInterface $time): Lock
    {
        return $this->cache->coordinationStore()->lock($event->mutexName() . $time->format('Hi'), 3600);
    }
}
