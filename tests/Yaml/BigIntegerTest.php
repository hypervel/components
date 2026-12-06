<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;

class BigIntegerTest extends TestCase
{
    #[DataProvider('decimalIntegers')]
    public function testPreservesExactDigitsInCanonicalForm(string $source, string $expected): void
    {
        $integer = BigInteger::fromString($source);

        $this->assertSame($expected, $integer->toString());
        $this->assertSame($expected, (string) $integer);
    }

    /**
     * Provide signed decimal values without any floating-point conversion.
     */
    public static function decimalIntegers(): iterable
    {
        yield 'zero' => ['0', '0'];
        yield 'negative zero' => ['-000', '0'];
        yield 'positive zero' => ['+000', '0'];
        yield 'leading zeros' => ['00042', '42'];
        yield 'positive sign' => ['+00042', '42'];
        yield 'negative sign' => ['-00042', '-42'];
        yield 'native maximum' => [(string) PHP_INT_MAX, (string) PHP_INT_MAX];
        yield 'native minimum' => [(string) PHP_INT_MIN, (string) PHP_INT_MIN];
        yield 'unsigned 64-bit maximum' => ['18446744073709551615', '18446744073709551615'];
        yield 'below signed 64-bit minimum' => ['-9223372036854775809', '-9223372036854775809'];
        yield 'long exact value' => ['+00' . str_repeat('1234567890', 1000), str_repeat('1234567890', 1000)];
    }

    #[DataProvider('invalidIntegers')]
    public function testRejectsValuesOutsideTheSignedDecimalContract(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);

        BigInteger::fromString($source);
    }

    /**
     * Provide malformed values and notation owned by YAML tag resolution instead.
     */
    public static function invalidIntegers(): iterable
    {
        foreach (['', '+', '-', ' 1', "1\n", '1.0', '1e3', '0xff', '1_000', '--1', '+-1', "\u{0661}"] as $index => $source) {
            yield $index => [$source];
        }
    }
}
