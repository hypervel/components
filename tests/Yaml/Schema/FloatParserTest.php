<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Schema\FloatParser;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;

use function pack;
use function str_repeat;

class FloatParserTest extends TestCase
{
    #[DataProvider('finiteFloats')]
    public function testParsesFiniteFloats(string $source, float $expected, bool $sexagesimal = false): void
    {
        $value = $sexagesimal
            ? FloatParser::parseSexagesimal($source)
            : FloatParser::parse($source);

        $this->assertSame($expected, $value);
        $this->assertSame(pack('E', $expected), pack('E', $value));
    }

    /**
     * Provide finite spellings and base-60 values that require one rounding step.
     */
    public static function finiteFloats(): iterable
    {
        yield 'integer spelling' => ['1', 1.0];
        yield 'trailing dot' => ['1.', 1.0];
        yield 'leading dot' => ['+.25', 0.25];
        yield 'signed exponent' => ['-1.0e+3', -1000.0];
        yield 'negative zero' => ['-0.0', -0.0];
        yield 'smallest subnormal' => ['5e-324', 5e-324];
        yield 'underflow retains negative sign' => ['-1e-999', -0.0];
        yield 'maximum finite' => ['1.7976931348623157e+308', PHP_FLOAT_MAX];
        yield 'base-60 fraction' => ['+1:01.25', 61.25, true];
        yield 'base-60 negative zero' => ['-0:00.0', -0.0, true];
        yield 'base-60 empty fraction' => ['0:01.', 1.0, true];
        yield 'base-60 single rounding' => ['999999999999999:59.5', 59999999999999999.5, true];
        yield 'base-60 beyond native integer' => ['18446744073709551615:59.25', 1106804644422573096959.25, true];
    }

    #[DataProvider('overflowingFloats')]
    public function testRejectsOverflow(string $source, bool $sexagesimal = false): void
    {
        $this->expectException(OverflowException::class);

        if ($sexagesimal) {
            FloatParser::parseSexagesimal($source);
        } else {
            FloatParser::parse($source);
        }
    }

    /**
     * Provide finite decimal spellings outside the native float range.
     */
    public static function overflowingFloats(): iterable
    {
        yield 'positive overflow' => ['1.8e+308'];
        yield 'negative overflow' => ['-1e999'];
        yield 'base-60 overflow' => [str_repeat('9', 308) . ':59.5', true];
    }
}
