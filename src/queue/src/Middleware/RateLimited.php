<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\RateLimiter\Unlimited;
use Hypervel\Support\Collection;
use InvalidArgumentException;
use UnitEnum;

use function array_values;
use function Hypervel\Support\enum_value;
use function is_null;

class RateLimited
{
    /**
     * The rate limiter instance.
     */
    protected RateLimiter $limiter;

    /**
     * The name of the rate limiter.
     */
    protected string $limiterName;

    /**
     * The rate limiter store that should be used.
     */
    protected ?string $storeName = null;

    /**
     * The number of seconds before a job should be available again if the limit is exceeded.
     */
    public DateTimeInterface|int|null $releaseAfter = null;

    /**
     * The extra seconds added to the rate limiter's retry delay.
     */
    protected int $releasePadding = 3;

    /**
     * Indicates if the job should be released if the limit is exceeded.
     */
    public bool $shouldRelease = true;

    /**
     * Create a new middleware instance.
     */
    public function __construct(UnitEnum|string $limiterName)
    {
        $this->limiter = Container::getInstance()
            ->make(RateLimiter::class);

        $this->limiterName = (string) enum_value($limiterName);
    }

    /**
     * Process the job.
     */
    public function handle(mixed $job, callable $next): mixed
    {
        if (is_null($limiter = $this->limiter->limiter($this->limiterName))) {
            return $next($job);
        }

        $limiterResponse = $limiter($job);

        if ($limiterResponse instanceof Unlimited) {
            return $next($job);
        }

        return $this->handleJob(
            $job,
            $next,
            Collection::wrap($limiterResponse)->all(),
            $this->limiter->store(
                $this->storeName ?? $this->limiter->limiterStore($this->limiterName)
            ),
        );
    }

    /**
     * Handle a rate limited job.
     *
     * @param array<AdmissionPolicy> $limits
     */
    protected function handleJob(mixed $job, callable $next, array $limits, Limiter $limiter): mixed
    {
        foreach ($limiter->consumeMany(array_values($limits), $this->limiterName) as $result) {
            if ($result->denied()) {
                // An explicit zero delay requests an immediate retry rather than the calculated delay.
                return $this->shouldRelease
                    ? $job->release($this->releaseAfter ?? $result->retryAfter() + $this->releasePadding)
                    : false;
            }
        }

        return $next($job);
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
     * Set the extra seconds added to the rate limiter's retry delay.
     *
     * @return $this
     */
    public function releasePadding(int $seconds): static
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Release padding must not be negative.');
        }

        $this->releasePadding = $seconds;

        return $this;
    }

    /**
     * Do not release the job back to the queue if the limit is exceeded.
     *
     * @return $this
     */
    public function dontRelease(): static
    {
        $this->shouldRelease = false;

        return $this;
    }

    // Hypervel selects Redis through the same store API as every other backend
    // instead of exposing Laravel's Redis-only queue middleware and connection().
    /**
     * Specify the rate limiter store that should be used.
     *
     * @return $this
     */
    public function store(UnitEnum|string $store): static
    {
        $this->storeName = (string) enum_value($store);

        return $this;
    }

    /**
     * Prepare the object for serialization.
     */
    public function __sleep(): array
    {
        return [
            'limiterName',
            'storeName',
            'releaseAfter',
            'releasePadding',
            'shouldRelease',
        ];
    }

    /**
     * Prepare the object after unserialization.
     */
    public function __wakeup(): void
    {
        $this->limiter = Container::getInstance()
            ->make(RateLimiter::class);
    }
}
