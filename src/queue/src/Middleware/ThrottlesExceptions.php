<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\SafeCaller;
use Throwable;
use UnitEnum;

use function call_user_func;
use function Hypervel\Support\enum_value;
use function is_string;
use function method_exists;

class ThrottlesExceptions
{
    /**
     * The developer specified key that the rate limiter should use.
     */
    protected ?string $key = null;

    /**
     * Indicates whether the throttle key should use the job's UUID.
     */
    protected bool $byJob = false;

    /**
     * The number of minutes to wait before retrying the job after an exception.
     *
     * @var (Closure(Throwable): int)|int
     */
    protected Closure|int $retryAfterMinutes = 0;

    /**
     * The callback that determines if the exception should be reported.
     *
     * @var ?callable
     */
    protected $reportCallback;

    /**
     * The callback that determines if rate limiting should apply.
     *
     * @var ?callable
     */
    protected $whenCallback;

    /**
     * The callbacks that determine if the job should be deleted.
     *
     * @var callable[]
     */
    protected array $deleteWhenCallbacks = [];

    /**
     * The callbacks that determine if the job should be failed.
     *
     * @var callable[]
     */
    protected array $failWhenCallbacks = [];

    /**
     * The prefix of the rate limiter key.
     */
    protected string $prefix = 'hypervel:queue:throttles-exceptions:';

    /**
     * The rate limiter store that should be used.
     */
    protected ?string $storeName = null;

    /**
     * Create a new middleware instance.
     *
     * @param int $maxAttempts the maximum number of attempts allowed before rate limiting applies
     * @param int $decaySeconds the number of seconds until the maximum attempts are reset
     */
    public function __construct(
        protected int $maxAttempts = 10,
        protected int $decaySeconds = 600
    ) {
    }

    /**
     * Process the job.
     *
     * @throws Throwable
     */
    public function handle(mixed $job, callable $next): mixed
    {
        $container = Container::getInstance();
        $limiter = $container->make(RateLimiter::class)->store($this->storeName);
        $policy = new Limit(
            maxAttempts: $this->maxAttempts,
            decaySeconds: $this->decaySeconds,
            key: $this->getKey($job),
        );
        $result = $limiter->inspect($policy);

        if ($result->denied()) {
            return $job->release($result->retryAfter() + 3);
        }

        try {
            $next($job);
        } catch (Throwable $throwable) {
            $queueJob = $job->job ?? null;

            if (Coroutine::causedByCancellation($throwable)
                || $queueJob?->hasFailed() || $queueJob?->isDeletedOrReleased()) {
                throw $throwable;
            }

            if ($this->whenCallback && ! call_user_func($this->whenCallback, $throwable, $limiter)) {
                throw $throwable;
            }

            if ($this->reportCallback && call_user_func($this->reportCallback, $throwable, $limiter)) {
                report($throwable);
            }

            if ($this->shouldDelete($throwable)) {
                return $job->delete();
            }

            if ($this->shouldFail($throwable)) {
                return $job->fail($throwable);
            }

            $result = $limiter->consume($policy);

            return $job->release(
                $result->denied()
                    ? $result->retryAfter() + 3
                    : $this->getTimeUntilNextRetryAfterException($throwable),
            );
        }

        // A failed reset must not cause a successful job to run again.
        $container->make(SafeCaller::class)->call(static fn (): bool => $limiter->clear($policy));

        return null;
    }

    /**
     * Specify a callback that should determine if rate limiting behavior should apply.
     *
     * @return $this
     */
    public function when(callable $callback): static
    {
        $this->whenCallback = $callback;

        return $this;
    }

    /**
     * Add a callback that should determine if the job should be deleted.
     *
     * @return $this
     */
    public function deleteWhen(callable|string $callback): static
    {
        $this->deleteWhenCallbacks[] = is_string($callback)
            ? fn (Throwable $e) => $e instanceof $callback
            : $callback;

        return $this;
    }

    /**
     * Add a callback that should determine if the job should be failed.
     *
     * @return $this
     */
    public function failWhen(callable|string $callback): static
    {
        $this->failWhenCallbacks[] = is_string($callback)
            ? fn (Throwable $e) => $e instanceof $callback
            : $callback;

        return $this;
    }

    /**
     * Determine if the job should be deleted for the given exception.
     */
    protected function shouldDelete(Throwable $throwable): bool
    {
        // Keep this loop to avoid an extra callback per item.
        foreach ($this->deleteWhenCallbacks as $callback) {
            if (call_user_func($callback, $throwable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the job should be failed for the given exception.
     */
    protected function shouldFail(Throwable $throwable): bool
    {
        // Keep this loop to avoid an extra callback per item.
        foreach ($this->failWhenCallbacks as $callback) {
            if (call_user_func($callback, $throwable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set the prefix of the rate limiter key.
     *
     * @return $this
     */
    public function withPrefix(string $prefix): static
    {
        $this->prefix = $prefix;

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
     * Specify the number of minutes a job should be delayed when it is released (before it has reached its max exceptions).
     *
     * @param (Closure(Throwable): int)|int $backoff
     * @return $this
     */
    public function backoff(Closure|int $backoff): static
    {
        $this->retryAfterMinutes = $backoff;

        return $this;
    }

    /**
     * Get the number of seconds that should elapse before the job is retried after an exception.
     */
    protected function getTimeUntilNextRetryAfterException(Throwable $throwable): int
    {
        $backoff = $this->retryAfterMinutes instanceof Closure
            ? ($this->retryAfterMinutes)($throwable)
            : $this->retryAfterMinutes;

        return $backoff * 60;
    }

    /**
     * Get the key associated with the rate limiter.
     */
    protected function getKey(mixed $job): string
    {
        if ($this->key) {
            return $this->prefix . $this->key;
        }

        if ($this->byJob) {
            return $this->prefix . $job->job->uuid();
        }

        $jobName = method_exists($job, 'displayName')
            // @phpstan-ignore method.nonObject (job-specific keys require job instances)
            ? $job->displayName()
            : $job::class;

        return $this->prefix . $jobName;
    }

    /**
     * Set the value that the rate limiter should be keyed by.
     *
     * @return $this
     */
    public function by(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    /**
     * Indicate that the throttle key should use the job's UUID.
     *
     * @return $this
     */
    public function byJob(): static
    {
        $this->byJob = true;

        return $this;
    }

    /**
     * Report exceptions and optionally specify a callback that determines if the exception should be reported.
     *
     * @return $this
     */
    public function report(?callable $callback = null): static
    {
        $this->reportCallback = $callback ?? fn () => true;

        return $this;
    }
}
