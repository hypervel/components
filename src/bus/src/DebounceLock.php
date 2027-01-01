<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Queue;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ReadsClassAttributes;
use Throwable;

use function hash;
use function max;
use function method_exists;

class DebounceLock
{
    use ReadsClassAttributes;

    public function __construct(
        private readonly CacheManager $cache,
        private readonly ?string $connection = null,
    ) {
    }

    /**
     * Store a debounce owner token for the given job.
     *
     * Overwrites any existing token, implementing last-writer-wins semantics.
     *
     * @return array{owner: string, maxWaitExceeded: bool}
     */
    public function acquire(object $job, ?int $debounceFor = null, ?int $maxWait = null): array
    {
        [$cache, $key, $ttl, $maxWait] = $this->resolveLockValues($job, $debounceFor, $maxWait);

        return $this->acquireResolvedLock($cache, $key, $ttl, $maxWait);
    }

    /**
     * Store and register a debounce owner token for a dispatch operation.
     *
     * @return array{owner: string, maxWaitExceeded: bool}
     */
    public function acquireForDispatch(object $job, ?int $debounceFor = null, ?int $maxWait = null): array
    {
        [$cache, $key, $ttl, $maxWait] = $this->resolveLockValues($job, $debounceFor, $maxWait);
        $releaseContext = DispatchLockContext::captureReleaseContext();
        $result = $this->acquireResolvedLock($cache, $key, $ttl, $maxWait);

        if (isset(class_uses_recursive($job)[Queueable::class])) {
            // @phpstan-ignore property.notFound (the check above confirms the job uses the Queueable trait)
            $job->debounceOwner = $result['owner'];
        }

        DispatchLockContext::registerDebounce($job, $cache, $key, $result['owner'], $releaseContext);

        return $result;
    }

    /**
     * Resolve the values needed to acquire a debounce lock.
     *
     * @return array{Cache, string, int, null|int}
     */
    protected function resolveLockValues(object $job, ?int $debounceFor, ?int $maxWait): array
    {
        $cache = $this->resolveCache($job);
        $debounceDelay = $debounceFor ?? $this->getDebounceDelay($job) ?? 0;
        $maxWait ??= $this->getMaxDebounceWait($job);
        $ttl = max($debounceDelay * 10, 300, $maxWait !== null ? $maxWait + max($debounceDelay, 1) : 0);

        return [
            $cache,
            static::getKeyForConnection($job, $this->connection),
            $ttl,
            $maxWait,
        ];
    }

    /**
     * Store a debounce owner token using resolved values.
     *
     * @return array{owner: string, maxWaitExceeded: bool}
     */
    protected function acquireResolvedLock(Cache $cache, string $key, int $ttl, ?int $maxWait): array
    {
        $cache->put($key, $owner = Str::random(40), $ttl);

        try {
            $maxWaitExceeded = $this->maxWaitExceeded($cache, $key, $ttl, $maxWait);
        } catch (Throwable $exception) {
            try {
                static::releaseOwned($cache, $key, $owner);
            } catch (Throwable $cleanupException) {
                throw Coroutine::preferCancellation($exception, $cleanupException);
            }

            throw $exception;
        }

        return [
            'owner' => $owner,
            'maxWaitExceeded' => $maxWaitExceeded,
        ];
    }

    /**
     * Determine if the maximum debounce wait time has been exceeded.
     */
    protected function maxWaitExceeded(Cache $cache, string $key, int $ttl, ?int $maxWait): bool
    {
        if ($maxWait === null) {
            return false;
        }

        $timestampKey = $key . ':first_dispatched_at';
        $firstDispatchedAt = self::read($cache, $timestampKey);

        if ($firstDispatchedAt === null) {
            $cache->add($timestampKey, CarbonImmutable::now()->getTimestamp(), $ttl);

            return false;
        }

        $elapsed = CarbonImmutable::now()->getTimestamp() - $firstDispatchedAt;

        if ($elapsed >= $maxWait) {
            $cache->forget($timestampKey);

            return true;
        }

        return false;
    }

    private static function read(Cache $cache, string $key): mixed
    {
        return $cache instanceof AuthoritativeRawReadable
            ? $cache->getAuthoritativeRaw($key)
            : $cache->get($key);
    }

    /**
     * Get the current owner for the given job.
     */
    public function getCurrentOwner(object $job): ?string
    {
        /** @var null|string $owner */
        $owner = self::read($this->resolveCache($job), static::getKeyForConnection($job, $this->connection));

        return $owner;
    }

    /**
     * Remove the debounce token for the given job.
     */
    public function release(object $job, string $owner = ''): void
    {
        $cache = $this->resolveCache($job);

        static::releaseOwned($cache, static::getKeyForConnection($job, $this->connection), $owner);
    }

    /**
     * Remove the maximum wait timestamp for the given job.
     */
    public function releaseMaxWait(object $job): void
    {
        $this->resolveCache($job)->forget(static::getKeyForConnection($job, $this->connection) . ':first_dispatched_at');
    }

    /**
     * Release a debounce lock from already-resolved provenance.
     *
     * @internal
     */
    public static function releaseOwned(Cache $cache, string $key, string $owner = ''): void
    {
        if ($owner !== '' && self::read($cache, $key) !== $owner) {
            return;
        }

        $exception = null;

        try {
            $cache->forget($key);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            $cache->forget($key . ':first_dispatched_at');
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Get the debounce delay for the given job.
     */
    public function getDebounceDelay(object $job): ?int
    {
        return $this->getAttributeValue($job, DebounceFor::class, 'debounceFor');
    }

    /**
     * Get the maximum debounce wait time for the given job.
     */
    public function getMaxDebounceWait(object $job): ?int
    {
        return $job->debounceMaxWait
            ?? $this->getAttributeInstance($job, DebounceFor::class)?->maxWait;
    }

    /**
     * Generate the cache key for the given job.
     */
    public static function getKey(object $job): string
    {
        return static::getKeyForConnection($job, null);
    }

    /**
     * Generate the cache key for the given job and resolved queue connection.
     */
    public static function getKeyForConnection(object $job, ?string $connection): string
    {
        $debounceId = method_exists($job, 'debounceId')
            ? $job->debounceId()
            : ($job->debounceId ?? '');

        $jobName = method_exists($job, 'displayName')
            ? hash('xxh128', $job->displayName())
            : $job::class;

        $scope = Queue::resolveJobLockScope($job, $connection);

        return Queue::protocol()->debounceLockPrefix
            . ($scope !== null ? $scope . ':' : '')
            . $jobName . ':' . $debounceId;
    }

    /**
     * Resolve the cache store for the given job.
     */
    protected function resolveCache(object $job): Cache
    {
        $cache = method_exists($job, 'debounceVia') ? $job->debounceVia() : null;

        return $cache ?? $this->cache->coordinationStore();
    }
}
