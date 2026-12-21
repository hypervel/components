<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Carbon\CarbonInterval;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Engine\Coroutine;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Traits\Macroable;
use PHPUnit\Framework\Assert as PHPUnit;
use RuntimeException;

use function array_shift;
use function count;
use function date_default_timezone_get;
use function is_numeric;
use function round;
use function sleep;
use function usleep;
use function vsprintf;

class Sleep
{
    use Macroable;

    /**
     * The fake sleep callbacks.
     *
     * @var list<callable>
     */
    public static array $fakeSleepCallbacks = [];

    /**
     * Keep Carbon's "now" in sync when sleeping.
     */
    protected static bool $syncWithCarbon = false;

    /**
     * The total duration to sleep.
     */
    public CarbonInterval $duration;

    /**
     * The callback that determines if sleeping should continue.
     */
    public ?Closure $while = null;

    /**
     * The pending duration to sleep.
     */
    protected float|int|null $pending = null;

    /**
     * Indicates that all sleeping should be faked.
     */
    protected static bool $fake = false;

    /**
     * The sequence of sleep durations encountered while faking.
     *
     * @var array<int, CarbonInterval>
     */
    protected static array $sequence = [];

    /**
     * Indicates that an exception should be thrown if any sleep is not faked.
     */
    protected static bool $preventStraySleeping = false;

    /**
     * Indicates if the instance should sleep.
     */
    protected bool $shouldSleep = true;

    /**
     * Indicates if the instance already slept via `then()`.
     */
    protected bool $alreadySlept = false;

    /**
     * Create a new class instance.
     */
    public function __construct(DateInterval|float|int $duration)
    {
        $this->duration($duration);
    }

    /**
     * Sleep for the given duration.
     */
    public static function for(DateInterval|float|int $duration): static
    {
        return new static($duration);
    }

    /**
     * Sleep until the given timestamp.
     */
    public static function until(DateTimeInterface|float|int|string $timestamp): static
    {
        if (is_numeric($timestamp)) {
            $timestamp = Date::createFromTimestamp($timestamp, date_default_timezone_get());
        }

        return new static(Date::now()->diff($timestamp));
    }

    /**
     * Sleep for the given number of microseconds.
     */
    public static function usleep(int $duration): static
    {
        return (new static($duration))->microseconds();
    }

    /**
     * Sleep for the given number of seconds.
     */
    public static function sleep(float|int $duration): static
    {
        return (new static($duration))->seconds();
    }

    /**
     * Sleep for the given duration. Replaces any previously defined duration.
     *
     * @return $this
     */
    protected function duration(DateInterval|float|int $duration): static
    {
        if (! $duration instanceof DateInterval) {
            $this->duration = CarbonInterval::microsecond(0);

            $this->pending = $duration;
        } else {
            $duration = CarbonInterval::instance($duration);

            if ($duration->totalMicroseconds < 0) {
                $duration = CarbonInterval::seconds(0);
            }

            $this->duration = $duration;
            $this->pending = null;
        }

        return $this;
    }

    /**
     * Sleep for the given number of minutes.
     *
     * @return $this
     */
    public function minutes(): static
    {
        // Build numeric intervals so tiny durations are never parsed from scientific notation.
        $this->duration->add(minutes($this->pullPending()));

        return $this;
    }

    /**
     * Sleep for one minute.
     *
     * @return $this
     */
    public function minute(): static
    {
        return $this->minutes();
    }

    /**
     * Sleep for the given number of seconds.
     *
     * @return $this
     */
    public function seconds(): static
    {
        $this->duration->add(seconds($this->pullPending()));

        return $this;
    }

    /**
     * Sleep for one second.
     *
     * @return $this
     */
    public function second(): static
    {
        return $this->seconds();
    }

    /**
     * Sleep for the given number of milliseconds.
     *
     * @return $this
     */
    public function milliseconds(): static
    {
        $this->duration->add(microseconds(round($this->pullPending() * Carbon::MICROSECONDS_PER_MILLISECOND)));

        return $this;
    }

    /**
     * Sleep for one millisecond.
     *
     * @return $this
     */
    public function millisecond(): static
    {
        return $this->milliseconds();
    }

    /**
     * Sleep for the given number of microseconds.
     *
     * @return $this
     */
    public function microseconds(): static
    {
        $this->duration->add(microseconds($this->pullPending()));

        return $this;
    }

    /**
     * Sleep for one microsecond.
     *
     * @return $this
     */
    public function microsecond(): static
    {
        return $this->microseconds();
    }

    /**
     * Add additional time to sleep for.
     *
     * @return $this
     */
    public function and(float|int $duration): static
    {
        $this->pending = $duration;

        return $this;
    }

    /**
     * Sleep while a given callback returns "true".
     *
     * @return $this
     */
    public function while(Closure $callback): static
    {
        $this->while = $callback;

        return $this;
    }

    /**
     * Specify a callback that should be executed after sleeping.
     */
    public function then(callable $then): mixed
    {
        try {
            $this->goodnight();
        } finally {
            // Destruction must not repeat a failed or canceled sleep attempt.
            $this->alreadySlept = true;
        }

        return $then();
    }

    /**
     * Handle the object's destruction.
     */
    public function __destruct()
    {
        $this->goodnight();
    }

    /**
     * Sleep for the configured duration.
     *
     * @throws RuntimeException
     */
    protected function goodnight(): void
    {
        if ($this->alreadySlept || ! $this->shouldSleep) {
            return;
        }

        if ($this->pending !== null) {
            throw new RuntimeException('Unknown duration unit.');
        }

        $while = $this->while ?: function (): bool {
            static $return = [true, false];

            return array_shift($return);
        };

        if (static::$fake) {
            while ($while()) {
                static::$sequence[] = $this->duration;

                if (static::$syncWithCarbon) {
                    Carbon::setTestNow(Date::now()->add($this->duration));
                }

                foreach (static::$fakeSleepCallbacks as $callback) {
                    $callback($this->duration);
                }
            }

            return;
        }

        // Preserve the date bounds of until() intervals and reuse the complete
        // duration on every iteration.
        $seconds = (int) $this->duration->totalSeconds;
        $microseconds = (int) $this->duration->totalMicroseconds - $seconds * Carbon::MICROSECONDS_PER_SECOND;

        while ($while()) {
            if (static::$preventStraySleeping) {
                $this->shouldNotSleep();

                throw new RuntimeException('Attempted to sleep for [' . $this->duration->totalMilliseconds . 'ms] without faking.');
            }

            // @phpstan-ignore hypervel.rawSleep (the Sleep implementation itself)
            if ($seconds > 0 && sleep($seconds) !== 0 && Coroutine::isCanceled()) {
                // Sleeping again would hide the coroutine's cancellation from its caller.
                return;
            }

            if ($microseconds > 0) {
                // @phpstan-ignore hypervel.rawSleep (the Sleep implementation itself)
                usleep($microseconds);

                if (Coroutine::isCanceled()) {
                    return;
                }
            }
        }
    }

    /**
     * Resolve the pending duration.
     *
     * @throws RuntimeException
     */
    protected function pullPending(): float|int
    {
        if ($this->pending === null) {
            $this->shouldNotSleep();

            throw new RuntimeException('No duration specified.');
        }

        if ($this->pending < 0) {
            $this->pending = 0;
        }

        return tap($this->pending, function (): void {
            $this->pending = null;
        });
    }

    /**
     * Stay awake and capture any attempts to sleep.
     *
     * Sleep fakes persist in static state for the worker lifetime and affect
     * every subsequent sleep call.
     */
    #[TestsOnly]
    public static function fake(bool $value = true, bool $syncWithCarbon = false): void
    {
        static::$fake = $value;

        static::$sequence = [];
        static::$fakeSleepCallbacks = [];
        static::$syncWithCarbon = $syncWithCarbon;
        static::$preventStraySleeping = false;
    }

    /**
     * Indicate that an exception should be thrown if any sleep is not faked.
     *
     * The flag persists in static state for the worker lifetime and affects
     * every subsequent unfaked sleep call.
     */
    #[TestsOnly]
    public static function preventStraySleeping(bool $prevent = true): void
    {
        static::$preventStraySleeping = $prevent;
    }

    /**
     * Determine if stray sleeps are being prevented.
     */
    public static function preventingStraySleeping(): bool
    {
        return static::$preventStraySleeping;
    }

    /**
     * Assert a given amount of sleeping occurred a specific number of times.
     */
    public static function assertSlept(Closure $expected, int $times = 1): void
    {
        $count = (new Collection(static::$sequence))->filter($expected)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            "The expected sleep was found [{$count}] times instead of [{$times}]."
        );
    }

    /**
     * Assert sleeping occurred a given number of times.
     */
    public static function assertSleptTimes(int $expected): void
    {
        PHPUnit::assertSame($expected, $count = count(static::$sequence), "Expected [{$expected}] sleeps but found [{$count}].");
    }

    /**
     * Assert the given sleep sequence was encountered.
     *
     * @param array<int, null|Sleep> $sequence
     */
    public static function assertSequence(array $sequence): void
    {
        try {
            static::assertSleptTimes(count($sequence));

            (new Collection($sequence))
                ->zip(static::$sequence)
                ->eachSpread(function (?Sleep $expected, CarbonInterval $actual): void {
                    if ($expected === null) {
                        return;
                    }

                    PHPUnit::assertTrue(
                        $expected->shouldNotSleep()->duration->equalTo($actual),
                        vsprintf('Expected sleep duration of [%s] but actually slept for [%s].', [
                            $expected->duration->cascade()->forHumans([
                                'options' => 0,
                                'minimumUnit' => 'microsecond',
                            ]),
                            $actual->cascade()->forHumans([
                                'options' => 0,
                                'minimumUnit' => 'microsecond',
                            ]),
                        ])
                    );
                });
        } finally {
            foreach ($sequence as $expected) {
                if ($expected instanceof self) {
                    $expected->shouldNotSleep();
                }
            }
        }
    }

    /**
     * Assert that no sleeping occurred.
     */
    public static function assertNeverSlept(): void
    {
        static::assertSleptTimes(0);
    }

    /**
     * Assert that no sleeping occurred.
     */
    public static function assertInsomniac(): void
    {
        if (static::$sequence === []) {
            PHPUnit::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType (intentional for assertion count)
        }

        foreach (static::$sequence as $duration) {
            PHPUnit::assertSame(0, (int) $duration->totalMicroseconds, vsprintf('Unexpected sleep duration of [%s] found.', [
                $duration->cascade()->forHumans([
                    'options' => 0,
                    'minimumUnit' => 'microsecond',
                ]),
            ]));
        }
    }

    /**
     * Indicate that the instance should not sleep.
     *
     * @return $this
     */
    protected function shouldNotSleep(): static
    {
        $this->shouldSleep = false;

        return $this;
    }

    /**
     * Only sleep when the given condition is true.
     *
     * @return $this
     */
    public function when(bool|Closure $condition): static
    {
        $this->shouldSleep = (bool) value($condition, $this);

        return $this;
    }

    /**
     * Don't sleep when the given condition is true.
     *
     * @return $this
     */
    public function unless(bool|Closure $condition): static
    {
        return $this->when(! value($condition, $this));
    }

    /**
     * Specify a callback that should be invoked when faking sleep within a test.
     *
     * The callback persists in static state for the worker lifetime and runs
     * for every subsequent faked sleep.
     */
    #[TestsOnly]
    public static function whenFakingSleep(callable $callback): void
    {
        static::$fakeSleepCallbacks[] = $callback;
    }

    /**
     * Indicate that Carbon's "now" should be kept in sync when sleeping.
     *
     * The flag persists in static state for the worker lifetime and affects
     * every subsequent faked sleep.
     */
    #[TestsOnly]
    public static function syncWithCarbon(bool $value = true): void
    {
        static::$syncWithCarbon = $value;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$fake = false;
        static::$sequence = [];
        static::$fakeSleepCallbacks = [];
        static::$syncWithCarbon = false;
        static::$preventStraySleeping = false;

        static::flushMacros();
    }
}
