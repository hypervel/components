<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use DateTimeImmutable;
use DateTimeZone;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Schema\TimestampParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function ini_set;
use function str_repeat;

class TimestampParserTest extends TestCase
{
    #[DataProvider('timestamps')]
    public function testParsesAndFormatsExactTimestamps(string $source, string $expected, ?string $microseconds): void
    {
        $this->assertTrue(TimestampParser::matches($source));
        $value = TimestampParser::parse($source);

        if ($microseconds === null) {
            $this->assertSame($expected, $value);
        } else {
            $this->assertInstanceOf(DateTimeImmutable::class, $value);
            $this->assertSame($microseconds, $value->format('u'));
        }

        $this->assertSame($expected, TimestampParser::format($value));
        $this->assertSame(TimestampParser::canonicalKey($value), TimestampParser::canonicalKey($expected));
    }

    /**
     * Provide timestamp spellings, precise fractions and representable year boundaries.
     */
    public static function timestamps(): iterable
    {
        yield 'date only' => ['2002-12-14', '2002-12-14', '000000'];
        yield 'canonical' => ['2001-12-15T02:59:43.1Z', '2001-12-15T02:59:43.1Z', '100000'];
        yield 'offset preserved' => ['2001-12-14t21:59:43.10-05:00', '2001-12-14T21:59:43.1-05:00', '100000'];
        yield 'space separated offset' => ['2001-12-14 21:59:43.10 -5', '2001-12-14T21:59:43.1-05:00', '100000'];
        yield 'absent offset is UTC' => ['2001-12-15 2:59:43.10', '2001-12-15T02:59:43.1Z', '100000'];
        yield 'short date fields with time' => ["2001-2-3\t4:05:06\t+1:30", '2001-02-03T04:05:06+01:30', '000000'];
        yield 'empty fraction' => ['2001-12-15T00:00:00.Z', '2001-12-15', '000000'];
        yield 'exact fraction at midnight' => ['2001-12-15T00:00:00.000001Z', '2001-12-15T00:00:00.000001Z', '000001'];
        yield 'redundant precision' => ['2001-12-15T00:00:00.123456000Z', '2001-12-15T00:00:00.123456Z', '123456'];
        yield 'high precision' => ['2001-12-15T00:00:00.123456700Z', '2001-12-15T00:00:00.1234567Z', null];
        yield 'high precision at midnight' => ['2001-12-15T00:00:00.000000001Z', '2001-12-15T00:00:00.000000001Z', null];
        yield 'year zero leap day' => ['0000-02-29', '0000-02-29', '000000'];
        yield 'minimum local year' => ['0000-01-01T00:00:00+01:00', '0000-01-01T00:00:00+01:00', '000000'];
        yield 'maximum local year' => ['9999-12-31T23:59:59-01:00', '9999-12-31T23:59:59-01:00', '000000'];
        yield 'precise boundary year' => ['9999-12-31T23:59:59.1234567-01:00', '9999-12-31T23:59:59.1234567-01:00', null];
        yield 'largest offset' => ['2001-12-15T00:00:00+23:59', '2001-12-15T00:00:00+23:59', '000000'];
        yield 'negative zero offset' => ['2001-12-15T00:00:00-00:00', '2001-12-15', '000000'];
    }

    #[DataProvider('invalidTimestamps')]
    public function testRejectsInvalidTimestamps(string $source, bool $matches): void
    {
        $this->assertSame($matches, TimestampParser::matches($source));
        $this->expectException(InvalidArgumentException::class);

        TimestampParser::parse($source);
    }

    /**
     * Separate malformed timestamp grammar from invalid calendar and offset fields.
     */
    public static function invalidTimestamps(): iterable
    {
        yield 'short date without time' => ['2001-2-3', false];
        yield 'short minute and second' => ['2001-12-15T2:9:3', false];
        yield 'space after T' => ['2001-12-15T 02:59:43', false];
        yield 'missing seconds' => ['2001-12-15T02:59', false];
        yield 'trailing newline' => ["2001-12-15\n", false];
        yield 'expanded year' => ['10000-01-01', false];
        yield 'invalid leap day' => ['2001-02-29', true];
        yield 'century is not a leap year' => ['1900-02-29', true];
        yield 'invalid month length' => ['2001-04-31', true];
        yield 'zero day' => ['2001-01-00', true];
        yield 'zero month' => ['2001-00-01', true];
        yield 'large month' => ['2001-13-01', true];
        yield 'hour rollover' => ['2001-01-01T24:00:00', true];
        yield 'minute rollover' => ['2001-01-01T00:60:00', true];
        yield 'leap second' => ['2001-01-01T00:00:60', true];
        yield 'offset minutes' => ['2001-01-01T00:00:00+14:60', true];
        yield 'offset hours' => ['2001-01-01T00:00:00+24:00', true];
    }

    public function testComparesEquivalentOffsetsWithoutLosingFractionalPrecision(): void
    {
        $this->assertSame(
            TimestampParser::canonicalKey('2001-12-15T02:59:43.123456789Z'),
            TimestampParser::canonicalKey('2001-12-14T21:59:43.123456789000-05:00'),
        );
        $this->assertNotSame(
            TimestampParser::canonicalKey('2001-12-15T02:59:43.123456789Z'),
            TimestampParser::canonicalKey('2001-12-15T02:59:43.123456788Z'),
        );
        $this->assertSame('-1:25', TimestampParser::canonicalKey('1969-12-31T23:59:59.250Z'));
        $this->assertSame('-62167222800:', TimestampParser::canonicalKey('0000-01-01T00:00:00+01:00'));
    }

    public function testMatchesLongFractionalTimestampsWithoutLosingTheGrammarBoundary(): void
    {
        $source = '2001-12-15T02:59:43.' . str_repeat('1', 300000) . 'Z';

        $this->assertTrue(TimestampParser::matches($source));
        $this->assertFalse(TimestampParser::matches($source . 'x'));
    }

    public function testReportsRegexEngineFailureInsteadOfRejectingTheTimestampGrammar(): void
    {
        $previous = ini_set('pcre.backtrack_limit', '10');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');

        try {
            TimestampParser::matches('2001-12-15T02:59:43.1Z');
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    public function testConvertsSubMinuteOffsetsToUTCWithoutRoundingTheInstant(): void
    {
        $date = new DateTimeImmutable('1900-01-01 00:00:00.123456', new DateTimeZone('+00:19:32'));

        $this->assertSame('1899-12-31T23:40:28.123456Z', TimestampParser::format($date));
        $this->assertSame(1172, $date->getOffset());
    }

    public function testRejectsNativeDatesOutsideTheYamlYearRange(): void
    {
        $date = (new DateTimeImmutable('9999-12-31T23:59:59-01:00'))->setTimezone(new DateTimeZone('UTC'));
        $this->expectException(InvalidArgumentException::class);

        TimestampParser::format($date);
    }
}
