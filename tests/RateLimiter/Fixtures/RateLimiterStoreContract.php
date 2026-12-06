<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter\Fixtures;

use Closure;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\CalendarWindow;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\Support\CarbonImmutable;

use function ceil;
use function microtime;
use function usleep;

trait RateLimiterStoreContract
{
    public function testStoreContractConsumesMixedPoliciesTogetherAndSharesScalarState(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $key = $this->rateLimiterStoreContractKey('group');
        $policies = [
            Limit::perMinute(10)->cost(2)->by($key),
            SlidingWindow::perMinute(10)->cost(3)->by($key),
            LeakyBucket::perMinute(1)->burst(10)->cost(4)->by($key),
            CalendarWindow::perMonth(10)->timezone('UTC')->cost(5)->by($key),
        ];

        foreach ($policies as $policy) {
            $limiter->consume($policy->cost(1));
        }

        $results = $limiter->consumeMany($policies);

        $this->assertCount(4, $results);

        foreach ($results as $index => $result) {
            $this->assertTrue($result->allowed());
            $this->assertSame(9 - $policies[$index]->cost, $result->remaining());
            $this->assertSame($result->remaining(), $limiter->inspect($policies[$index])->remaining());
        }
    }

    public function testStoreContractDeniedGroupDoesNotChargeEarlierPolicies(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $key = $this->rateLimiterStoreContractKey('group-denial');
        $global = Limit::perMinute(10)->by($key);
        $tenant = SlidingWindow::perMinute(1)->by($key);
        $later = LeakyBucket::perMinute(1)->by($key);
        $limiter->consume($tenant);
        $limiter->consume($later);

        $results = $limiter->consumeMany([$global, $tenant, $later]);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]->allowed());
        $this->assertSame(10, $results[0]->remaining());
        $this->assertTrue($results[1]->denied());
        $this->assertGreaterThan(0, $results[1]->retryAfter());
        $this->assertSame(10, $limiter->inspect($global)->remaining());
        $this->assertSame(0, $limiter->inspect($global)->resetAfter());
    }

    public function testStoreContractRepeatedKeysConsumeTheCombinedCost(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = Limit::perMinute(10)->by($this->rateLimiterStoreContractKey('group-repeated'));

        $results = $limiter->consumeMany([$policy->cost(2), $policy->cost(3)]);

        $this->assertCount(2, $results);
        $this->assertSame(8, $results[0]->remaining());
        $this->assertSame(5, $results[1]->remaining());
        $this->assertSame(5, $limiter->inspect($policy)->remaining());

        $calendar = CalendarWindow::perMonth(10)
            ->timezone('UTC')
            ->by($this->rateLimiterStoreContractKey('group-repeated-calendar'));

        $results = $limiter->consumeMany([$calendar->cost(2), $calendar->cost(3)]);

        $this->assertCount(2, $results);
        $this->assertSame(8, $results[0]->remaining());
        $this->assertSame(5, $results[1]->remaining());
        $this->assertSame(5, $limiter->inspect($calendar)->remaining());
    }

    public function testStoreContractCalendarWindowsEndAtTheCalendarReset(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = CalendarWindow::perMonth(5)
            ->timezone('UTC')
            ->cost(2)
            ->by($this->rateLimiterStoreContractKey('calendar'));
        $secondsUntilReset = static fn (): int => (int) ceil(
            CarbonImmutable::now('UTC')->startOfMonth()->addMonth()->getTimestamp()
            - CarbonImmutable::now()->getPreciseTimestamp(6) / 1_000_000
        );

        $missing = $limiter->inspect($policy);
        $this->assertTrue($missing->allowed());
        $this->assertSame(5, $missing->limit());
        $this->assertSame(5, $missing->remaining());
        $this->assertSame(0, $missing->resetAfter());

        // Database and Redis stores use their own clocks, so allow for clock differences.
        $accepted = $limiter->consume($policy);
        $this->assertTrue($accepted->allowed());
        $this->assertSame(3, $accepted->remaining());
        $this->assertEqualsWithDelta($secondsUntilReset(), $accepted->resetAfter(), 2);

        $denied = $limiter->consume($policy->cost(4));
        $this->assertTrue($denied->denied());
        $this->assertSame(3, $denied->remaining());
        $this->assertSame($denied->resetAfter(), $denied->retryAfter());
        $this->assertEqualsWithDelta($secondsUntilReset(), $denied->retryAfter(), 2);

        if ($this->advanceRateLimiterStoreContractClock($accepted->resetAfter())) {
            $expired = $limiter->inspect($policy);
            $this->assertSame(5, $expired->remaining());
            $this->assertSame(0, $expired->resetAfter());

            $renewed = $limiter->consume($policy);
            $this->assertSame(3, $renewed->remaining());
            $this->assertSame($secondsUntilReset(), $renewed->resetAfter());
        }

        $this->assertTrue($limiter->clear($policy));
        $this->assertSame(5, $limiter->inspect($policy)->remaining());
    }

    public function testStoreContractFixedWindowDecisionsAreAtomicAndComplete(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $key = $this->rateLimiterStoreContractKey('fixed');
        $policy = Limit::perSecond(5, 5)->cost(2)->by($key);

        $missing = $limiter->inspect($policy);
        $this->assertTrue($missing->allowed());
        $this->assertSame(5, $missing->limit());
        $this->assertSame(5, $missing->remaining());
        $this->assertSame(0, $missing->retryAfter());
        $this->assertSame(0, $missing->resetAfter());

        $accepted = $limiter->consume($policy);
        $this->assertTrue($accepted->allowed());
        $this->assertSame(3, $accepted->remaining());
        $this->assertGreaterThan(0, $accepted->resetAfter());
        $this->assertLessThanOrEqual(5, $accepted->resetAfter());

        $denied = $limiter->consume($policy->cost(4));
        $this->assertTrue($denied->denied());
        $this->assertSame(3, $denied->remaining());
        $this->assertGreaterThan(0, $denied->retryAfter());

        $inspection = $limiter->inspect($policy);
        $this->assertTrue($inspection->allowed());
        $this->assertSame(3, $inspection->remaining());

        $exact = $limiter->consume($policy->cost(3));
        $this->assertTrue($exact->allowed());
        $this->assertSame(0, $exact->remaining());

        $secondDenial = $limiter->consume($policy->cost(1));
        $this->assertTrue($secondDenial->denied());
        $this->assertSame(0, $secondDenial->remaining());
        $this->assertLessThanOrEqual($denied->retryAfter(), $secondDenial->retryAfter());

        $this->assertFalse($limiter->clear(Limit::perSecond(6, 5)->by($key)));
        $this->assertTrue($limiter->clear($policy));
        $this->assertSame(5, $limiter->inspect($policy)->remaining());
    }

    public function testStoreContractFixedWindowExpiresWithoutBeingExtendedByDenials(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = Limit::perSecond(1)->by($this->rateLimiterStoreContractKey('fixed-expiry'));

        $this->assertTrue($limiter->consume($policy)->allowed());
        $this->assertTrue($limiter->consume($policy)->denied());

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $limiter->inspect($policy)->resetAfter() === 0,
            1,
        );

        $expired = $limiter->inspect($policy);
        $this->assertTrue($expired->allowed());
        $this->assertSame(1, $expired->remaining());
    }

    public function testStoreContractSlidingWindowDecisionsAreAtomicAndComplete(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $key = $this->rateLimiterStoreContractKey('sliding');
        $policy = SlidingWindow::perSecond(10, 2)->cost(4)->by($key);

        $missing = $limiter->inspect($policy);
        $this->assertTrue($missing->allowed());
        $this->assertSame(10, $missing->limit());
        $this->assertSame(10, $missing->remaining());
        $this->assertSame(0, $missing->retryAfter());
        $this->assertSame(0, $missing->resetAfter());

        $accepted = $limiter->consume($policy);
        $this->assertTrue($accepted->allowed());
        $this->assertSame(6, $accepted->remaining());
        $this->assertGreaterThan(2, $accepted->resetAfter());
        $this->assertLessThanOrEqual(4, $accepted->resetAfter());

        $this->assertSame(5, $limiter->consume($policy->cost(1))->remaining());

        $denied = $limiter->consume($policy->cost(6));
        $this->assertTrue($denied->denied());
        $this->assertSame(5, $denied->remaining());
        $this->assertGreaterThan(0, $denied->retryAfter());

        $inspection = $limiter->inspect($policy);
        $this->assertTrue($inspection->allowed());
        $this->assertSame(5, $inspection->remaining());

        $this->assertSame(11, $limiter->inspect(SlidingWindow::perSecond(11, 2)->by($key))->remaining());
        $this->assertFalse($limiter->clear(SlidingWindow::perSecond(11, 2)->by($key)));
        $this->assertTrue($limiter->clear($policy));
        $this->assertSame(10, $limiter->inspect($policy)->remaining());
    }

    public function testStoreContractSlidingWindowRecoversAcrossABoundaryAndExpires(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = SlidingWindow::perSecond(10, 2)
            ->cost(6)
            ->by($this->rateLimiterStoreContractKey('sliding-recovery'));

        $this->assertTrue($limiter->consume($policy)->allowed());
        $this->assertTrue($limiter->consume($policy->cost(5))->denied());

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $limiter->inspect($policy->cost(5))->allowed(),
            3,
        );

        $recovered = $limiter->consume($policy->cost(5));
        $this->assertTrue($recovered->allowed());
        $this->assertGreaterThan(0, $recovered->resetAfter());

        $expiring = SlidingWindow::perSecond(1)
            ->by($this->rateLimiterStoreContractKey('sliding-expiry'));
        $this->assertTrue($limiter->consume($expiring)->allowed());

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $limiter->inspect($expiring)->resetAfter() === 0,
            2,
        );

        $expired = $limiter->inspect($expiring);
        $this->assertTrue($expired->allowed());
        $this->assertSame(1, $expired->remaining());
    }

    public function testStoreContractLeakyBucketDenialsDoNotMutateState(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = LeakyBucket::perMinute(2)
            ->burst(3)
            ->by($this->rateLimiterStoreContractKey('leaky-denial'));
        $limiter->clear($policy);

        try {
            $accepted = $limiter->consume($policy->cost(2));
            $this->assertTrue($accepted->allowed());
            $this->assertSame(1, $accepted->remaining());

            $denied = $limiter->consume($policy->cost(2));
            $this->assertTrue($denied->denied());
            $this->assertSame(1, $denied->remaining());
            $this->assertGreaterThan(0, $denied->retryAfter());

            $inspection = $limiter->inspect($policy);
            $this->assertTrue($inspection->allowed());
            $this->assertSame(1, $inspection->remaining());

            $filled = $limiter->consume($policy);
            $this->assertTrue($filled->allowed());
            $this->assertSame(0, $filled->remaining());
        } finally {
            $limiter->clear($policy);
        }
    }

    public function testStoreContractLeakyBucketRecoversToFullCapacity(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = LeakyBucket::perSecond(2)
            ->burst(3)
            ->cost(3)
            ->by($this->rateLimiterStoreContractKey('leaky-recovery'));
        $limiter->clear($policy);

        try {
            $filled = $limiter->consume($policy);
            $this->assertTrue($filled->allowed());
            $this->assertSame(0, $filled->remaining());

            $this->waitForRateLimiterStoreContract(
                static fn (): bool => $limiter->inspect($policy)->remaining() === 3,
                2,
            );

            $full = $limiter->inspect($policy);
            $this->assertTrue($full->allowed());
            $this->assertSame(3, $full->remaining());
            $this->assertSame(0, $full->resetAfter());
        } finally {
            $limiter->clear($policy);
        }
    }

    public function testStoreContractBackoffThresholdDoublingCapClearAndInactivityReset(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $backoff = Backoff::exponential(
            after: 2,
            initialDelay: 1,
            maxDelay: 2,
            resetAfter: 2,
        )->by($this->rateLimiterStoreContractKey('backoff'));

        $missing = $limiter->inspect($backoff);
        $this->assertTrue($missing->allowed());
        $this->assertSame(0, $missing->failures());

        $first = $limiter->recordFailure($backoff);
        $this->assertTrue($first->allowed());
        $this->assertSame(1, $first->failures());

        $threshold = $limiter->recordFailure($backoff);
        $this->assertTrue($threshold->denied());
        $this->assertSame(2, $threshold->failures());
        $this->assertSame(1, $threshold->retryAfter());

        $doubled = $limiter->recordFailure($backoff);
        $this->assertSame(3, $doubled->failures());
        $this->assertSame(2, $doubled->retryAfter());

        $capped = $limiter->recordFailure($backoff);
        $this->assertSame(4, $capped->failures());
        $this->assertSame(2, $capped->retryAfter());

        $this->assertTrue($limiter->clear($backoff));
        $this->assertSame(0, $limiter->inspect($backoff)->failures());

        $inactivity = $backoff->by($this->rateLimiterStoreContractKey('backoff-inactivity'));
        $this->assertSame(1, $limiter->recordFailure($inactivity)->failures());

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $limiter->inspect($inactivity)->failures() === 0,
            2,
        );

        $this->assertTrue($limiter->inspect($inactivity)->allowed());
    }

    public function testStoreContractCooldownExtendsWithoutShorteningAndExpires(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $cooldown = Cooldown::for($this->rateLimiterStoreContractKey('cooldown'));

        $missing = $limiter->inspect($cooldown);
        $this->assertTrue($missing->allowed());
        $this->assertSame(0, $missing->retryAfter());

        $initial = $limiter->block($cooldown, 2);
        $this->assertTrue($initial->denied());
        $this->assertSame(2, $initial->retryAfter());

        $shorter = $limiter->block($cooldown, 1);
        $this->assertTrue($shorter->denied());
        $this->assertSame(2, $shorter->retryAfter());

        $longer = $limiter->block($cooldown, 3);
        $this->assertTrue($longer->denied());
        $this->assertSame(3, $longer->retryAfter());

        $this->assertTrue($limiter->clear($cooldown));
        $this->assertTrue($limiter->inspect($cooldown)->allowed());

        $limiter->block($cooldown, 1);

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $limiter->inspect($cooldown)->allowed(),
            1,
        );

        $this->assertSame(0, $limiter->inspect($cooldown)->retryAfter());
    }

    abstract protected function rateLimiterStoreContract(): Limiter;

    /**
     * Advance a deterministic store clock and return whether time was advanced.
     */
    protected function advanceRateLimiterStoreContractClock(int $seconds): bool
    {
        return false;
    }

    /**
     * Wait until a backend-time condition becomes true.
     */
    protected function waitForRateLimiterStoreContract(Closure $condition, int $seconds): void
    {
        if ($this->advanceRateLimiterStoreContractClock($seconds)) {
            $this->assertTrue($condition());

            return;
        }

        $deadline = microtime(true) + $seconds + 2;

        do {
            if ($condition()) {
                $this->addToAssertionCount(1);

                return;
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        $this->fail('The rate limiter state did not expire before the test deadline.');
    }

    /**
     * Create a unique logical key for a contract case.
     */
    protected function rateLimiterStoreContractKey(string $suffix): string
    {
        return static::class . ':' . $suffix;
    }
}
