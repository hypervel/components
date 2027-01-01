<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Hypervel\Contracts\Limiters\LimiterTimeoutException;
use Hypervel\Redis\Limiters\ConcurrencyLimiter;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RedisException;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function str_contains;

class ConcurrencyLimiterTest extends TestCase
{
    use VerifiesDoubles;

    private const string FIRST_SLOT = '_funnel:{f:test-lock}:1';

    public function testBlockExecutesCallbackOnSuccessfulAcquisition(): void
    {
        $redis = $this->mockRedis();

        // acquire() returns a slot name to indicate success
        $this->expectSlotClaim($redis, self::FIRST_SLOT);

        // release() calls eval with the release script
        $redis->expects('eval')
            ->with(Argument::type('string'), 1, self::FIRST_SLOT, Argument::satisfies(static fn (string $id): bool => $id !== ''))
            ->returns(1);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $result = $limiter->block(5, function (): string {
            return 'callback-result';
        });

        $this->assertSame('callback-result', $result);
    }

    public function testBlockReturnsTrueWithoutCallback(): void
    {
        $redis = $this->mockRedis();

        // acquire() succeeds
        $this->expectSlotClaim($redis, self::FIRST_SLOT);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $result = $limiter->block(5);

        $this->assertTrue($result);
    }

    public function testBlockReleasesLockWhenCallbackThrows(): void
    {
        $redis = $this->mockRedis();

        // acquire() succeeds
        $this->expectSlotClaim($redis, self::FIRST_SLOT);

        // release() should still be called
        $redis->expects('eval')
            ->with(Argument::type('string'), 1, self::FIRST_SLOT, Argument::type('string'))
            ->returns(1);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('test error');

        $limiter->block(5, function (): never {
            throw new RuntimeException('test error');
        });
    }

    public function testBlockPropagatesReleaseFailureAfterSuccessfulCallback(): void
    {
        $redis = $this->mockRedis();
        $releaseException = new RuntimeException('release failed');

        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('eval')
            ->throws($releaseException);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        try {
            $limiter->block(5, fn (): string => 'callback-result');

            $this->fail('Expected the release failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($releaseException, $exception);
        }
    }

    #[TestWith(['ordinary'])]
    #[TestWith(['direct cancellation'])]
    #[TestWith(['wrapped cancellation'])]
    public function testBlockPreservesCallbackFailureWhenReleaseAlsoFails(string $kind): void
    {
        $redis = $this->mockRedis();
        $callbackException = new RuntimeException('callback failed');
        $releaseException = match ($kind) {
            'direct cancellation' => new CanceledException,
            'wrapped cancellation' => new RuntimeException('Release cleanup failed.', previous: new CanceledException),
            default => new RuntimeException('release failed'),
        };

        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('eval')
            ->throws($releaseException);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $caught = null;

        try {
            $limiter->block(5, function () use ($callbackException): never {
                throw $callbackException;
            });
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($kind === 'ordinary' ? $callbackException : $releaseException, $caught);
    }

    public function testBlockThrowsTimeoutExceptionWhenCannotAcquire(): void
    {
        $redis = $this->mockRedis();
        $connection = Double::for(RedisConnection::class)->strict();

        // acquire() always fails (returns falsy)
        $redis->allows('withConnection')
            ->resolves(fn (callable $callback): mixed => $callback($connection));
        $connection->allows('evalWithShaCache')
            ->returns(false);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $this->expectException(LimiterTimeoutException::class);

        // Timeout of 0 means it should fail immediately on first retry
        $limiter->block(0, null, 1); // 1ms sleep between retries
    }

    public function testBlockCanAcquireAtTheDeadlineWithAShorterFinalSleep(): void
    {
        Sleep::fake(syncWithCarbon: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now());
        $redis = $this->mockRedis();
        $connection = Double::for(RedisConnection::class)->strict();
        $redis->allows('withConnection')
            ->resolves(fn (callable $callback): mixed => $callback($connection));
        $connection->expects('evalWithShaCache')->times(4)
            ->returns(false, false, false, self::FIRST_SLOT);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 1, 10);

        $this->assertTrue($limiter->block(2, sleep: 750));

        Sleep::assertSequence([
            Sleep::for(750)->milliseconds(),
            Sleep::for(750)->milliseconds(),
            Sleep::for(500)->milliseconds(),
        ]);
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testBlockWithoutSlotsTimesOutImmediatelyWithoutRedis(int $limit): void
    {
        Sleep::fake(syncWithCarbon: true);
        $redis = $this->mockRedis();
        $redis->expects('withConnection')->never();

        $this->expectException(LimiterTimeoutException::class);
        try {
            (new ConcurrencyLimiter($redis, 'empty', $limit, 5))->block(2);
        } finally {
            Sleep::assertNeverSlept();
        }
    }

    public function testAcquireRejectsZeroPollingIntervalBeforeCheckingCapacity(): void
    {
        $limiter = new ConcurrencyLimiter($this->mockRedis(), 'empty', 0, 5);

        $this->expectException(InvalidArgumentException::class);
        $limiter->acquire(1, sleep: 0);
    }

    public function testAcquireReturnsOwnedLease(): void
    {
        $redis = $this->mockRedis();

        $this->expectSlotClaim($redis, self::FIRST_SLOT);

        $limiter = new ConcurrencyLimiter($redis, 'test-lock', 3, 60);

        $lease = $limiter->acquire(5);

        $this->assertNotEmpty($lease->owner());
    }

    public function testLeaseCanReleaseSlot(): void
    {
        $redis = $this->mockRedis();

        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('eval')
            ->with(Argument::type('string'), 1, self::FIRST_SLOT, Argument::satisfies(static fn (string $id): bool => $id !== ''))
            ->returns(1);

        $lease = (new ConcurrencyLimiter($redis, 'test-lock', 3, 60))->acquire(5);

        $this->assertTrue($lease->release());
    }

    public function testLeaseCanRefreshSlot(): void
    {
        $redis = $this->mockRedis();

        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('eval')
            ->with(Argument::type('string'), 1, self::FIRST_SLOT, Argument::satisfies(static fn (string $id): bool => $id !== ''), 60)
            ->returns(1);

        $lease = (new ConcurrencyLimiter($redis, 'test-lock', 3, 60))->acquire(5);

        $this->assertTrue($lease->refresh());
    }

    public function testLeaseReturnsRemainingLifetime(): void
    {
        $redis = $this->mockRedis();

        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('ttl')
            ->with(self::FIRST_SLOT)
            ->returns(5);

        $lease = (new ConcurrencyLimiter($redis, 'test-lock', 3, 60))->acquire(5);

        $this->assertSame(5.0, $lease->getRemainingLifetime());
    }

    public function testLeaseRejectsFailedLifetimeRead(): void
    {
        $redis = $this->mockRedis();
        $this->expectSlotClaim($redis, self::FIRST_SLOT);
        $redis->expects('ttl')->with(self::FIRST_SLOT)->returns(false);
        $lease = (new ConcurrencyLimiter($redis, 'test-lock', 3, 60))->acquire(5);

        $this->expectException(RedisException::class);
        $lease->getRemainingLifetime();
    }

    #[TestWith(['test-lock', '_funnel:{f:test-lock}:'])]
    #[TestWith(['{mylock}', '_funnel:t:{mylock}:'])]
    #[TestWith(['{test-lock}:funnel', '_funnel:t:{test-lock}:funnel:'])]
    #[TestWith(['my{lock', '_funnel:{f:my{lock}:'])]
    #[TestWith(['my{}lock', '_funnel:{f:my{}lock}:'])]
    public function testAcquireAndReleaseUseTheSameTaggedSlots(string $name, string $prefix): void
    {
        $redis = $this->mockRedis();
        $this->expectSlotClaim(
            $redis,
            $prefix . '2',
            function (string $script, array $keys, array $arguments) use ($prefix): bool {
                $this->assertStringContainsString('mget', $script);
                $this->assertSame([$prefix . '1', $prefix . '2', $prefix . '3'], $keys);
                $this->assertSame($prefix, $arguments[0]);
                $this->assertSame(60, $arguments[1]);
                $this->assertNotEmpty($arguments[2]);

                return true;
            },
        );
        $this->expectRelease($redis, $prefix . '2');

        $result = (new ConcurrencyLimiter($redis, $name, 3, 60))->block(0, static fn (): string => 'executed');

        $this->assertSame('executed', $result);
    }

    private function mockRedis(): ConcurrencyLimiterRedisProxy
    {
        $redis = Double::for(ConcurrencyLimiterRedisProxy::class)->strict();
        $redis->allows('ensurePrimaryReads');
        $redis->allows('ensureNotQueueing');

        return $redis;
    }

    /**
     * Expect a slot-claim script evaluation on one held Redis connection.
     */
    private function expectSlotClaim(
        ConcurrencyLimiterRedisProxy $redis,
        false|string $result,
        ?callable $assertion = null,
    ): void {
        $connection = Double::for(RedisConnection::class)->strict();

        $redis->expects('withConnection')
            ->resolves(fn (callable $callback): mixed => $callback($connection));

        $connection->expects('evalWithShaCache')->resolves(
            function (string $script, array $keys, array $arguments) use ($assertion, $result): false|string {
                if ($assertion !== null) {
                    $this->assertTrue($assertion($script, $keys, $arguments));
                }

                return $result;
            }
        );
    }

    /**
     * Expect a release script evaluation for the acquired slot.
     */
    private function expectRelease(ConcurrencyLimiterRedisProxy $redis, string $key): void
    {
        $redis->expects('eval')
            ->with(Argument::satisfies(static fn (string $script): bool => str_contains($script, 'del')), 1, $key, Argument::type('string'))
            ->returns(1);
    }
}

// Declare the dynamic proxy commands so Double can generate native methods.
abstract class ConcurrencyLimiterRedisProxy extends RedisProxy
{
    /**
     * Execute a Lua script.
     */
    abstract public function eval(string $script, int $numberOfKeys, mixed ...$arguments): mixed;

    /**
     * Get the remaining key lifetime.
     */
    abstract public function ttl(string $key): int|false;
}
