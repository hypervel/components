<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

interface LockProvider
{
    /**
     * Report whether the configured store supports locks, including through wrappers.
     * An outage must never change this answer or redirect a lock to another store.
     */
    public function supportsLocks(): bool;

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock;

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): Lock;
}
