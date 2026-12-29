<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Carbon\CarbonInterval;
use Hypervel\Contracts\Cache\Factory as Cache;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\InteractsWithTime;

use function method_exists;

class CacheCommandMutex implements CommandMutex
{
    use InteractsWithTime;

    /**
     * The cache store that should be used.
     */
    public ?string $store = null;

    public function __construct(
        public Cache $cache
    ) {
    }

    public function acquire(Command $command): ?Lock
    {
        $expiresAt = method_exists($command, 'isolationLockExpiresAt')
            ? $command->isolationLockExpiresAt()
            : CarbonInterval::hour();

        $lock = $this->lock($command, $this->secondsUntil($expiresAt));

        return $lock->acquire() ? $lock : null;
    }

    public function exists(Command $command): bool
    {
        return $this->lock($command)->isLocked();
    }

    public function forceRelease(Command $command): void
    {
        $this->lock($command)->forceRelease();
    }

    private function lock(Command $command, int $seconds = 0): Lock
    {
        return $this->cache->store($this->store)->lock($this->commandMutexName($command), $seconds);
    }

    /**
     * Get the isolatable command mutex name.
     */
    protected function commandMutexName(Command $command): string
    {
        $baseName = 'framework' . DIRECTORY_SEPARATOR . 'command-' . $command->getName();

        return method_exists($command, 'isolatableId')
            ? $baseName . '-' . $command->isolatableId()
            : $baseName;
    }

    /**
     * Specify the cache store that should be used.
     *
     * Mutates the shared command mutex instance for the worker lifetime;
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
