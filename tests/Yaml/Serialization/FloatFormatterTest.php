<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Serialization\FloatFormatter;
use PHPUnit\Framework\Attributes\DataProvider;

use function ini_get;
use function ini_set;
use function pack;

class FloatFormatterTest extends TestCase
{
    #[DataProvider('floatSpellings')]
    public function testFormatsValuesWithTheirFloatType(float $value, ?string $format, int $fractionDigits, string $expected): void
    {
        $this->assertSame($expected, FloatFormatter::format($value, $format, $fractionDigits));
    }

    /**
     * Provide float spellings and presentation hints.
     */
    public static function floatSpellings(): iterable
    {
        yield 'zero' => [0.0, null, 0, '0.0'];
        yield 'negative zero' => [-0.0, null, 0, '-0.0'];
        yield 'integral float' => [1.0, null, 0, '1.0'];
        yield 'small power of ten' => [10.0, null, 0, '10.0'];
        yield 'negative power of ten' => [-10.0, null, 0, '-10.0'];
        yield 'short integral mantissa' => [120.0, null, 0, '120.0'];
        yield 'negative short mantissa' => [-120.0, null, 0, '-120.0'];
        yield 'integral trailing zeros' => [1500.0, null, 0, '1500.0'];
        yield 'negative trailing zeros' => [-1500.0, null, 0, '-1500.0'];
        yield 'largest expanded exponent' => [1.0e15, null, 0, '1000000000000000.0'];
        yield 'negative expanded exponent' => [-1.0e15, null, 0, '-1000000000000000.0'];
        yield 'unexpanded exponent' => [1.0e16, null, 0, '1.0e+16'];
        yield 'native fixed high precision' => [10000000000000002.0, null, 0, '10000000000000002.0'];
        yield 'expanded fraction padding' => [10.0, null, 3, '10.000'];
        yield 'fraction padding' => [4.2, null, 3, '4.200'];
        yield 'no fraction truncation' => [4.215, null, 2, '4.215'];
        yield 'negative zero padding' => [-0.0, null, 2, '-0.00'];
        yield 'positive exponent' => [1.0e25, null, 0, '1.0e+25'];
        yield 'negative exponent' => [1.0e-5, null, 0, '1.0e-5'];
        yield 'exponents ignore padding' => [1.0e25, null, 3, '1.0e+25'];
        yield 'explicit scientific integral float' => [12.0, 'EXP', 3, '1.2e+1'];
        yield 'explicit scientific power of ten' => [10.0, 'EXP', 0, '1.0e+1'];
        yield 'explicit scientific fraction' => [-0.00123, 'EXP', 0, '-1.23e-3'];
        yield 'explicit scientific negative zero' => [-0.0, 'EXP', 0, '-0.0e+0'];
        yield 'base-60 integral float' => [61.0, 'TIME', 0, '1:01.0'];
        yield 'base-60 expanded exponent' => [10.0, 'TIME', 0, '0:10.0'];
        yield 'base-60 multiple components' => [-3601.0, 'TIME', 0, '-1:00:01.0'];
        yield 'base-60 fraction' => [0.00123, 'TIME', 0, '0:00.00123'];
        yield 'base-60 negative zero' => [-0.0, 'TIME', 0, '-0:00.0'];
        yield 'base-60 exact fraction' => [27272.061785246, 'TIME', 0, '7:34:32.061785246'];
        yield 'base-60 exponent fallback' => [1.0e25, 'TIME', 0, '1.0e+25'];
        yield 'infinity' => [INF, null, 0, '.inf'];
        yield 'negative infinity' => [-INF, 'TIME', 0, '-.inf'];
        yield 'not a number' => [NAN, 'EXP', 0, '.nan'];
    }

    #[DataProvider('finiteValues')]
    public function testFiniteOutputRoundTripsUnderAllNumericSchemas(float $value): void
    {
        foreach ([null, 'EXP'] as $format) {
            $text = FloatFormatter::format($value, $format);

            $this->assertMatchesRegularExpression('/\A-?[0-9]+\.[0-9]+(?:e[+-][0-9]+)?\z/', $text);
            $this->assertSame(pack('d', $value), pack('d', (float) $text));
        }
    }

    /**
     * Provide finite extremes and values needing different significant precision.
     */
    public static function finiteValues(): iterable
    {
        foreach ([0.0, -0.0, 1.0, -1.0, 10.0, -10.0, 120.0, -120.0, 1500.0, -1500.0, 1.0e15, -1.0e15, 1.0e16, 10000000000000002.0, 0.1, M_PI, 27272.061785246, 1.2345678901234567, PHP_FLOAT_MAX, PHP_FLOAT_MIN, 5.0e-324] as $index => $value) {
            yield $index => [$value];
        }
    }

    public function testFormattingNeitherDependsOnNorChangesPrecisionSettings(): void
    {
        $precision = ini_get('precision');
        $serializePrecision = ini_get('serialize_precision');

        try {
            foreach (['3', '14', '17'] as $setting) {
                ini_set('precision', $setting);
                ini_set('serialize_precision', $setting);

                $this->assertSame('1.2345678901234567', FloatFormatter::format(1.2345678901234567));
                $this->assertSame('10.0', FloatFormatter::format(10.0));
                $this->assertSame('7:34:32.061785246', FloatFormatter::format(27272.061785246, 'TIME'));
                $this->assertSame($setting, ini_get('precision'));
                $this->assertSame($setting, ini_get('serialize_precision'));
            }
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', $serializePrecision);
        }
    }
}
