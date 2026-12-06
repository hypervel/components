<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use Carbon\Exceptions\ImmutableException;
use Carbon\Exceptions\InvalidFormatException;
use Carbon\OverflowMode;
use DateTimeInterface;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\VarDumper\VarDumper;

use function method_exists;
use function preg_match_all;
use function ucfirst;
use function var_export;

class SupportCarbonImmutableTest extends TestCase
{
    public function testSqlTimestampParsingPreservesWarningsAndMicroseconds(): void
    {
        foreach ([CarbonImmutable::class, Carbon::class] as $class) {
            $format = 'Y-m-d H:i:s.u';
            $input = '2025-02-29 12:34:56.000007';
            $expected = BaseCarbonImmutable::createFromFormat($format, $input);
            $warnings = BaseCarbonImmutable::getLastErrors();

            $date = $class::createFromFormat($format, $input);

            $this->assertInstanceOf($class, $date);
            $this->assertSame($expected->format('Y-m-d H:i:s.u e'), $date->format('Y-m-d H:i:s.u e'));
            $this->assertSame($warnings, $class::getLastErrors());
            $class::createFromFormat('Y-m-d H:i:s', '2025-03-01 12:34:56');
            $this->assertFalse($class::getLastErrors());
        }
    }

    public function testSqlTimestampParsingConsultsTheConfiguredTestClock(): void
    {
        $calls = 0;
        $now = new CarbonImmutable('2026-01-01');
        $clock = static function () use (&$calls, $now): CarbonImmutable {
            ++$calls;
            return $now;
        };

        CarbonImmutable::withTestNow($clock, static fn () => CarbonImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56'));

        $this->assertSame(1, $calls);
    }

    public function testSqlTimestampParsingRetainsCarbonPropertyBehavior(): void
    {
        $mutable = Carbon::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56');
        $mutable->year = 2027;
        $this->assertSame('2027-01-02', $mutable->toDateString());

        $immutable = CarbonImmutable::createFromFormat('Y-m-d H:i:s', '2026-01-02 12:34:56');
        $this->expectException(ImmutableException::class);
        $immutable->year = 2027;
    }

    public function testMalformedSqlTimestampUsesCarbonsParseError(): void
    {
        $this->expectException(InvalidFormatException::class);
        CarbonImmutable::createFromFormat('Y-m-d H:i:s', 'not a timestamp');
    }

    public function testConstructionAndSerializationRetainHypervelClass(): void
    {
        $date = CarbonImmutable::parse('2026-07-22 12:34:56.123456', 'Pacific/Auckland');
        $serialized = 'return ' . var_export($date, true) . ';';
        $deserialized = eval($serialized);

        $this->assertSame(CarbonImmutable::class, $date::class);
        $this->assertInstanceOf(BaseCarbonImmutable::class, $date);
        $this->assertInstanceOf(DateTimeInterface::class, $date);
        $this->assertSame(CarbonImmutable::class, $deserialized::class);
        $this->assertSame('2026-07-22T12:34:56.123456+12:00', $date->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-07-22T00:34:56.123456Z', $date->jsonSerialize());
    }

    #[DataProvider('isoDateProvider')]
    public function testIsoSerializationMatchesCarbon(string $input, string $timezone): void
    {
        $expected = new BaseCarbonImmutable($input, $timezone);

        foreach ([new CarbonImmutable($input, $timezone), new Carbon($input, $timezone)] as $date) {
            $this->assertSame($expected->toJSON(), $date->toJSON());
            $this->assertSame($expected->toISOString(true), $date->toISOString(true));
            $this->assertSame($expected->format('Y-m-d H:i:s.u e'), $date->format('Y-m-d H:i:s.u e'));
        }
    }

    /**
     * Provide dates whose UTC conversion, validity or year representation differs.
     */
    public static function isoDateProvider(): array
    {
        return [
            'UTC' => ['2026-01-01 00:00:00.000000', 'UTC'],
            'offset crosses midnight' => ['2026-07-01 23:59:59.123456', 'America/New_York'],
            'year zero' => ['0000-01-01', 'UTC'],
            'negative year' => ['-0001-01-01', 'UTC'],
            'expanded year' => ['+10000-01-01', 'UTC'],
            'UTC crosses into expanded year' => ['9999-12-31 23:59:59', '-04:00'],
        ];
    }

    public function testIsoFormattingPreservesSubclassTokensWhenSerializingDates(): void
    {
        $date = new class('2026-07-22 12:34:56.123456', 'Pacific/Auckland') extends CarbonImmutable {
            /**
             * Customize the four-digit year token.
             */
            public static function getIsoUnits(): array
            {
                return ['YYYY' => static fn (): string => 'custom'] + parent::getIsoUnits();
            }
        };

        $this->assertSame('custom-07-22T00:34:56.123456Z', $date->toJSON());
    }

    public function testConditionableBehaviorRetainsImmutability(): void
    {
        $date = CarbonImmutable::parse('2026-07-22 12:34:56');
        $tomorrow = $date->when(true, fn (CarbonImmutable $value): CarbonImmutable => $value->addDay());

        $this->assertSame('2026-07-22', $date->toDateString());
        $this->assertSame('2026-07-23', $tomorrow->toDateString());
    }

    public function testDumpReturnsTheSameInstance(): void
    {
        $date = CarbonImmutable::parse('2026-07-22 12:34:56');
        $dumped = [];

        VarDumper::setHandler(function (mixed $value) use (&$dumped): void {
            $dumped[] = $value;
        });

        try {
            $result = $date->dump('context');
        } finally {
            VarDumper::setHandler(null);
        }

        $this->assertSame($date, $result);
        $this->assertSame([$date, 'context'], $dumped);
    }

    #[DataProvider('timeBasedIdProvider')]
    public function testCreateFromId(string $id, string $expected): void
    {
        $date = CarbonImmutable::createFromId($id);

        $this->assertSame(CarbonImmutable::class, $date::class);
        $this->assertSame($expected, $date->toDateTimeString('microsecond'));
    }

    public static function timeBasedIdProvider(): array
    {
        return [
            'ulid' => ['01DXH9C4P0ED4AGJJP9CRKQ55C', '2020-01-01 19:30:00.000000'],
            'uuid v1' => ['71513cb4-f071-11ed-a0cf-325096b39f47', '2023-05-12 03:02:34.147346'],
            'uuid v6' => ['1edf0746-5d1c-6ce8-88ad-e0cb4effa035', '2023-05-12 03:23:43.347428'],
            'uuid v7' => ['01880dfa-2825-72e4-acbb-b1e4981cf8af', '2023-05-12 03:21:18.117185'],
        ];
    }

    public function testCreateFromIdRejectsNonTimeBasedUuid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The given UUID is not time-based and cannot be converted to a date.');

        CarbonImmutable::createFromId('a0a2a2d2-0b87-4a18-83f2-2529882be2de');
    }

    #[DataProvider('dateUnitProvider')]
    public function testPlusAndMinusSupportEveryNamedUnit(string $unit): void
    {
        $date = CarbonImmutable::parse('2026-07-22 12:34:56.123456');
        $method = ucfirst($unit);
        $plus = $date->plus(...[$unit => 1]);
        $minus = $date->minus(...[$unit => 1]);

        $this->assertSame($date->{'add' . $method}()->format('Y-m-d H:i:s.u'), $plus->format('Y-m-d H:i:s.u'));
        $this->assertSame($date->{'sub' . $method}()->format('Y-m-d H:i:s.u'), $minus->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-07-22 12:34:56.123456', $date->format('Y-m-d H:i:s.u'));
    }

    public static function dateUnitProvider(): array
    {
        return [
            'years' => ['years'],
            'months' => ['months'],
            'weeks' => ['weeks'],
            'days' => ['days'],
            'hours' => ['hours'],
            'minutes' => ['minutes'],
            'seconds' => ['seconds'],
            'microseconds' => ['microseconds'],
        ];
    }

    #[DataProvider('overflowProvider')]
    public function testPlusAndMinusRespectOverflowSettings(
        string $method,
        string $unit,
        string $original,
        string $clamped,
        string $overflowed,
    ): void {
        $date = CarbonImmutable::parse($original)->settings(['monthOverflow' => false, 'yearOverflow' => false]);

        $this->assertSame($clamped, $date->{$method}(...[$unit => 1])->toDateString());
        $this->assertSame($overflowed, $date->{$method}(...[$unit => 1], overflow: true)->toDateString());
        $this->assertSame($original, $date->toDateString());
    }

    /**
     * Provide month and year overflow boundaries for both operations.
     */
    public static function overflowProvider(): array
    {
        return [
            'add month' => ['plus', 'months', '2026-01-31', '2026-02-28', '2026-03-03'],
            'subtract month' => ['minus', 'months', '2026-05-31', '2026-04-30', '2026-05-01'],
            'add year' => ['plus', 'years', '2024-02-29', '2025-02-28', '2025-03-01'],
            'subtract year' => ['minus', 'years', '2024-02-29', '2023-02-28', '2023-03-01'],
        ];
    }

    public function testPlusAndMinusSupportFractionalUnitsAndAnchorDays(): void
    {
        $date = CarbonImmutable::parse('2026-02-28 10:00:00');

        $this->assertSame('2026-03-31 11:30:00', $date->plus(months: 1, hours: 1.5, overflow: OverflowMode::AnchorDay, anchorDay: 31)->toDateTimeString());
        $this->assertSame('2026-01-31 08:30:00', $date->minus(months: 1, hours: 1.5, anchorDay: 31)->toDateTimeString());
    }

    public function testSmallFractionalUnitsCanBeCombinedWithCalendarDays(): void
    {
        $date = CarbonImmutable::parse('2026-03-07 12:00', 'America/New_York');

        $this->assertSame('2026-03-08 11:59:59.964001-04:00', $date->plus(days: 1, hours: -1e-5, seconds: 1e-6)->format('Y-m-d H:i:s.uP'));
        $this->assertSame('2026-03-06 12:00:00.035999-05:00', $date->minus(days: 1, hours: -1e-5, seconds: 1e-6)->format('Y-m-d H:i:s.uP'));
    }

    public function testAnAnchorRejectsIncompatibleOverflowEvenWithoutCalendarUnits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CarbonImmutable::now()->plus(hours: 1, overflow: false, anchorDay: 31);
    }

    public function testPlusAppliesYearsBeforeMonths(): void
    {
        $date = CarbonImmutable::parse('2024-02-29');

        $this->assertSame('2025-03-28', $date->plus(years: 1, months: 1, overflow: false)->toDateString());
    }

    public function testConversionsPreserveHypervelClassesAndDateState(): void
    {
        $immutable = CarbonImmutable::parse('2026-07-22 12:34:56.123456', 'Pacific/Auckland')
            ->locale('fr');

        $mutable = $immutable->toMutable();

        $this->assertSame(Carbon::class, $mutable::class);
        $this->assertSame($immutable, $immutable->toImmutable());
        $this->assertSame($immutable->format('Y-m-d H:i:s.u e'), $mutable->format('Y-m-d H:i:s.u e'));
        $this->assertSame('fr', $mutable->locale());
        $this->assertTrue(method_exists($mutable, 'plus'));
    }

    public function testImmutableSubclassRetainsLateStaticTypeAndIdentity(): void
    {
        $date = ImmutableCarbonSubclass::parse('2026-07-22 12:34:56');

        $this->assertSame($date, $date->toImmutable());
        $this->assertSame(ImmutableCarbonSubclass::class, $date->toImmutable()::class);
    }

    public function testMagicModifierMetadataMatchesRuntimeStaticType(): void
    {
        $docComment = (new ReflectionClass(CarbonImmutable::class))->getDocComment();

        $this->assertIsString($docComment);
        preg_match_all('/@method static ([A-Za-z][A-Za-z0-9]*)\(/', $docComment, $matches);
        $this->assertNotEmpty($matches[1]);

        $date = CarbonImmutable::parse('2026-07-22 12:34:56.123456');
        $subclass = ImmutableCarbonSubclass::parse('2026-07-22 12:34:56.123456');

        // Every corrected modifier is callable with its documented default arguments.
        foreach ($matches[1] as $method) {
            $this->assertSame(CarbonImmutable::class, $date->{$method}()::class, $method);
            $this->assertSame(ImmutableCarbonSubclass::class, $subclass->{$method}()::class, $method);
        }
    }
}

class ImmutableCarbonSubclass extends CarbonImmutable
{
}
