<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

interface LockProvider
{
    /**
     * Determine if the store can currently create locks.
     *
     * Composite stores and repositories may implement this interface while
     * delegating to a layer that cannot create locks; this probe reports
     * the real capability.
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
