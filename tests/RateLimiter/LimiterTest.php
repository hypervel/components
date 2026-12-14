<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter;

use Closure;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\BackoffResult;
use Hypervel\RateLimiter\CalendarWindow;
use Hypervel\RateLimiter\Contracts\Store;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\CooldownResult;
use Hypervel\RateLimiter\Exceptions\InvalidRateLimitException;
use Hypervel\RateLimiter\KeyResolver;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\LimitResult;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\RateLimiter\WorkerArrayStore;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use RuntimeException;

use function array_map;
use function intdiv;

class LimiterTest extends TestCase
{
    public function testUnlimitedPoliciesNeverAccessTheStore(): void
    {
        $store = new LimiterCountingStore;
        $limiter = new Limiter($store, new KeyResolver('app', static fn (): ?string => null));
        $policy = Limit::none();

        $this->assertTrue($limiter->consume($policy)->allowed());
        $this->assertTrue($limiter->inspect($policy)->allowed());
        $this->assertTrue($limiter->clear($policy));
        $this->assertSame('executed', $limiter->attempt($policy, static fn (): string => 'executed'));
        $this->assertSame([], $limiter->consumeMany([]));
        $this->assertCount(2, $limiter->consumeMany([$policy, $policy]));
        $this->assertSame(0, $store->calls);
        $this->assertSame(0, $store->groupCalls);
    }

    public function testGroupUsesOneScalarCallForOneLimitedPolicy(): void
    {
        $store = new LimiterCountingStore;
        $limiter = new Limiter($store, new KeyResolver('app', static fn (): ?string => null));

        $results = $limiter->consumeMany([Limit::none(), Limit::perMinute(1), Limit::none()]);

        $this->assertCount(3, $results);
        $this->assertSame(0, $results[1]->remaining());
        $this->assertSame(1, $store->calls);
        $this->assertSame(0, $store->groupCalls);

        $limiter->consumeMany([Limit::perMinute(1)]);
        $this->assertSame(2, $store->calls);
        $this->assertSame(0, $store->groupCalls);

        $limiter->consumeMany([Limit::perMinute(1), Limit::perMinute(2)]);
        $this->assertSame(2, $store->calls);
        $this->assertSame(1, $store->groupCalls);
    }

    public function testGroupPreservesUnlimitedPositionsAndTheLimiterNameOnDenial(): void
    {
        $limiter = new Limiter(new WorkerArrayStore, new KeyResolver('app', static fn (): ?string => null));
        $policy = Limit::perMinute(1);
        $limiter->consume($policy, 'api');

        $results = $limiter->consumeMany([
            Limit::none(), $policy, Limit::perMinute(1)->by('secondary'), Limit::none(),
        ], 'api');

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]->allowed());
        $this->assertTrue($results[1]->denied());
        $this->assertTrue($limiter->consumeMany([$policy], 'other')[0]->allowed());
    }

    public function testGroupValidatesEveryPolicyBeforeChargingAnyCapacity(): void
    {
        $limiter = new Limiter(new WorkerArrayStore, new KeyResolver('app', static fn (): ?string => null));
        $policy = Limit::perMinute(1);

        try {
            $limiter->consumeMany([$policy, $policy->cost(2)]);
            $this->fail('Expected an invalid rate limit exception.');
        } catch (InvalidRateLimitException) {
            $this->assertSame(1, $limiter->inspect($policy)->remaining());
        }
    }

    public function testCrossFieldValidationHappensBeforeKeyOrStoreAccess(): void
    {
        $store = new LimiterCountingStore;
        $scopeCalls = 0;
        $limiter = new Limiter($store, new KeyResolver('app', static function () use (&$scopeCalls): ?string {
            ++$scopeCalls;

            return 'scope';
        }));

        foreach ([
            Limit::perMinute(1)->cost(2),
            CalendarWindow::perMinute(1)->cost(2),
            SlidingWindow::perMinute(1)->cost(2),
            LeakyBucket::perSecond(1)->cost(2),
        ] as $policy) {
            try {
                $limiter->consume($policy, 'api');
                $this->fail('Expected an invalid rate limit exception.');
            } catch (InvalidRateLimitException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, $scopeCalls);
        $this->assertSame(0, $store->calls);
    }

    public function testSlidingWindowValidatesItsFullStateLifetimeBeforeKeyOrStoreAccess(): void
    {
        $store = new LimiterCountingStore;
        $scopeCalls = 0;
        $limiter = new Limiter($store, new KeyResolver('app', static function () use (&$scopeCalls): ?string {
            ++$scopeCalls;

            return 'scope';
        }));
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(
            intdiv(AdmissionPolicy::MAX_INTEGER, 1_000_000) - 90,
        ));

        try {
            $limiter->consume(SlidingWindow::perMinute(1), 'api');
            $this->fail('Expected an invalid rate limit exception.');
        } catch (InvalidRateLimitException) {
            $this->addToAssertionCount(1);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(0, $scopeCalls);
        $this->assertSame(0, $store->calls);
    }

    public function testTimeRangeValidationHappensBeforeKeyOrStoreAccess(): void
    {
        $store = new LimiterCountingStore;
        $scopeCalls = 0;
        $limiter = new Limiter($store, new KeyResolver('app', static function () use (&$scopeCalls): ?string {
            ++$scopeCalls;

            return 'scope';
        }));
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(
            intdiv(AdmissionPolicy::MAX_INTEGER, 1_000_000) - 30,
        ));

        try {
            $limiter->consume(Limit::perMinute(1), 'api');
            $this->fail('Expected an invalid rate limit exception.');
        } catch (InvalidRateLimitException) {
            $this->addToAssertionCount(1);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(0, $scopeCalls);
        $this->assertSame(0, $store->calls);
    }

    public function testUnsupportedAdmissionPoliciesFailBeforeKeyOrStoreAccess(): void
    {
        $store = new LimiterCountingStore;
        $scopeCalls = 0;
        $limiter = new Limiter($store, new KeyResolver('app', static function () use (&$scopeCalls): ?string {
            ++$scopeCalls;

            return 'scope';
        }));

        try {
            $limiter->consume(new UnsupportedAdmissionPolicy, 'api');
            $this->fail('Expected an invalid rate limit exception.');
        } catch (InvalidRateLimitException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $scopeCalls);
        $this->assertSame(0, $store->calls);
    }

    public function testCooldownDurationValidationHappensBeforeKeyOrStoreAccess(): void
    {
        $store = new LimiterCountingStore;
        $scopeCalls = 0;
        $limiter = new Limiter($store, new KeyResolver('app', static function () use (&$scopeCalls): ?string {
            ++$scopeCalls;

            return 'scope';
        }));
        $cooldown = Cooldown::for('provider');

        foreach ([0, -1, intdiv(AdmissionPolicy::MAX_INTEGER, 1_000_000) + 1] as $seconds) {
            try {
                $limiter->block($cooldown, $seconds, 'api');
                $this->fail('Expected an invalid rate limit exception.');
            } catch (InvalidRateLimitException) {
                $this->addToAssertionCount(1);
            }
        }

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestampUTC(
            intdiv(AdmissionPolicy::MAX_INTEGER, 1_000_000) - 30,
        ));

        try {
            $limiter->block($cooldown, 60, 'api');
            $this->fail('Expected an invalid rate limit exception.');
        } catch (InvalidRateLimitException) {
            $this->addToAssertionCount(1);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame(0, $scopeCalls);
        $this->assertSame(0, $store->calls);
    }

    // REMOVED: Laravel's primitive counter, key-sanitization and fallback-key tests
    // are replaced by atomic policy decisions and canonical identity coverage.

    // REMOVED: Laravel's callback-before-hit attempt() coverage is replaced by
    // one atomic consume before the callback.

    public function testAttemptConsumesBeforeInvokingTheCallback(): void
    {
        $limiter = new Limiter(
            new WorkerArrayStore,
            new KeyResolver('app', static fn (): ?string => null),
        );
        $policy = Limit::perMinute(1)->by('attempt');
        $executions = 0;

        $this->assertTrue($limiter->attempt($policy, function () use ($limiter, $policy, &$executions): void {
            ++$executions;

            $this->assertTrue($limiter->inspect($policy)->denied());
        }));
        $this->assertSame(1, $executions);

        $this->assertFalse($limiter->attempt($policy, static function () use (&$executions): void {
            ++$executions;
        }));
        $this->assertSame(1, $executions);
    }

    public function testAttemptsCallbackReturnsCallbackReturn(): void
    {
        $limiter = new Limiter(
            new WorkerArrayStore,
            new KeyResolver('app', static fn (): ?string => null),
        );
        $policy = Limit::perMinute(6)->by('callback-return');

        $this->assertSame('foo', $limiter->attempt($policy, static fn (): string => 'foo'));
        $this->assertFalse($limiter->attempt($policy, static fn (): false => false));
        $this->assertSame([], $limiter->attempt($policy, static fn (): array => []));
        $this->assertSame(0, $limiter->attempt($policy, static fn (): int => 0));
        $this->assertSame(0.0, $limiter->attempt($policy, static fn (): float => 0.0));
        $this->assertSame('', $limiter->attempt($policy, static fn (): string => ''));
    }

    public function testAttemptRetainsTheChargeWhenTheCallbackThrows(): void
    {
        $limiter = new Limiter(
            new WorkerArrayStore,
            new KeyResolver('app', static fn (): ?string => null),
        );
        $policy = Limit::perMinute(1)->by('exception');

        try {
            $limiter->attempt($policy, static fn (): never => throw new RuntimeException('failed'));
            $this->fail('Expected callback exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertTrue($limiter->inspect($policy)->denied());
    }
}

class LimiterCountingStore implements Store
{
    public int $calls = 0;

    public int $groupCalls = 0;

    /**
     * Count the call and return an allowed decision.
     */
    public function consume(string $key, AdmissionPolicy $policy): LimitResult
    {
        ++$this->calls;

        return new LimitResult(true, 1, 0, 0, 1_000_000);
    }

    /**
     * Count the group call and return allowed decisions.
     */
    public function consumeMany(array $policies): array
    {
        ++$this->groupCalls;

        return array_map(static fn (array $entry): LimitResult => new LimitResult(true, 1, 0, 0, 1_000_000), $policies);
    }

    /**
     * Count the call and return a blocked cooldown.
     */
    public function block(string $key, int $durationMicroseconds): CooldownResult
    {
        ++$this->calls;

        return new CooldownResult(false, $durationMicroseconds);
    }

    /**
     * Count the call and return an allowed decision for the policy.
     */
    public function inspect(
        string $key,
        AdmissionPolicy|Backoff|Cooldown $policy,
    ): LimitResult|BackoffResult|CooldownResult {
        ++$this->calls;

        return match (true) {
            $policy instanceof Backoff => new BackoffResult(true, 0, 0),
            $policy instanceof Cooldown => new CooldownResult(true, 0),
            default => new LimitResult(true, 1, 1, 0, 0),
        };
    }

    /**
     * Count the call and return an allowed backoff decision.
     */
    public function recordFailure(string $key, Backoff $backoff): BackoffResult
    {
        ++$this->calls;

        return new BackoffResult(true, 1, 0);
    }

    /**
     * Count the call and report successful clearing.
     */
    public function clear(string $key): bool
    {
        ++$this->calls;

        return true;
    }
}

readonly class UnsupportedAdmissionPolicy extends AdmissionPolicy
{
    /**
     * Create a policy instance with the given settings.
     */
    protected function newInstance(
        string $key,
        int $cost,
        bool $global,
        ?Closure $afterCallback,
        ?Closure $responseCallback,
    ): static {
        return new static($key, $cost, $global, $afterCallback, $responseCallback);
    }
}
