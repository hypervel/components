<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter;

use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\CalendarWindow;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\KeyResolver;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\Tests\TestCase;
use Stringable;

use function array_unique;

enum KeyResolverKey: int
{
    case One = 1;
}

class KeyResolverTest extends TestCase
{
    public function testCanonicalIdentityHasStableGoldenVectors(): void
    {
        $resolver = new KeyResolver('app', static fn (string $name): ?string => 'tenant:7');

        $this->assertSame(
            'd91bec8237651325e9d9bc0c89d9119b',
            $resolver->resolve(Limit::perMinute(60)->by('user:1'), 'api'),
        );
        $this->assertSame(
            '28f58bbedbb7a4f75f8e7899ded97686',
            $resolver->resolve(SlidingWindow::perMinute(60)->by('user:1'), 'api'),
        );
        $this->assertSame(
            '72519c9daf2298e61f4ce018cacde4ac',
            $resolver->resolve(LeakyBucket::perSecond(100)->burst(200)->by('user:1'), 'api'),
        );
        $this->assertSame(
            'cb8b42d25a527a30dc32c02806cdee8a',
            $resolver->resolve(
                CalendarWindow::perDay(1000, at: '01:00')->timezone('America/New_York')->by('user:1'),
                'api',
            ),
        );
        $this->assertSame(
            'c80de4e32af3dae58519b7d54ceb3c12',
            $resolver->resolve(Backoff::exponential(
                after: 5,
                initialDelay: 1,
                maxDelay: 300,
                resetAfter: 3600,
            )->by('login')),
        );
        $this->assertSame(
            'a3dd7b78c15c9b73db830b25294f3f50',
            $resolver->resolve(Cooldown::for('provider:account'), 'saloon:resource'),
        );
    }

    // REMOVED: Laravel's fallback-key collision handling is replaced by
    // parameter-sensitive canonical policy identities.

    public function testIdentityIncludesEveryStableDomain(): void
    {
        $resolver = new KeyResolver('app', static fn (string $name): ?string => 'tenant:7');
        $policy = Limit::perMinute(60)->by('user:1');
        $key = $resolver->resolve($policy, 'api');

        $this->assertNotSame($key, (new KeyResolver('other', static fn (): ?string => 'tenant:7'))->resolve($policy, 'api'));
        $this->assertNotSame($key, $resolver->resolve($policy, 'web'));
        $this->assertNotSame($key, (new KeyResolver('app', static fn (): ?string => 'tenant:8'))->resolve($policy, 'api'));
        $this->assertNotSame($key, $resolver->resolve($policy->by('user:2'), 'api'));
        $this->assertNotSame($key, $resolver->resolve(Limit::perMinute(61)->by('user:1'), 'api'));
        $this->assertNotSame($key, $resolver->resolve(LeakyBucket::perMinute(60)->by('user:1'), 'api'));
        $this->assertNotSame($key, $resolver->resolve($policy->globally(), 'api'));
        $this->assertNotSame($key, $resolver->resolve(Cooldown::for('user:1'), 'api'));
    }

    public function testRequestCostAndCallbacksDoNotChangeIdentity(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);
        $policy = Limit::perMinute(60)->by('user:1');
        $key = $resolver->resolve($policy);

        $this->assertSame($key, $resolver->resolve($policy->cost(5)));
        $this->assertSame($key, $resolver->resolve($policy->after(static fn (): bool => true)));
        $this->assertSame($key, $resolver->resolve($policy->response(static fn (): string => 'limited')));
    }

    public function testSlidingWindowIdentityIncludesStablePolicySettings(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);
        $policy = SlidingWindow::perMinute(60)->by('user:1');
        $key = $resolver->resolve($policy);

        $this->assertNotSame($key, $resolver->resolve(SlidingWindow::perMinute(61)->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve(SlidingWindow::perMinutes(2, 60)->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve(Limit::perMinute(60)->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve($policy->globally()));
        $this->assertSame($key, $resolver->resolve($policy->cost(5)));
        $this->assertSame($key, $resolver->resolve($policy->after(static fn (): bool => true)));
        $this->assertSame($key, $resolver->resolve($policy->response(static fn (): string => 'limited')));
    }

    public function testLeakyBucketIdentityIncludesStablePolicySettings(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);
        $policy = LeakyBucket::perSecond(10)->burst(20)->by('user:1');
        $key = $resolver->resolve($policy);

        $this->assertNotSame($key, $resolver->resolve(LeakyBucket::perSecond(11)->burst(20)->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve(LeakyBucket::perSecond(10, 2)->burst(20)->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve($policy->burst(21)));
        $this->assertNotSame($key, $resolver->resolve($policy->globally()));
        $this->assertSame($key, $resolver->resolve($policy->cost(5)));
    }

    public function testCalendarWindowIdentityIncludesStablePolicySettings(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);
        $policy = CalendarWindow::perDay(60, at: '01:00')->timezone('UTC')->by('user:1');
        $key = $resolver->resolve($policy);

        $this->assertSame($key, $resolver->resolve(
            CalendarWindow::perDay(60, at: '01:00:00')->timezone('UTC')->by('user:1'),
        ));
        $this->assertNotSame($key, $resolver->resolve(
            CalendarWindow::perDay(61, at: '01:00')->timezone('UTC')->by('user:1'),
        ));
        $this->assertNotSame($key, $resolver->resolve(
            CalendarWindow::perDay(60, at: '02:00')->timezone('UTC')->by('user:1'),
        ));
        $this->assertNotSame($key, $resolver->resolve(CalendarWindow::perHour(60)->timezone('UTC')->by('user:1')));
        $this->assertNotSame($key, $resolver->resolve($policy->timezone('Europe/Berlin')));
        $this->assertNotSame($key, $resolver->resolve($policy->globally()));
        $this->assertNotSame($key, $resolver->resolve(Limit::perDay(60)->by('user:1')));
        $this->assertSame($key, $resolver->resolve($policy->cost(5)));
    }

    public function testMissingScopeResolverMatchesAResolverReturningNull(): void
    {
        $policy = Limit::perMinute(60)->by('user:1');
        $unscoped = (new KeyResolver('app'))->resolve($policy, 'api');

        $this->assertSame(
            $unscoped,
            (new KeyResolver('app', static fn (): ?string => null))->resolve($policy, 'api'),
        );
        $this->assertSame(
            $unscoped,
            (new KeyResolver('app', static fn (): array => []))->resolve($policy, 'api'),
        );
    }

    public function testEquivalentCallerKeysNormalizeToTheSameIdentity(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return '1';
            }
        };

        $keys = [
            $resolver->resolve(Limit::perMinute(1)->by(1)),
            $resolver->resolve(Limit::perMinute(1)->by('1')),
            $resolver->resolve(Limit::perMinute(1)->by($stringable)),
            $resolver->resolve(Limit::perMinute(1)->by(KeyResolverKey::One)),
        ];

        $this->assertCount(1, array_unique($keys));
        $this->assertSame(
            $resolver->resolve(Limit::perMinute(1)->by(null)),
            $resolver->resolve(Limit::perMinute(1)->by('')),
        );
    }

    public function testArbitrarySegmentsCannotCreateAmbiguousIdentities(): void
    {
        $resolver = new KeyResolver('app', static fn (): ?string => null);

        $this->assertNotSame(
            $resolver->resolve(Limit::perMinute(1)->by('bc'), 'a'),
            $resolver->resolve(Limit::perMinute(1)->by('c'), 'ab'),
        );
        $this->assertNotSame(
            $resolver->resolve(Limit::perMinute(1)->by('1:key'), 'limiter'),
            $resolver->resolve(Limit::perMinute(1)->by('key'), 'limiter1:'),
        );
        $this->assertNotSame(
            (new KeyResolver('app', static fn (): array => ['a', 'b']))
                ->resolve(Limit::perMinute(1), 'limiter'),
            (new KeyResolver('app', static fn (): array => ['ab']))
                ->resolve(Limit::perMinute(1), 'limiter'),
        );
    }

    public function testScopeSegmentsPreserveOrderAndSingleValueCompatibility(): void
    {
        $policy = Limit::perMinute(1);

        $this->assertNotSame(
            (new KeyResolver('app', static fn (): array => ['a', 'b']))
                ->resolve($policy, 'limiter'),
            (new KeyResolver('app', static fn (): array => ['b', 'a']))
                ->resolve($policy, 'limiter'),
        );
        $this->assertSame(
            (new KeyResolver('app', static fn (): string => 'tenant:7'))
                ->resolve($policy, 'limiter'),
            (new KeyResolver('app', static fn (): array => ['tenant:7']))
                ->resolve($policy, 'limiter'),
        );
    }

    public function testDirectAndGlobalPoliciesDoNotInvokeTheNamedScopeResolver(): void
    {
        $calls = 0;
        $resolver = new KeyResolver('app', static function () use (&$calls): ?string {
            ++$calls;

            return 'scope';
        });

        $resolver->resolve(Limit::perMinute(1));
        $resolver->resolve(Limit::perMinute(1)->globally(), 'api');

        $this->assertSame(0, $calls);

        $resolver->resolve(Limit::perMinute(1), 'api');

        $this->assertSame(1, $calls);
    }
}
