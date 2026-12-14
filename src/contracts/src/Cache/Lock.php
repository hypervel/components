<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

interface Lock
{
    /**
     * Attempt to acquire the lock.
     */
    public function acquire(): bool;

    /**
     * Attempt to acquire the lock.
     *
     * @template TReturn
     *
     * @param null|(callable(): TReturn) $callback
     * @return ($callback is null ? bool : false|TReturn)
     */
    public function get(?callable $callback = null): mixed;

    /**
     * Attempt to acquire the lock for the given number of seconds.
     *
     * @template TReturn
     *
     * @param null|(callable(): TReturn) $callback
     * @return ($callback is null ? true : TReturn)
     *
     * @throws LockTimeoutException
     */
    public function block(int $seconds, ?callable $callback = null): mixed;

    /**
     * Specify the number of milliseconds to sleep in between blocked lock acquisition attempts.
     *
     * @return $this
     */
    public function betweenBlockedAttemptsSleepFor(int $milliseconds): static;

    /**
     * Release the lock.
     */
    public function release(): bool;

    /**
     * Returns the current owner of the lock.
     */
    public function owner(): string;

    /**
     * Determine if the lock is currently held by any process.
     */
    public function isLocked(): bool;

    /**
     * Determine whether this lock is allowed to release the lock in the driver.
     */
    public function isOwnedByCurrentProcess(): bool;

    /**
     * Determine whether this lock is owned by the given identifier.
     */
    public function isOwnedBy(?string $owner): bool;

    /**
     * Releases this lock in disregard of ownership.
     */
    public function forceRelease(): void;
}
