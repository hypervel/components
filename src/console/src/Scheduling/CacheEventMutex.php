<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Support\Attributes\BootOnly;

class CacheEventMutex implements EventMutex, CacheAware
{
    /**
     * The cache store that should be used.
     */
    public ?string $store = null;

    /**
     * Create a new overlapping strategy.
     *
     * @param CacheFactory $cache the cache repository implementation
     */
    public function __construct(
        public CacheFactory $cache
    ) {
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
        return $this->cache->store($this->store)->lock($event->mutexName(), $event->expiresAt * 60);
    }

    /**
     * Specify the cache store that should be used.
     *
     * Mutates the shared mutex instance for the worker lifetime;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useStore(?string $store): static
    {
        $this->store = $store;

        return $this;
    }
}
