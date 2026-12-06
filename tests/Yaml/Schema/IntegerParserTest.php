<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Schema\IntegerParser;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;

class IntegerParserTest extends TestCase
{
    #[DataProvider('integerSpellings')]
    public function testParsesExactValues(string $source, int $base, string $expected): void
    {
        $value = $base === 60
            ? IntegerParser::parseSexagesimal($source)
            : IntegerParser::parse($source, $base);

        $this->assertSame($expected, (string) $value);

        if ((string) (int) $expected === $expected) {
            $this->assertSame((int) $expected, $value);
        } else {
            $this->assertInstanceOf(BigInteger::class, $value);
        }
    }

    /**
     * Provide exact integer spellings, including both native word sizes.
     */
    public static function integerSpellings(): iterable
    {
        yield 'negative zero' => ['-000', 10, '0'];
        yield 'signed leading zeros' => ['+00042', 10, '42'];
        yield 'octal zero' => ['0', 8, '0'];
        yield 'binary' => ['+00101010', 2, '42'];
        yield 'negative hexadecimal' => ['-AbCdEf', 16, '-11259375'];
        yield 'signed 32-bit maximum' => ['7fffffff', 16, '2147483647'];
        yield 'signed 32-bit minimum' => ['-80000000', 16, '-2147483648'];
        yield 'unsigned 32-bit boundary' => ['80000000', 16, '2147483648'];
        yield 'signed 64-bit maximum' => ['7fffffffffffffff', 16, '9223372036854775807'];
        yield 'signed 64-bit minimum' => ['-8000000000000000', 16, '-9223372036854775808'];
        yield 'below signed 64-bit minimum' => ['-8000000000000001', 16, '-9223372036854775809'];
        yield 'above signed 64-bit maximum' => ['9223372036854775808', 10, '9223372036854775808'];
        yield 'octal 64-bit maximum' => ['777777777777777777777', 8, '9223372036854775807'];
        yield 'octal 64-bit minimum' => ['-1000000000000000000000', 8, '-9223372036854775808'];
        yield 'decimal 128-bit value' => ['340282366920938463463374607431768211455', 10, '340282366920938463463374607431768211455'];
        yield 'hexadecimal 128-bit value' => [str_repeat('f', 32), 16, '340282366920938463463374607431768211455'];
        yield 'binary 128-bit value' => [str_repeat('1', 128), 2, '340282366920938463463374607431768211455'];
        yield 'octal 128-bit value' => ['3' . str_repeat('7', 42), 8, '340282366920938463463374607431768211455'];
        yield 'base-60 components' => ['+1:01', 60, '61'];
        yield 'negative base-60 components' => ['-1:01', 60, '-61'];
        yield 'zero integral float components' => ['0:00', 60, '0'];
        yield 'base-60 64-bit minimum' => ['-15:15:13:34:32:31:55:20:15:30:08', 60, '-9223372036854775808'];
        yield 'base-60 128-bit value' => ['15:30:42:36:26:26:06:27:10:42:35:01:04:29:55:43:39:02:36:32:04:15', 60, '340282366920938463463374607431768211455'];
        yield 'large first base-60 component' => ['18446744073709551615:59', 60, '1106804644422573096959'];
    }

    #[DataProvider('formattedIntegers')]
    public function testFormatsExactValues(int|BigInteger $value, int $base, string $expected): void
    {
        $this->assertSame($expected, IntegerParser::format($value, $base));
    }

    /**
     * Provide canonical radix digits without YAML prefixes or style choices.
     */
    public static function formattedIntegers(): iterable
    {
        yield 'zero' => [0, 16, '0'];
        yield 'binary' => [42, 2, '101010'];
        yield 'octal' => [-42, 8, '-52'];
        yield 'hexadecimal' => [11259375, 16, 'abcdef'];
        yield 'base-60 small value' => [59, 60, '59'];
        yield 'base-60 unpadded first component' => [60, 60, '1:00'];
        yield 'base-60 negative value' => [-3601, 60, '-1:00:01'];
        yield 'native minimum' => [PHP_INT_MIN, 16, '-' . (PHP_INT_SIZE >= 8 ? '8000000000000000' : '80000000')];
        yield 'large decimal' => [BigInteger::fromString('18446744073709551615'), 10, '18446744073709551615'];
        yield 'large hexadecimal' => [BigInteger::fromString('340282366920938463463374607431768211455'), 16, str_repeat('f', 32)];
        yield 'large octal' => [BigInteger::fromString('340282366920938463463374607431768211455'), 8, '3' . str_repeat('7', 42)];
        yield 'large binary' => [BigInteger::fromString('340282366920938463463374607431768211455'), 2, str_repeat('1', 128)];
        yield 'large base-60' => [BigInteger::fromString('-340282366920938463463374607431768211455'), 60, '-15:30:42:36:26:26:06:27:10:42:35:01:04:29:55:43:39:02:36:32:04:15'];
    }

    public function testPreservesLongValuesAcrossRadixConversions(): void
    {
        $decimal = '1' . str_repeat('0', 1000);
        $value = BigInteger::fromString($decimal);

        foreach ([2, 8, 16, 60] as $base) {
            $formatted = IntegerParser::format($value, $base);
            $parsed = $base === 60
                ? IntegerParser::parseSexagesimal($formatted)
                : IntegerParser::parse($formatted, $base);

            $this->assertInstanceOf(BigInteger::class, $parsed);
            $this->assertSame($decimal, $parsed->toString());
        }
    }
}
