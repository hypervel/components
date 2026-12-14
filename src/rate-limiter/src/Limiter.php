<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter;

use Closure;
use Hypervel\RateLimiter\Contracts\Store;
use Hypervel\RateLimiter\Exceptions\InvalidRateLimitException;
use Hypervel\Support\CarbonImmutable;
use UnitEnum;

use function count;
use function Hypervel\Support\enum_value;
use function intdiv;
use function microtime;
use function reset;
use function sprintf;

class Limiter
{
    /**
     * Create a new limiter wrapper.
     */
    public function __construct(
        protected Store $store,
        protected KeyResolver $keyResolver,
    ) {
    }

    /**
     * Get the underlying rate limiter store.
     */
    public function getStore(): Store
    {
        return $this->store;
    }

    // One-call decisions replace Laravel's split tooManyAttempts(), hit(),
    // increment(), decrement(), attempts(), resetAttempts(), remaining(),
    // retriesLeft(), availableIn(), cleanRateLimiterKey(), and Limit::fallbackKey() APIs.

    /**
     * Atomically consume capacity from an admission policy.
     */
    public function consume(
        AdmissionPolicy $policy,
        UnitEnum|string|null $limiterName = null,
    ): LimitResult {
        if ($policy instanceof Unlimited) {
            return $this->unlimitedResult();
        }

        $this->validateAdmission($policy);

        return $this->store->consume(
            $this->resolveKey($policy, $limiterName),
            $policy,
        );
    }

    /**
     * Consume a group, returning decisions through the first denied policy.
     *
     * Groups are atomic except on Redis Cluster, where a concurrent denial
     * during consumption may leave earlier policies charged.
     *
     * @param list<AdmissionPolicy> $policies
     * @return list<LimitResult>
     */
    public function consumeMany(array $policies, UnitEnum|string|null $limiterName = null): array
    {
        if (count($policies) === 1) {
            return [$this->consume(reset($policies), $limiterName)];
        }

        $entries = [];

        foreach ($policies as $policy) {
            if (! $policy instanceof Unlimited) {
                $this->validateAdmission($policy);
                $entries[] = ['key' => $this->resolveKey($policy, $limiterName), 'policy' => $policy];
            }
        }

        $decisions = match (count($entries)) {
            0 => [],
            1 => [$this->store->consume($entries[0]['key'], $entries[0]['policy'])],
            default => $this->store->consumeMany($entries),
        };

        $results = [];
        $index = 0;

        foreach ($policies as $policy) {
            $result = $policy instanceof Unlimited ? $this->unlimitedResult() : $decisions[$index++];
            $results[] = $result;

            if ($result->denied()) {
                break;
            }
        }

        return $results;
    }

    /**
     * Atomically extend a cooldown block.
     */
    public function block(
        Cooldown $cooldown,
        int $seconds,
        UnitEnum|string|null $limiterName = null,
    ): CooldownResult {
        if ($seconds < 1 || $seconds > intdiv(AdmissionPolicy::MAX_INTEGER, 1_000_000)) {
            throw new InvalidRateLimitException(
                'The cooldown duration must be a positive representable number of seconds.'
            );
        }

        $durationMicroseconds = $seconds * 1_000_000;
        $this->validateTimeRange($durationMicroseconds);

        return $this->store->block(
            $this->resolveKey($cooldown, $limiterName),
            $durationMicroseconds,
        );
    }

    /**
     * Inspect a policy without mutating its state.
     *
     * @return ($policy is Backoff ? BackoffResult : ($policy is Cooldown ? CooldownResult : LimitResult))
     */
    public function inspect(
        AdmissionPolicy|Backoff|Cooldown $policy,
        UnitEnum|string|null $limiterName = null,
    ): LimitResult|BackoffResult|CooldownResult {
        if ($policy instanceof Unlimited) {
            return $this->unlimitedResult();
        }

        if ($policy instanceof AdmissionPolicy) {
            $this->validateAdmission($policy);
        } elseif ($policy instanceof Backoff) {
            $this->validateTimeRange($policy->resetAfter * 1_000_000);
        }

        return $this->store->inspect(
            $this->resolveKey($policy, $limiterName),
            $policy,
        );
    }

    // Laravel invokes the callback before recording a hit. Hypervel consumes
    // atomically first, so concurrent calls cannot all enter the callback.

    /**
     * Execute a callback when the policy allows it.
     */
    public function attempt(
        AdmissionPolicy $policy,
        Closure $callback,
        UnitEnum|string|null $limiterName = null,
    ): mixed {
        if ($this->consume($policy, $limiterName)->denied()) {
            return false;
        }

        $result = $callback();

        return $result ?? true;
    }

    /**
     * Record a failure against a backoff policy.
     */
    public function recordFailure(
        Backoff $backoff,
        UnitEnum|string|null $limiterName = null,
    ): BackoffResult {
        $this->validateTimeRange($backoff->resetAfter * 1_000_000);

        return $this->store->recordFailure(
            $this->resolveKey($backoff, $limiterName),
            $backoff,
        );
    }

    /**
     * Clear the state for an identically parameterized policy.
     */
    public function clear(
        AdmissionPolicy|Backoff|Cooldown $policy,
        UnitEnum|string|null $limiterName = null,
    ): bool {
        if ($policy instanceof Unlimited) {
            return true;
        }

        return $this->store->clear($this->resolveKey($policy, $limiterName));
    }

    /**
     * Validate admission constraints shared by every store.
     */
    protected function validateAdmission(AdmissionPolicy $policy): void
    {
        $duration = match (true) {
            $policy instanceof Limit => $this->validateFixedWindow($policy),
            $policy instanceof CalendarWindow => $this->validateCalendarWindow($policy),
            $policy instanceof SlidingWindow => $this->validateSlidingWindow($policy),
            $policy instanceof LeakyBucket => $this->validateLeakyBucket($policy),
            default => throw new InvalidRateLimitException(sprintf(
                'Admission policy [%s] is not supported.',
                $policy::class,
            )),
        };

        $this->validateTimeRange($duration);
    }

    /**
     * Validate a fixed-window policy and return its maximum state duration.
     */
    protected function validateFixedWindow(Limit $policy): int
    {
        if ($policy->cost > $policy->maxAttempts) {
            throw new InvalidRateLimitException(
                'The rate limit cost may not exceed the fixed-window capacity.'
            );
        }

        return $policy->decaySeconds * 1_000_000;
    }

    /**
     * Validate a calendar-window policy's capacity.
     *
     * Calendar windows vary in length, so this returns no duration and stores range-check each window's end when they create it.
     */
    protected function validateCalendarWindow(CalendarWindow $policy): int
    {
        if ($policy->cost > $policy->maxAttempts) {
            throw new InvalidRateLimitException(
                'The rate limit cost may not exceed the calendar-window capacity.'
            );
        }

        return 0;
    }

    /**
     * Validate a sliding-window policy and return its maximum state duration.
     */
    protected function validateSlidingWindow(SlidingWindow $policy): int
    {
        if ($policy->cost > $policy->maxAttempts) {
            throw new InvalidRateLimitException(
                'The rate limit cost may not exceed the sliding-window capacity.'
            );
        }

        return $policy->windowSeconds * 2_000_000;
    }

    /**
     * Validate a leaky-bucket policy and return its maximum state duration.
     */
    protected function validateLeakyBucket(LeakyBucket $policy): int
    {
        if ($policy->cost > $policy->burst) {
            throw new InvalidRateLimitException(
                'The rate limit cost may not exceed the leaky-bucket burst capacity.'
            );
        }

        $emission = intdiv($policy->periodMicroseconds, $policy->rate)
            + ($policy->periodMicroseconds % $policy->rate === 0 ? 0 : 1);

        return $emission * $policy->burst;
    }

    /**
     * Ensure current-time arithmetic fits every first-party store.
     */
    protected function validateTimeRange(int $durationMicroseconds): void
    {
        $now = CarbonImmutable::hasTestNow()
            ? (int) CarbonImmutable::now()->getPreciseTimestamp(6)
            : (int) (microtime(true) * 1_000_000);

        if ($now < 0 || $durationMicroseconds < 0
            || $now > AdmissionPolicy::MAX_INTEGER - $durationMicroseconds) {
            throw new InvalidRateLimitException(
                'The rate limiter timestamp exceeds the supported integer range.'
            );
        }
    }

    /**
     * Resolve the physical state key for a policy.
     */
    protected function resolveKey(
        AdmissionPolicy|Backoff|Cooldown $policy,
        UnitEnum|string|null $limiterName,
    ): string {
        if ($limiterName instanceof UnitEnum) {
            $limiterName = (string) enum_value($limiterName);
        }

        return $this->keyResolver->resolve($policy, $limiterName);
    }

    /**
     * Create an unlimited admission result.
     */
    protected function unlimitedResult(): LimitResult
    {
        return new LimitResult(
            true,
            AdmissionPolicy::MAX_INTEGER,
            AdmissionPolicy::MAX_INTEGER,
            0,
            0,
        );
    }
}
