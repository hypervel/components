<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\JsonNumber;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_slice;
use function ini_get;
use function ini_set;
use function str_repeat;

class JsonNumberTest extends TestCase
{
    #[DataProvider('numbers')]
    public function testLosslessNumbersRetainTheirTokensAtEveryDepth(string $token): void
    {
        $decoder = new BinaryJsonDecoder;
        $encoder = new BinaryJsonEncoder;
        $number = $decoder->decode($token, preserveNumbers: true);

        $this->assertInstanceOf(JsonNumber::class, $number);
        $this->assertSame($token, $number->value);
        $this->assertSame($token, $encoder->encode($number));

        $json = '{"number":' . $token . ',"nested":[' . $token . '],"string":"' . $token . '"}';
        $value = $decoder->decode($json, preserveNumbers: true);

        $this->assertSame($token, $value->nested[0]->value);
        $this->assertSame($token, $value->string);
        $this->assertSame($json, $encoder->encode($value));
    }

    public static function numbers(): iterable
    {
        yield ['0'];
        yield ['-0'];
        yield ['42'];
        yield ['-9223372036854775808'];
        yield ['18446744073709551615'];
        yield ['340282366920938463463374607431768211455'];
        yield ['0.000000000000000001'];
        yield ['-0.0'];
        yield ['1.2300000000000000000000001'];
        yield ['1E+003'];
        yield ['-1.2300e-10'];
        yield ['1e9999'];
    }

    public function testNumberPreservationDoesNotChangeOtherValuesOrLaterOrdinaryReads(): void
    {
        $decoder = new BinaryJsonDecoder;
        $json = "[true,false,null,{},[],\"\xff\",\"18446744073709551615\",1]";
        $value = $decoder->decode($json, preserveNumbers: true);

        $this->assertEquals([true, false, null, (object) [], [], "\xff", '18446744073709551615'], array_slice($value, 0, 7));
        $this->assertSame($json, (new BinaryJsonEncoder)->encode($value));
        $this->assertSame([1, 1.25, '18446744073709551615'], $decoder->decode('[1,1.25,18446744073709551615]'));
        $this->assertSame('2', $decoder->decode('{"number":1,"number":2}', preserveNumbers: true)->number->value);
    }

    public function testLosslessNumbersDoNotDependOnPhpFloatFormatting(): void
    {
        $precision = ini_get('serialize_precision');

        try {
            ini_set('serialize_precision', '3');
            $json = '{"field_type":"Float64","value":1.2345678901234567}';

            $this->assertSame($json, (new BinaryJsonEncoder)->encode((new BinaryJsonDecoder)->decode($json, preserveNumbers: true)));
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    #[DataProvider('invalidNumbers')]
    public function testVerbatimOutputRejectsAnythingExceptOneNumber(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A JSON number must contain exactly one valid numeric token.');

        new JsonNumber($value);
    }

    public static function invalidNumbers(): iterable
    {
        foreach (['', ' 1', '1 ', '+1', '01', '0x1', 'NaN', 'Infinity', '1.', '1e', '1,2', '1/*comment*/', '"1"', 'true', 'null'] as $value) {
            yield [$value];
        }
    }

    #[DataProvider('invalidJson')]
    public function testLosslessParsingStillValidatesTheDocument(string $json): void
    {
        $this->expectException(JsonException::class);

        (new BinaryJsonDecoder)->decode($json, preserveNumbers: true);
    }

    public static function invalidJson(): iterable
    {
        foreach (['01', '1.', '1e', '1 2', '[1,]', '{"value":1,}', '{"value":1', '{"value":undefined}', '"\ud800"', '{"\u0000hidden":1}'] as $json) {
            yield [$json];
        }
    }

    public function testLosslessParsingRetainsTheNestingLimit(): void
    {
        $decoder = new BinaryJsonDecoder;
        $valid = str_repeat('[', 511) . '1' . str_repeat(']', 511);

        $this->assertSame($valid, (new BinaryJsonEncoder)->encode($decoder->decode($valid, preserveNumbers: true)));
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_DEPTH);

        $decoder->decode('[' . $valid . ']', preserveNumbers: true);
    }
}
