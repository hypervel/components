<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Carbon\CarbonInterval;
use DateInterval;
use Hypervel\Engine\Coroutine;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_shift;
use function microtime;
use function round;
use function usleep;

class SleepTest extends TestCase
{
    public function testItSleepsForSeconds(): void
    {
        $start = microtime(true);
        Sleep::for(1)->seconds();
        $end = microtime(true);

        $this->assertEqualsWithDelta(1, $end - $start, 0.03);
    }

    public function testCallbacksMayBeExecutedUsingThen(): void
    {
        $this->assertEquals(123, Sleep::for(1)->milliseconds()->then(fn (): int => 123));
    }

    public function testFailedSleepIsNotRepeatedAfterThen(): void
    {
        $exception = new RuntimeException('Polling failed.');
        $checks = 0;

        try {
            Sleep::for(0)->seconds()->while(function () use ($exception, &$checks): bool {
                if (++$checks === 1) {
                    throw $exception;
                }

                return false;
            })->then(fn (): null => null);

            $this->fail('The polling exception was not thrown.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertSame(1, $checks);
    }

    public function testSleepRespectsWhile(): void
    {
        $_SERVER['__sleep.while'] = 0;

        $result = Sleep::for(10)->milliseconds()->while(function (): bool {
            static $results = [true, true, false];
            ++$_SERVER['__sleep.while'];

            return array_shift($results);
        })->then(fn (): int => 100);

        $this->assertEquals(3, $_SERVER['__sleep.while']);
        $this->assertEquals(100, $result);

        unset($_SERVER['__sleep.while']);
    }

    public function testItSleepsForTheFullDurationOnEveryWhileIteration(): void
    {
        $start = microtime(true);
        Sleep::for(1.5)->seconds()->while(function (): bool {
            static $results = [true, true, false];

            return array_shift($results);
        });
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(2.9, $elapsed);
    }

    #[TestWith([1.5])]
    #[TestWith([0.2])]
    public function testCancelingTheCoroutineEndsTheSleep(float $seconds): void
    {
        $coroutine = Coroutine::id();
        Coroutine::create(static function () use ($coroutine): void {
            usleep(50000);
            Coroutine::cancelById($coroutine);
        });
        $checks = 0;

        Sleep::for($seconds)->seconds()->while(function () use (&$checks): bool {
            return ++$checks <= 3;
        });

        // Sleeping the remainder or the next iteration would have reset the coroutine's cancellation state.
        $this->assertSame(1, $checks);
        $this->assertTrue(Coroutine::isCanceled());
    }

    #[TestWith([0])]
    #[TestWith([2])]
    public function testFakeSleepRespectsWhile(int $iterations): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2000-01-01 00:00:00'));
        Sleep::fake(syncWithCarbon: true);
        $checks = 0;
        $callbacks = 0;

        Sleep::whenFakingSleep(function () use (&$callbacks): void {
            ++$callbacks;
        });

        Sleep::for(1.5)->seconds()->while(function () use ($iterations, &$checks): bool {
            return ++$checks <= $iterations;
        });

        $this->assertSame($iterations + 1, $checks);
        Sleep::assertSleptTimes($iterations);
        $this->assertSame($iterations, $callbacks);
        $this->assertEquals($now->addSeconds(1.5 * $iterations), Date::now());
    }

    public function testItSleepsForSecondsWithMilliseconds(): void
    {
        $start = microtime(true);
        Sleep::for(1.5)->seconds();
        $end = microtime(true);

        $this->assertEqualsWithDelta(1.5, round($end - $start, 1, PHP_ROUND_HALF_DOWN), 0.03);
    }

    public function testItCanFakeSleeping(): void
    {
        Sleep::fake();

        $start = microtime(true);
        Sleep::for(1.5)->seconds();
        $end = microtime(true);

        $this->assertEqualsWithDelta(0, $end - $start, 0.03);
    }

    #[TestWith([1.5, 90_000_000.0])]
    #[TestWith([0.000001, 60.0])]
    public function testItCanSpecifyMinutes(float $duration, float $microseconds): void
    {
        Sleep::fake();

        $sleep = Sleep::for($duration)->minutes();

        $this->assertSame($microseconds, $sleep->duration->totalMicroseconds);
    }

    public function testItCanSpecifyMinute(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(1)->minute();

        $this->assertSame(60_000_000.0, (float) $sleep->duration->totalMicroseconds);
    }

    #[TestWith([1.5, 1_500_000.0])]
    #[TestWith([0.000001, 1.0])]
    public function testItCanSpecifySeconds(float $duration, float $microseconds): void
    {
        Sleep::fake();

        $sleep = Sleep::for($duration)->seconds();

        $this->assertSame($microseconds, $sleep->duration->totalMicroseconds);
    }

    public function testItCanSpecifySecond(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(1)->second();

        $this->assertSame(1_000_000.0, (float) $sleep->duration->totalMicroseconds);
    }

    #[TestWith([1.5, 1_500.0])]
    #[TestWith([0.0015, 2.0])]
    #[TestWith([0.000001, 0.0])]
    public function testItCanSpecifyMilliseconds(float $duration, float $microseconds): void
    {
        Sleep::fake();

        $sleep = Sleep::for($duration)->milliseconds();

        $this->assertSame($microseconds, $sleep->duration->totalMicroseconds);
    }

    public function testItCanSpecifyMillisecond(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(1)->millisecond();

        $this->assertSame(1_000.0, (float) $sleep->duration->totalMicroseconds);
    }

    #[TestWith([1.5, 1.0])]
    #[TestWith([0.000001, 0.0])]
    public function testItCanSpecifyMicroseconds(float $duration, float $microseconds): void
    {
        Sleep::fake();

        $sleep = Sleep::for($duration)->microseconds();

        // Truncated as microseconds is the smallest unit supported...
        $this->assertSame($microseconds, $sleep->duration->totalMicroseconds);
    }

    public function testItCanSpecifyMicrosecond(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(1)->microsecond();

        $this->assertSame(1.0, (float) $sleep->duration->totalMicroseconds);
    }

    public function testItCanChainDurations(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(1)->second()
            ->and(500)->microseconds();

        $this->assertSame(1000500.0, (float) $sleep->duration->totalMicroseconds);
    }

    public function testItCanUseDateInterval(): void
    {
        Sleep::fake();

        $sleep = Sleep::for(CarbonInterval::seconds(1)->addMilliseconds(5));

        $this->assertSame(1_005_000.0, (float) $sleep->duration->totalMicroseconds);
    }

    public function testItThrowsForUnknownTimeUnit(): void
    {
        try {
            Sleep::for(5);
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertSame('Unknown duration unit.', $e->getMessage());
        }
    }

    public function testItCanAssertSequence(): void
    {
        Sleep::fake();

        Sleep::for(5)->seconds();
        Sleep::for(1)->seconds()->and(5)->microsecond();

        Sleep::assertSequence([
            Sleep::for(5)->seconds(),
            Sleep::for(1)->seconds()->and(5)->microsecond(),
        ]);
    }

    public function testItFailsSequenceAssertion(): void
    {
        Sleep::fake();

        Sleep::for(5)->seconds();
        Sleep::for(1)->seconds()->and(5)->microseconds();

        try {
            Sleep::assertSequence([
                Sleep::for(5)->seconds(),
                Sleep::for(9)->seconds()->and(8)->milliseconds(),
            ]);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected sleep duration of [9 seconds 8 milliseconds] but actually slept for [1 second 5 microseconds].\nFailed asserting that false is true.", $e->getMessage());
        }
    }

    public function testItCanUseSleep(): void
    {
        Sleep::fake();

        Sleep::sleep(3);

        Sleep::assertSequence([
            Sleep::for(3)->seconds(),
        ]);
    }

    public function testItCanUseUSleep(): void
    {
        Sleep::fake();

        Sleep::usleep(3);

        Sleep::assertSequence([
            Sleep::for(3)->microseconds(),
        ]);
    }

    public function testItCanSleepTillGivenTime(): void
    {
        Sleep::fake();
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        Sleep::until($now->addMinute());

        Sleep::assertSequence([
            Sleep::for(60)->seconds(),
        ]);
    }

    public function testItCanSleepTillGivenTimestamp(): void
    {
        Sleep::fake();
        CarbonImmutable::setTestNow($today = CarbonImmutable::today());

        Sleep::until($today->addMinute()->getTimestamp());

        Sleep::assertSequence([
            Sleep::for(60)->seconds(),
        ]);
    }

    public function testItCanSleepTillGivenTimestampAsString(): void
    {
        Sleep::fake();
        CarbonImmutable::setTestNow($today = CarbonImmutable::today());

        Sleep::until((string) $today->addMinute()->getTimestamp());

        Sleep::assertSequence([
            Sleep::for(60)->seconds(),
        ]);
    }

    public function testItCanSleepTillGivenTimestampAsStringWithMilliseconds(): void
    {
        Sleep::fake();
        Carbon::setTestNow('2000-01-01 00:00:00.000'); // 946684800

        Sleep::until('946684899.123');

        Sleep::assertSequence([
            Sleep::for(1)->minute()
                ->and(39)->seconds()
                ->and(123)->milliseconds(),
        ]);
    }

    public function testItSleepsForZeroTimeWithNegativeDateTime(): void
    {
        Sleep::fake();
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        Sleep::until($now->subMinutes(100));

        Sleep::assertSequence([
            Sleep::for(0)->seconds(),
        ]);
    }

    public function testSleepingForZeroTime(): void
    {
        Sleep::fake();

        Sleep::for(0)->seconds();

        try {
            Sleep::assertSequence([
                Sleep::for(1)->seconds(),
            ]);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected sleep duration of [1 second] but actually slept for [0 microseconds].\nFailed asserting that false is true.", $e->getMessage());
        }
    }

    public function testItFailsWhenSequenceContainsTooManySleeps(): void
    {
        Sleep::fake();

        Sleep::for(1)->seconds();

        try {
            Sleep::assertSequence([
                Sleep::for(1)->seconds(),
                Sleep::for(1)->seconds(),
            ]);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [2] sleeps but found [1].\nFailed asserting that 1 is identical to 2.", $e->getMessage());
        }
    }

    public function testSilentlySetsDurationToZeroForNegativeValues(): void
    {
        Sleep::fake();

        Sleep::for(-1)->seconds();

        Sleep::assertSequence([
            Sleep::for(0)->seconds(),
        ]);
    }

    public function testItDoesntCaptureAssertionInstances(): void
    {
        Sleep::fake();

        Sleep::for(1)->second();

        Sleep::assertSequence([
            Sleep::for(1)->second(),
        ]);

        try {
            Sleep::assertSequence([
                Sleep::for(1)->second(),
                Sleep::for(1)->second(),
            ]);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [2] sleeps but found [1].\nFailed asserting that 1 is identical to 2.", $e->getMessage());
        }
    }

    public function testAssertNeverSlept(): void
    {
        Sleep::fake();

        Sleep::assertNeverSlept();

        Sleep::for(1)->seconds();

        try {
            Sleep::assertNeverSlept();
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [0] sleeps but found [1].\nFailed asserting that 1 is identical to 0.", $e->getMessage());
        }
    }

    public function testAssertNeverAgainstZeroSecondSleep(): void
    {
        Sleep::fake();

        Sleep::assertNeverSlept();

        Sleep::for(0)->seconds();

        try {
            Sleep::assertNeverSlept();
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [0] sleeps but found [1].\nFailed asserting that 1 is identical to 0.", $e->getMessage());
        }
    }

    public function testItCanAssertNoSleepingOccurred(): void
    {
        Sleep::fake();

        Sleep::assertInsomniac();

        Sleep::for(0)->second();

        // we still have not slept...
        Sleep::assertInsomniac();

        Sleep::for(1)->second();

        try {
            Sleep::assertInsomniac();
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Unexpected sleep duration of [1 second] found.\nFailed asserting that 1000000 is identical to 0.", $e->getMessage());
        }
    }

    public function testItCanAssertSleepCount(): void
    {
        Sleep::fake();

        Sleep::assertSleptTimes(0);

        Sleep::for(1)->second();

        Sleep::assertSleptTimes(1);

        try {
            Sleep::assertSleptTimes(0);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [0] sleeps but found [1].\nFailed asserting that 1 is identical to 0.", $e->getMessage());
        }

        try {
            Sleep::assertSleptTimes(2);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected [2] sleeps but found [1].\nFailed asserting that 1 is identical to 2.", $e->getMessage());
        }
    }

    public function testAssertSlept(): void
    {
        Sleep::fake();

        Sleep::assertSlept(fn (): bool => true, 0);

        try {
            Sleep::assertSlept(fn (): bool => true);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("The expected sleep was found [0] times instead of [1].\nFailed asserting that 0 is identical to 1.", $e->getMessage());
        }

        Sleep::for(5)->seconds();

        Sleep::assertSlept(fn (CarbonInterval $duration): bool => (float) $duration->totalSeconds === 5.0);

        try {
            Sleep::assertSlept(fn (CarbonInterval $duration): bool => (float) $duration->totalSeconds === 5.0, 2);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("The expected sleep was found [1] times instead of [2].\nFailed asserting that 1 is identical to 2.", $e->getMessage());
        }

        try {
            Sleep::assertSlept(fn (CarbonInterval $duration): bool => (float) $duration->totalSeconds === 6.0);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertSame("The expected sleep was found [0] times instead of [1].\nFailed asserting that 0 is identical to 1.", $e->getMessage());
        }
    }

    public function testItCanCreateMacrosViaMacroable(): void
    {
        Sleep::fake();

        Sleep::macro('forSomeConfiguredAmountOfTime', static function (): Sleep {
            return Sleep::for(3)->seconds();
        });

        Sleep::macro('useSomeOtherAmountOfTime', function (): Sleep {
            /** @var Sleep $this */
            return $this->duration(1.234)->seconds();
        });

        Sleep::macro('andSomeMoreGranularControl', function (): Sleep {
            /** @var Sleep $this */
            return $this->and(567)->microseconds();
        });

        // A static macro can be referenced
        $sleep = Sleep::forSomeConfiguredAmountOfTime();
        $this->assertSame(3000000.0, (float) $sleep->duration->totalMicroseconds);

        // A macro can specify a new duration
        $sleep = $sleep->useSomeOtherAmountOfTime();
        $this->assertSame(1234000.0, (float) $sleep->duration->totalMicroseconds);

        // A macro can supplement an existing duration
        $sleep = $sleep->andSomeMoreGranularControl();
        $this->assertSame(1234567.0, (float) $sleep->duration->totalMicroseconds);
    }

    public function testItCanReplacePreviouslyDefinedDurations(): void
    {
        Sleep::fake();

        Sleep::macro('setDuration', function (DateInterval|float|int $duration): Sleep {
            return $this->duration($duration);
        });

        $sleep = Sleep::for(1)->second();
        $this->assertSame(1000000.0, (float) $sleep->duration->totalMicroseconds);

        $sleep->setDuration(2)->second();
        $this->assertSame(2000000.0, (float) $sleep->duration->totalMicroseconds);

        $sleep->setDuration(500)->milliseconds();
        $this->assertSame(500000.0, (float) $sleep->duration->totalMicroseconds);
    }

    public function testItCanSleepConditionallyWhen(): void
    {
        Sleep::fake();

        // Control test
        Sleep::assertSlept(fn (): bool => true, 0);
        Sleep::for(1)->second();
        Sleep::assertSlept(fn (): bool => true, 1);
        Sleep::fake();
        Sleep::assertSlept(fn (): bool => true, 0);

        // Reset
        Sleep::fake();

        // Will not sleep if `when()` yields `false`
        Sleep::for(1)->second()->when(false);
        Sleep::for(1)->second()->when(fn (): bool => false);

        // Will not sleep if `unless()` yields `true`
        Sleep::for(1)->second()->unless(true);
        Sleep::for(1)->second()->unless(fn (): bool => true);

        // Finish 'do not sleep' tests - assert no sleeping occurred
        Sleep::assertSlept(fn (): bool => true, 0);

        // Will sleep if `when()` yields `true`
        Sleep::for(1)->second()->when(true);
        Sleep::assertSlept(fn (): bool => true, 1);
        Sleep::for(1)->second()->when(fn (): bool => true);
        Sleep::assertSlept(fn (): bool => true, 2);

        // Will sleep if `unless()` yields `false`
        Sleep::for(1)->second()->unless(false);
        Sleep::assertSlept(fn (): bool => true, 3);
        Sleep::for(1)->second()->unless(fn (): bool => false);
        Sleep::assertSlept(fn (): bool => true, 4);
    }

    public function testItCanRegisterCallbacksToRunInTests(): void
    {
        $countA = 0;
        $countB = 0;
        Sleep::fake();
        Sleep::whenFakingSleep(function (CarbonInterval $duration) use (&$countA): void {
            $countA += $duration->totalMilliseconds;
        });
        Sleep::whenFakingSleep(function (CarbonInterval $duration) use (&$countB): void {
            $countB += $duration->totalMilliseconds;
        });

        Sleep::for(1)->millisecond();
        Sleep::for(2)->millisecond();

        Sleep::assertSequence([
            Sleep::for(1)->millisecond(),
            Sleep::for(2)->millisecond(),
        ]);

        $this->assertSame(3.0, (float) $countA);
        $this->assertSame(3.0, (float) $countB);
    }

    public function testItDoesntRunCallbacksWhenNotFaking(): void
    {
        $called = false;
        Sleep::whenFakingSleep(function () use (&$called): void {
            $called = true;
        });

        Sleep::for(1)->millisecond();

        $this->assertFalse($called);
    }

    public function testItDoesNotSyncCarbon(): void
    {
        Carbon::setTestNow('2000-01-01 00:00:00');
        Sleep::fake();

        Sleep::for(5)->minutes()
            ->and(3)->seconds();

        Sleep::assertSequence([
            Sleep::for(303)->seconds(),
        ]);
        $this->assertSame('2000-01-01 00:00:00', Date::now()->toDateTimeString());
    }

    public function testItCanSyncCarbon(): void
    {
        Carbon::setTestNow('2000-01-01 00:00:00');
        Sleep::fake();
        Sleep::syncWithCarbon();

        Sleep::for(5)->minutes()
            ->and(3)->seconds();

        Sleep::assertSequence([
            Sleep::for(303)->seconds(),
        ]);
        $now = Date::now();

        $this->assertSame(CarbonImmutable::class, $now::class);
        $this->assertSame('2000-01-01 00:05:03', $now->toDateTimeString());
    }

    public function testItCanSyncCarbonUsingACustomImmutableClass(): void
    {
        Date::use(BaseCarbonImmutable::class);
        Carbon::setTestNow('2000-01-01 00:00:00');
        Sleep::fake();
        Sleep::syncWithCarbon();

        Sleep::for(5)->minutes()
            ->and(3)->seconds();

        $now = Date::now();

        $this->assertSame(BaseCarbonImmutable::class, $now::class);
        $this->assertSame('2000-01-01 00:05:03', $now->toDateTimeString());
    }

    #[TestWith([
        'syncWithCarbon' => true,
        'datetime' => '2000-01-01 00:05:03',
    ])]
    #[TestWith([
        'syncWithCarbon' => false,
        'datetime' => '2000-01-01 00:00:00',
    ])]
    public function testFakeCanSetSyncWithCarbon(bool $syncWithCarbon, string $datetime): void
    {
        Carbon::setTestNow('2000-01-01 00:00:00');
        Sleep::fake(syncWithCarbon: $syncWithCarbon);

        Sleep::for(5)->minutes()
            ->and(3)->seconds();

        Sleep::assertSequence([
            Sleep::for(303)->seconds(),
        ]);
        $this->assertSame($datetime, Date::now()->toDateTimeString());
    }

    public function testItCanPreventStraySleeping(): void
    {
        $this->assertFalse(Sleep::preventingStraySleeping());

        Sleep::preventStraySleeping();

        $this->assertTrue(Sleep::preventingStraySleeping());

        $this->assertSame(
            'completed',
            Sleep::for(1)->second()->while(fn (): bool => false)->then(fn (): string => 'completed'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attempted to sleep for [1000ms] without faking.');

        Sleep::for(1)->second();
    }

    public function testFakeWorksWhenPreventingStray(): void
    {
        Sleep::preventStraySleeping();
        Sleep::fake();

        $this->assertFalse(Sleep::preventingStraySleeping());

        Sleep::for(1)->second();

        Sleep::assertSleptTimes(1);
    }

    public function testFakeDoesNotNeedToSyncWithCarbon(): void
    {
        Carbon::setTestNow('2000-01-01 00:00:00');
        Sleep::fake();

        Sleep::for(5)->minutes()
            ->and(3)->seconds();

        Sleep::assertSequence([
            Sleep::for(303)->seconds(),
        ]);
        $this->assertSame('2000-01-01 00:00:00', Date::now()->toDateTimeString());
    }
}
