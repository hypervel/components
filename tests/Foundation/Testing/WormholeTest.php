<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Hypervel\Foundation\Testing\Wormhole;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\TestCase;
use RuntimeException;

class WormholeTest extends TestCase
{
    public function testCanTravelBackToPresent(): void
    {
        // Preserve the timelines we want to compare the reality with...
        $present = now();
        $future = now()->addDays(10);

        // Travel in time...
        (new Wormhole(10))->days();

        // Assert we are now in the future...
        $this->assertEquals($future->format('Y-m-d'), now()->format('Y-m-d'));

        // Assert we can go back to the present...
        $this->assertEquals($present->format('Y-m-d'), Wormhole::back()->format('Y-m-d'));
    }

    public function testDefaultTravelUsesImmutableDates(): void
    {
        // Record what time it is in 10 days...
        $present = now();
        $future = $present->addDays(10);

        $this->assertSame(CarbonImmutable::class, $present::class);

        // Travel in time...
        (new Wormhole(10))->days();

        // Assert that the present time didn't get mutated...
        $this->assertNotEquals($future->format('Y-m-d'), $present->format('Y-m-d'));

        // Assert the time travel was successful...
        $now = now();

        $this->assertSame(CarbonImmutable::class, $now::class);
        $this->assertEquals($future->format('Y-m-d'), $now->format('Y-m-d'));
    }

    public function testTravelUsesTheConfiguredImmutableClass(): void
    {
        Date::use(BaseCarbonImmutable::class);

        (new Wormhole(10))->days();

        $this->assertSame(BaseCarbonImmutable::class, Date::now()::class);
        $this->assertSame(BaseCarbonImmutable::class, Wormhole::back()::class);
    }

    public function testItCanTravelByMicroseconds(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2000-01-01 00:00:00')->startOfSecond());

        (new Wormhole(1))->microsecond();
        $this->assertSame('2000-01-01 00:00:00.000001', Date::now()->format('Y-m-d H:i:s.u'));

        (new Wormhole(5))->microseconds();
        $this->assertSame('2000-01-01 00:00:00.000006', Date::now()->format('Y-m-d H:i:s.u'));
    }

    public function testCallbackResultIsReturnedAndRealTimeIsRestored(): void
    {
        $result = (new Wormhole(1))->day(static fn (): string => 'result');

        $this->assertSame('result', $result);
        $this->assertFalse(Carbon::hasTestNow());
    }

    public function testNestedTravelRestoresTheOuterTime(): void
    {
        Carbon::setTestNow('2024-01-01');
        $travel = new Wormhole(1);
        $this->assertSame('2024-01-02', $travel->day(static fn (): string => now()->toDateString()));
        $this->assertSame('2024-01-01', now()->toDateString());

        $failure = new RuntimeException;
        try {
            $travel->day(static fn () => throw $failure);
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
            $this->assertSame('2024-01-01', now()->toDateString());
            return;
        }

        $this->fail('Expected the callback to throw.');
    }

    public function testRealTimeIsRestoredWhenTheCallbackThrows(): void
    {
        $exception = new RuntimeException('callback failed');

        try {
            (new Wormhole(1))->day(static function () use ($exception): never {
                throw $exception;
            });
            $this->fail('Expected the callback to throw.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertFalse(Carbon::hasTestNow());
    }
}
