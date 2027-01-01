<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Queue\Attributes\UniqueFor;
use Hypervel\Queue\Queue;
use Hypervel\Support\Traits\ReadsClassAttributes;
use InvalidArgumentException;

use function hash;
use function method_exists;

class UniqueLock
{
    use ReadsClassAttributes;

    public function __construct(
        private readonly CacheManager $cache,
        private readonly ?string $connection = null,
    ) {
    }

    /**
     * Attempt to acquire a lock for the given job.
     */
    public function acquire(object $job): bool
    {
        [$uniqueFor, $cache, $key, $supportsOwnership] = $this->resolveLockValues($job);

        return $this->acquireResolvedLock(
            $job,
            $cache,
            $key,
            $uniqueFor,
            $supportsOwnership,
        ) !== false;
    }

    /**
     * Attempt to acquire and register a lock owned by a dispatch operation.
     */
    public function acquireForDispatch(object $job): bool
    {
        [$uniqueFor, $cache, $key, $supportsOwnership] = $this->resolveLockValues($job);
        $cacheStore = $cache->getName();
        $releaseContext = DispatchLockContext::captureReleaseContext();

        $owner = $this->acquireResolvedLock(
            $job,
            $cache,
            $key,
            $uniqueFor,
            $supportsOwnership,
            captureOwner: true,
        );

        if ($owner === false) {
            return false;
        }

        DispatchLockContext::registerUnique($job, $cache, $cacheStore, $key, $owner, $releaseContext);

        return true;
    }

    /**
     * Resolve the values needed to acquire a unique lock.
     *
     * @return array{int, Cache, string, bool}
     */
    protected function resolveLockValues(object $job): array
    {
        $uniqueFor = method_exists($job, 'uniqueFor')
            ? ($job->uniqueFor() ?? 0)
            : ($this->getAttributeValue($job, UniqueFor::class, 'uniqueFor') ?? 0);

        if ($uniqueFor < 0) {
            throw new InvalidArgumentException('The unique job lock lifetime cannot be negative.');
        }

        $cache = self::resolveCache($this->cache, $job);

        return [
            $uniqueFor,
            $cache,
            static::getKeyForConnection($job, $this->connection),
            $cache->supportsLocks(),
        ];
    }

    /** @internal */
    public static function resolveCache(CacheManager $manager, object $job): Cache
    {
        $cache = method_exists($job, 'uniqueVia') ? $job->uniqueVia() : null;

        return $cache ?? $manager->coordinationStore();
    }

    /**
     * Acquire a unique lock using resolved values.
     *
     * @return false|string false when the lock was not acquired, otherwise its owner or an empty string when no owner was captured
     */
    protected function acquireResolvedLock(
        object $job,
        Cache $cache,
        string $key,
        int $uniqueFor,
        bool $supportsOwnership,
        bool $captureOwner = false,
    ): false|string {
        $lock = $cache->lock($key, $uniqueFor);

        if (! $lock->get()) {
            return false;
        }

        $usesQueueable = isset(class_uses_recursive($job)[Queueable::class]);
        // Dispatch cleanup needs an owner even when the job cannot carry Queueable state.
        $owner = $supportsOwnership && ($captureOwner || $usesQueueable)
            ? $lock->owner()
            : '';

        if ($usesQueueable && $supportsOwnership) {
            // @phpstan-ignore property.notFound (the check above confirms the job uses the Queueable trait)
            $job->uniqueLockOwner = $owner;
        }

        return $owner;
    }

    /**
     * Release the lock for the given job.
     *
     * @param string $owner the captured lock owner for a job without Queueable state
     */
    public function release(object $job, bool $onlyOwned = false, string $owner = ''): void
    {
        $cache = self::resolveCache($this->cache, $job);

        $owner = isset(class_uses_recursive($job)[Queueable::class])
            // @phpstan-ignore property.notFound (the check above confirms the job uses the Queueable trait)
            ? $job->uniqueLockOwner
            : $owner;

        if ($owner === '' && $onlyOwned) {
            return;
        }

        static::releaseOwned($cache, static::getKeyForConnection($job, $this->connection), $owner);
    }

    /**
     * Release a unique lock from already-resolved provenance.
     *
     * @internal
     */
    public static function releaseOwned(Cache $cache, string $key, string $owner = ''): void
    {
        if ($owner !== '') {
            if ($cache->supportsLocks()) {
                $cache->restoreLock($key, $owner)->release();
            }

            return;
        }

        $cache->lock($key)->forceRelease();
    }

    /**
     * Generate the lock key for the given job.
     */
    public static function getKey(object $job): string
    {
        return static::getKeyForConnection($job, null);
    }

    /**
     * Generate the lock key for the given job and resolved queue connection.
     */
    public static function getKeyForConnection(object $job, ?string $connection): string
    {
        $uniqueId = method_exists($job, 'uniqueId')
            ? $job->uniqueId()
            : ($job->uniqueId ?? '');

        $jobName = method_exists($job, 'displayName')
            ? hash('xxh128', $job->displayName())
            : $job::class;

        $scope = Queue::resolveJobLockScope($job, $connection);

        return Queue::protocol()->uniqueLockPrefix
            . ($scope !== null ? $scope . ':' : '')
            . $jobName . ':' . $uniqueId;
    }
}
