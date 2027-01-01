<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use ArgumentCountError;
use DateTimeInterface;
use Hypervel\Cache\CacheManager;
use Hypervel\Container\Container;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueProtocol;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\SafeCaller;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

use function func_num_args;
use function hash;
use function Hypervel\Support\enum_value;
use function is_null;
use function is_object;
use function method_exists;

class WithoutOverlapping
{
    /**
     * The job's unique key used for preventing overlaps.
     */
    public string $key;

    /**
     * Retry delay in seconds or retry date. Null discards a blocked job.
     */
    public DateTimeInterface|int|null $releaseAfter = 0;

    /**
     * The prefix of the lock key.
     */
    public string $prefix = QueueProtocol::DEFAULT_OVERLAP_LOCK_PREFIX;

    /**
     * Share the key across different jobs.
     */
    public bool $shareKey = false;

    /**
     * Bypass job lock scoping so the overlap lock applies globally.
     */
    public bool $global = false;

    /**
     * The cache store that should hold the lock.
     */
    protected ?string $storeName = null;

    /**
     * Choose a positive lock lifetime longer than the maximum job runtime.
     */
    public function __construct(
        UnitEnum|int|string $key,
        public readonly int $lockSeconds,
    ) {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Pass only the key and lockSeconds. Use releaseAfter() or dontRelease() to control retries.');
        }

        if ($lockSeconds < 1) {
            throw new InvalidArgumentException('The overlap lock lifetime must be positive.');
        }

        $this->key = (string) enum_value($key);

        if ($this->prefix === QueueProtocol::DEFAULT_OVERLAP_LOCK_PREFIX) {
            $this->prefix = Queue::protocol()->overlapLockPrefix;
        }
    }

    /**
     * Process the job.
     */
    public function handle(mixed $job, callable $next): mixed
    {
        $container = Container::getInstance();
        $manager = $container->make(CacheManager::class);
        $cache = $this->storeName === null ? $manager->coordinationStore() : $manager->store($this->storeName);
        $lock = $cache->lock($this->getLockKey($job), $this->lockSeconds);

        if ($lock->get()) {
            try {
                $next($job);
            } catch (Throwable $failure) {
                try {
                    $lock->release();
                } catch (Throwable $releaseFailure) {
                    throw FailureReporter::preferCancellation($failure, $releaseFailure);
                }

                throw $failure;
            }

            // A failed release must not cause a successful job to run again.
            $container->make(SafeCaller::class)->call($lock->release(...));
        } elseif (! is_null($this->releaseAfter)) {
            $job->release($this->releaseAfter);
        }

        return null;
    }

    /**
     * Set the retry delay in seconds or the time to retry when the lock is held.
     *
     * @return $this
     */
    public function releaseAfter(DateTimeInterface|int $releaseAfter): static
    {
        $this->releaseAfter = $releaseAfter;

        return $this;
    }

    /**
     * Do not release the job back to the queue if no lock can be acquired.
     *
     * @return $this
     */
    public function dontRelease(): static
    {
        $this->releaseAfter = null;

        return $this;
    }

    /**
     * Set the prefix of the lock key.
     *
     * @return $this
     */
    public function withPrefix(string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    /**
     * Indicate that the lock key may be shared across jobs belonging to different classes.
     *
     * @return $this
     */
    public function shared(): static
    {
        $this->shareKey = true;

        return $this;
    }

    /**
     * Indicate that the overlap lock should not be scoped by the registered lock scope resolver.
     *
     * @return $this
     */
    public function globally(): static
    {
        $this->global = true;

        return $this;
    }

    /**
     * Specify the cache store that should hold the lock.
     *
     * @return $this
     */
    public function store(UnitEnum|string $store): static
    {
        $this->storeName = (string) enum_value($store);

        return $this;
    }

    /**
     * Get the lock key for the given job.
     */
    public function getLockKey(mixed $job): string
    {
        $scope = ! $this->global && is_object($job)
            ? Queue::resolveJobLockScope($job)
            : null;

        $scopedPrefix = $this->prefix . ($scope !== null ? $scope . ':' : '');

        if ($this->shareKey) {
            return $scopedPrefix . $this->key;
        }

        $jobName = method_exists($job, 'displayName')
            // @phpstan-ignore method.nonObject (job-specific keys require job instances)
            ? hash('xxh128', $job->displayName())
            : $job::class;

        return $scopedPrefix . $jobName . ':' . $this->key;
    }
}
