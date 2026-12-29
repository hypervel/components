<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use DateTimeInterface;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Support\Attributes\BootOnly;

class CacheSchedulingMutex implements SchedulingMutex, CacheAware
{
    /**
     * The cache store that should be used.
     */
    public ?string $store = null;

    /**
     * Create a new scheduling strategy.
     *
     * @param CacheFactory $cache the cache factory implementation
     */
    public function __construct(
        public CacheFactory $cache
    ) {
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
        return $this->cache->store($this->store)->lock($event->mutexName() . $time->format('Hi'), 3600);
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
