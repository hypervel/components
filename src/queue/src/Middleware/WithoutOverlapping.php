<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use DateInterval;
use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueProtocol;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\SafeCaller;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

use function hash;
use function Hypervel\Support\enum_value;
use function is_null;
use function is_object;
use function method_exists;

class WithoutOverlapping
{
    use InteractsWithTime;

    /**
     * The job's unique key used for preventing overlaps.
     */
    public string $key;

    /**
     * The number of seconds before the lock should expire.
     */
    public int $expiresAfter {
        set => $value < 0
            ? throw new InvalidArgumentException('The overlap lock lifetime cannot be negative.')
            : $value;
    }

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
     * Create a new middleware instance.
     *
     * @param int|string|UnitEnum $key the job's unique key used for preventing overlaps
     * @param null|DateTimeInterface|int $releaseAfter the number of seconds before a job should be available again if no lock was acquired
     * @param DateTimeInterface|int $expiresAfter the number of seconds before the lock should expire
     */
    public function __construct(
        UnitEnum|int|string $key = '',
        public DateTimeInterface|int|null $releaseAfter = 0,
        DateTimeInterface|int $expiresAfter = 0
    ) {
        $this->key = (string) enum_value($key);
        $this->expiresAfter = $this->expirySeconds($expiresAfter);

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
        $lock = $container->make(CacheFactory::class)
            ->store($this->storeName)
            ->lock($this->getLockKey($job), $this->expiresAfter);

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
     * Set the delay (in seconds) to release the job back to the queue.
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
     * Set the maximum number of seconds that can elapse before the lock is released.
     *
     * @return $this
     */
    public function expireAfter(DateInterval|DateTimeInterface|int $expiresAfter): static
    {
        $this->expiresAfter = $this->expirySeconds($expiresAfter);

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
