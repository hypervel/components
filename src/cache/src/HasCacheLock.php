<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;

/**
 * @phpstan-require-implements LockProvider
 * @phpstan-require-implements Store
 */
trait HasCacheLock
{
    /**
     * Determine if the store can currently create locks.
     */
    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): CacheLock
    {
        return new CacheLock($this, $name, $seconds, $owner);
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): CacheLock
    {
        return $this->lock($name, 0, $owner);
    }
}
