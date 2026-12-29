<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Limiters\RefreshableLease;
use Hypervel\Coroutine\Parallel;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Support\Facades\Cache;
use Hypervel\Tests\Integration\Cache\CacheFunnelTestCase;

use function array_fill;
use function usleep;

class RedisCacheFunnelTest extends CacheFunnelTestCase
{
    use InteractsWithRedis;

    protected function cache(): Repository
    {
        return Cache::store('redis');
    }

    public function testMemoAndDirectAccessContendForTheSameFunnel(): void
    {
        $cache = $this->cache();
        $lease = $cache->funnel('reports')->limit(1)->block(0)->acquire();

        try {
            $this->assertFalse(Cache::memo('redis')->funnel('reports')->limit(1)->block(0)
                ->then(fn () => true, fn () => false));
            $cache->funnel('{reports}')->limit(1)->block(0)->acquire()->release();
            $this->assertTrue($cache->lock('reports:1')->get());
        } finally {
            $lease->release();
        }
    }

    public function testCoroutineConcurrencyAllSlotsHeldAllFail(): void
    {
        $cache = $this->cache();
        $funnel = $cache->funnel('test')
            ->limit(2)
            ->releaseAfter(60)
            ->block(0);
        $first = $funnel->acquire();

        try {
            $second = $funnel->acquire();

            try {
                $parallel = new Parallel(5);
                for ($i = 0; $i < 10; ++$i) {
                    $parallel->add(
                        static fn () => $cache->funnel('test')
                            ->limit(2)->releaseAfter(60)->block(0)
                            ->then(fn () => 'success', fn () => 'failed')
                    );
                }

                $this->assertSame(array_fill(0, 10, 'failed'), $parallel->wait());
            } finally {
                $second->release();
            }
        } finally {
            $first->release();
        }
    }

    public function testCoroutineConcurrencyLimitMatchesCount(): void
    {
        $cache = $this->cache();

        $parallel = new Parallel(5);
        for ($i = 0; $i < 5; ++$i) {
            $parallel->add(
                static fn () => $cache->funnel('test')
                    ->limit(5)->releaseAfter(60)->block(2)
                    ->then(fn () => 'ok')
            );
        }

        $results = $parallel->wait();
        $this->assertCount(5, $results);
        $this->assertNotContains(null, $results);
        foreach ($results as $result) {
            $this->assertSame('ok', $result);
        }
    }

    public function testFunnelWithZeroReleaseAfterAcquiresAndReleasesPermanentSlot(): void
    {
        // releaseAfter(0) means no TTL — RedisLock semantic for "permanent".
        // The Lua acquire path must SET without EX in that case (EX 0 errors).
        // Slot still releases via the explicit RedisLock release after the callback.
        $cache = $this->cache();
        $cache->lock('_funnel:t:{perm}:1')->forceRelease();

        $first = $cache->funnel('{perm}')
            ->limit(1)
            ->releaseAfter(0)
            ->block(0)
            ->then(fn () => 'first');
        $this->assertSame('first', $first);

        $second = $cache->funnel('{perm}')
            ->limit(1)
            ->releaseAfter(0)
            ->block(0)
            ->then(fn () => 'second');
        $this->assertSame('second', $second);

        $cache->lock('_funnel:t:{perm}:1')->forceRelease();
    }

    public function testFastPathLeaseRefreshReappliesReleaseAfterTtl(): void
    {
        $cache = $this->cache();
        $cache->lock('_funnel:t:{refresh-ttl}:1')->forceRelease();

        $lease = $cache->funnel('{refresh-ttl}')
            ->limit(1)
            ->releaseAfter(2)
            ->block(0)
            ->acquire();

        try {
            $this->assertInstanceOf(RefreshableLease::class, $lease);

            usleep(1_100_000);

            $decayedLifetime = $lease->getRemainingLifetime();
            $this->assertNotNull($decayedLifetime);

            $this->assertTrue($lease->refresh());

            $refreshedLifetime = $lease->getRemainingLifetime();
            $this->assertNotNull($refreshedLifetime);
            $this->assertGreaterThan($decayedLifetime, $refreshedLifetime);
        } finally {
            $lease->release();
            $cache->lock('_funnel:t:{refresh-ttl}:1')->forceRelease();
        }
    }

    public function testFunnelWithZeroLimitOnRedisDoesNotRunCallback(): void
    {
        // limit(0) results in zero precomputed slots — the limiter must short-circuit
        // before calling Lua eval, otherwise unpack({}) → redis.call('mget') errors.
        $called = false;

        $result = $this->cache()->funnel('zero')
            ->limit(0)
            ->releaseAfter(5)
            ->block(0)
            ->then(
                function () use (&$called) {
                    $called = true;

                    return 'should-not-run';
                },
                fn () => 'failed',
            );

        $this->assertFalse($called);
        $this->assertSame('failed', $result);
    }
}
