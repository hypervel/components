<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Closure;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOnly;
use Throwable;
use WeakMap;

use function array_merge;
use function compact;

/**
 * Track dispatch lock ownership until a queue accepts the job.
 *
 * @phpstan-type UniqueMetadata array{
 *     laravel_unique_job_cache_store: null|string,
 *     laravel_unique_job_key: string,
 *     laravel_unique_job_lock_owner: string
 * }
 * @phpstan-type DebounceMetadata array{
 *     hypervel_debounced_job_cache_store: null|string,
 *     hypervel_debounced_job_key: string
 * }
 * @phpstan-type PayloadMetadata array<string, null|string>
 * @phpstan-type LockProvenance array{cache: Cache, key: string, owner: string}
 * @phpstan-type LockRecord array{
 *     metadata: null|PayloadMetadata,
 *     unique: null|LockProvenance,
 *     debounce: null|LockProvenance,
 *     releaseContext: null|Closure(Closure(): void): void,
 *     delegated: bool
 * }
 * @phpstan-type LockSnapshot array{
 *     unique: null|LockProvenance,
 *     debounce: null|LockProvenance,
 *     releaseContext: null|Closure(Closure(): void): void
 * }
 */
class DispatchLockContext
{
    /**
     * The lock records owned by live dispatch operations.
     *
     * @var null|WeakMap<object, LockRecord>
     */
    protected static ?WeakMap $records = null;

    /**
     * The callbacks that capture context before dispatch lock acquisition.
     *
     * @var list<Closure(): (null|Closure(Closure(): void): void)>
     */
    protected static array $releaseContextCallbacks = [];

    /**
     * Register a callback that captures the context needed for deferred lock release.
     *
     * Callbacks persist for the worker lifetime and affect subsequent dispatches. Return a
     * wrapper that invokes the release operation once and restores the previous context in
     * finally, or null when no context is needed. The first wrapper is outermost. Passing
     * null clears registrations; capture runs before acquiring a lock.
     *
     * @param null|callable(): (null|Closure(Closure(): void): void) $callback
     */
    #[BootOnly]
    public static function captureReleaseContextUsing(?callable $callback): void
    {
        if ($callback === null) {
            static::$releaseContextCallbacks = [];

            return;
        }

        static::$releaseContextCallbacks[] = $callback(...);
    }

    /**
     * Capture and compose the current release context.
     *
     * @internal
     *
     * @return null|Closure(Closure(): void): void
     */
    public static function captureReleaseContext(): ?Closure
    {
        $context = null;

        foreach (static::$releaseContextCallbacks as $callback) {
            if (($wrapper = $callback()) === null) {
                continue;
            }

            if ($context === null) {
                $context = $wrapper;

                continue;
            }

            $outer = $context;
            $context = static function (Closure $release) use ($outer, $wrapper): void {
                $outer(static function () use ($wrapper, $release): void {
                    $wrapper($release);
                });
            };
        }

        return $context;
    }

    /**
     * Register an acquired unique lock.
     *
     * @internal
     *
     * @param null|Closure(Closure(): void): void $releaseContext
     */
    public static function registerUnique(
        object $job,
        Cache $cache,
        ?string $cacheStore,
        string $key,
        string $owner,
        ?Closure $releaseContext = null,
    ): void {
        /** @var WeakMap<object, LockRecord> $records */
        $records = static::$records ??= new WeakMap;
        $record = $records[$job] ?? static::newRecord();

        // Uses Laravel's keys for cross-framework queue interoperability.
        $record['metadata'] = array_merge($record['metadata'] ?? [], [
            'laravel_unique_job_cache_store' => $cacheStore,
            'laravel_unique_job_key' => $key,
            'laravel_unique_job_lock_owner' => $owner,
        ]);
        $record['unique'] = compact('cache', 'key', 'owner');
        $record['releaseContext'] = $releaseContext;
        $records[$job] = $record;
    }

    /**
     * Register an acquired debounce lock.
     *
     * @internal
     *
     * @param null|Closure(Closure(): void): void $releaseContext
     */
    public static function registerDebounce(
        object $job,
        Cache $cache,
        ?string $cacheStore,
        string $key,
        string $owner,
        ?Closure $releaseContext = null,
    ): void {
        /** @var WeakMap<object, LockRecord> $records */
        $records = static::$records ??= new WeakMap;
        $record = $records[$job] ?? static::newRecord();
        $record['metadata'] = array_merge($record['metadata'] ?? [], [
            'hypervel_debounced_job_cache_store' => $cacheStore,
            'hypervel_debounced_job_key' => $key,
        ]);
        $record['debounce'] = compact('cache', 'key', 'owner');
        $record['releaseContext'] = $releaseContext;
        $records[$job] = $record;
    }

    /**
     * Peek at hidden dispatch-lock payload metadata.
     *
     * @internal
     *
     * @return null|PayloadMetadata
     */
    public static function peekPayloadMetadata(object $job): ?array
    {
        return static::record($job)['metadata'] ?? null;
    }

    /**
     * Determine whether a dispatch owns any locks.
     *
     * @internal
     */
    public static function has(object $job): bool
    {
        return static::record($job) !== null;
    }

    /**
     * Delegate a dispatch's lock ownership to a registered callback.
     *
     * @internal
     */
    public static function delegate(object $job): bool
    {
        return static::setDelegated($job, true);
    }

    /**
     * Claim lock ownership in a delegated callback.
     *
     * @internal
     */
    public static function claim(object $job): bool
    {
        return static::setDelegated($job, false);
    }

    /**
     * Mark a dispatch as accepted by a queue.
     *
     * @internal
     */
    public static function accept(object $job): void
    {
        $records = static::$records;

        if ($records !== null) {
            unset($records[$job]);
        }
    }

    /**
     * Release locks still owned by a dispatch.
     *
     * @internal
     */
    public static function release(object $job): void
    {
        $records = static::$records;

        if ($records === null || ! isset($records[$job])) {
            return;
        }

        $record = $records[$job];

        if ($record['delegated']) {
            return;
        }

        unset($records[$job]);

        static::releaseSnapshot([
            'unique' => $record['unique'],
            'debounce' => $record['debounce'],
            'releaseContext' => $record['releaseContext'],
        ]);
    }

    /**
     * Take an independent release snapshot before accepting a dispatch.
     *
     * @internal
     *
     * @return null|LockSnapshot
     */
    public static function snapshot(object $job): ?array
    {
        $record = static::record($job);

        if ($record === null || $record['delegated']) {
            return null;
        }

        return [
            'unique' => $record['unique'],
            'debounce' => $record['debounce'],
            'releaseContext' => $record['releaseContext'],
        ];
    }

    /**
     * Release locks from an independent dispatch snapshot.
     *
     * @internal
     *
     * @param LockSnapshot $snapshot
     */
    public static function releaseSnapshot(array $snapshot): void
    {
        if ($snapshot['releaseContext'] !== null) {
            $snapshot['releaseContext'](static function () use ($snapshot): void {
                static::releaseLocks($snapshot);
            });

            return;
        }

        static::releaseLocks($snapshot);
    }

    /**
     * Release both owned locks even if one cleanup fails.
     *
     * @param LockSnapshot $snapshot
     */
    protected static function releaseLocks(array $snapshot): void
    {
        $exception = null;

        try {
            if ($snapshot['unique'] !== null) {
                UniqueLock::releaseOwned(
                    $snapshot['unique']['cache'],
                    $snapshot['unique']['key'],
                    $snapshot['unique']['owner'],
                );
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            if ($snapshot['debounce'] !== null) {
                DebounceLock::releaseOwned(
                    $snapshot['debounce']['cache'],
                    $snapshot['debounce']['key'],
                    $snapshot['debounce']['owner'],
                );
            }
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Get a dispatch's current lock record.
     *
     * @return null|LockRecord
     */
    protected static function record(object $job): ?array
    {
        if (static::$records === null || ! isset(static::$records[$job])) {
            return null;
        }

        return static::$records[$job];
    }

    /**
     * Set whether a dispatch's lock ownership has been delegated.
     */
    protected static function setDelegated(object $job, bool $delegated): bool
    {
        $records = static::$records;

        if ($records === null || ! isset($records[$job])) {
            return false;
        }

        $record = $records[$job];
        $record['delegated'] = $delegated;
        $records[$job] = $record;

        return true;
    }

    /**
     * Create an empty dispatch lock record.
     *
     * @return LockRecord
     */
    protected static function newRecord(): array
    {
        return [
            'metadata' => null,
            'unique' => null,
            'debounce' => null,
            'releaseContext' => null,
            'delegated' => false,
        ];
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$records = null;
        static::$releaseContextCallbacks = [];
    }
}
