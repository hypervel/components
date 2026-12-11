<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\Tests\TestCase;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function array_map;
use function implode;
use function json_decode;
use function json_encode;
use function ord;
use function range;
use function serialize;
use function str_repeat;
use function str_split;
use function substr;

class BinaryJsonDecoderTest extends TestCase
{
    #[DataProvider('ordinaryJson')]
    public function testOrdinaryJsonUsesNativeShapesAndNumericPrecision(string $json): void
    {
        $this->assertSame(
            serialize(json_decode($json, flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR)),
            serialize((new BinaryJsonDecoder)->decode($json)),
        );
    }

    /**
     * Provide ordinary packet, scalar, and complex JSON representations.
     */
    public static function ordinaryJson(): iterable
    {
        yield ['null'];
        yield ['true'];
        yield ['false'];
        yield ['42'];
        yield ['-42'];
        yield ['-1.25e-10'];
        yield ['18446744073709551615'];
        yield ['"é日本語😀"'];
        yield ['[]'];
        yield ['{}'];
        yield ['{"name":"first","name":"last"}'];
        yield ['{"row":["18446744073709551615",{"tags":["one","two"]},null]}'];
    }

    public function testBinaryStringsPreserveEveryByteAndEveryJsonEscape(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $controls = json_encode(substr($bytes, 0, 32), JSON_THROW_ON_ERROR);
        $printable = json_encode(substr($bytes, 32, 96), JSON_THROW_ON_ERROR);
        $json = '"' . substr($controls, 1, -1) . substr($printable, 1, -1) . substr($bytes, 128) . '"';

        $this->assertSame($bytes, (new BinaryJsonDecoder)->decode($json));
    }

    public function testUnicodeEscapesAndSurrogatePairsRemainNativeAlongsideBinaryBytes(): void
    {
        $value = "\0\\b\f\n\r\t\"\\/é日本語😀";
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);

        $this->assertSame($value . "\xff", (new BinaryJsonDecoder)->decode(substr($encoded, 0, -1) . "\xff\""));
    }

    public function testFallbackPreservesNestedShapesNumbersAndDuplicateMembers(): void
    {
        $json = "{\"binary\":\"\xff\",\"rows\":[true,false,null,-1.25e2,18446744073709551615,{},[]],\"duplicate\":1,\"duplicate\":2}";

        $this->assertSame(serialize((object) [
            'binary' => "\xff",
            'rows' => [true, false, null, -125.0, '18446744073709551615', (object) [], []],
            'duplicate' => 2,
        ]), serialize((new BinaryJsonDecoder)->decode($json)));
    }

    public function testFallbackPreservesBinaryObjectKeysAndEmptyKeys(): void
    {
        $value = (new BinaryJsonDecoder)->decode("{\"\xff\":\"first\",\"\":\"empty\",\"0\":\"zero\",\"\xff\":\"last\"}");

        $this->assertSame('last', $value->{"\xff"});
        $this->assertSame('empty', $value->{''});
        $this->assertSame('zero', $value->{'0'});
    }

    #[DataProvider('invalidJson')]
    public function testInvalidJsonStillFailsOnTheBinaryPath(string $json): void
    {
        $this->expectException(JsonException::class);

        (new BinaryJsonDecoder)->decode($json);
    }

    /**
     * Provide malformed JSON with and without an earlier binary value.
     */
    public static function invalidJson(): iterable
    {
        yield 'empty' => [''];
        yield 'invalid literal' => ['undefined'];
        yield 'array missing close' => ["[\"\xff\",1"];
        yield 'object missing close' => ["{\"binary\":\"\xff\""];
        yield 'array trailing comma' => ["[\"\xff\",]"];
        yield 'object trailing comma' => ["{\"binary\":\"\xff\",}"];
        yield 'missing colon' => ["{\"binary\":\"\xff\",\"other\" 1}"];
        yield 'unquoted key' => ["{\"binary\":\"\xff\",other:1}"];
        yield 'missing array comma' => ["[\"\xff\" 1]"];
        yield 'missing object comma' => ["{\"binary\":\"\xff\" \"other\":1}"];
        yield 'bad literal after binary' => ["[\"\xff\",truth]"];
        yield 'leading zero' => ["[\"\xff\",01]"];
        yield 'missing fraction' => ["[\"\xff\",1.]"];
        yield 'missing exponent' => ["[\"\xff\",1e]"];
        yield 'trailing content' => ["\"\xff\" false"];
        yield 'unclosed string' => ["\"\xff"];
        yield 'unclosed escape' => ["\"\xff\\"];
        yield 'invalid escape' => ["\"\xff\\x\""];
        yield 'invalid unicode escape' => ["\"\xff\\uZZZZ\""];
        yield 'unpaired high surrogate' => ["\"\xff\\ud800\""];
        yield 'unpaired low surrogate' => ["\"\xff\\udc00\""];
        yield 'control character' => ["\"\xff\n\""];
        yield 'binary outside string' => ["[\"\xff\",\xff]"];
    }

    public function testFallbackRetainsNativePropertyNameRestrictions(): void
    {
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_INVALID_PROPERTY_NAME);

        (new BinaryJsonDecoder)->decode("{\"binary\":\"\xff\",\"\\u0000hidden\":1}");
    }

    public function testFallbackRetainsTheNativeNestingLimit(): void
    {
        $decoder = new BinaryJsonDecoder;
        $valid = '[' . "\"\xff\"," . str_repeat('[', 510) . '0' . str_repeat(']', 510) . ']';

        $this->assertSame("\xff", $decoder->decode($valid)[0]);
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_DEPTH);

        $decoder->decode('[' . $valid . ']');
    }

    public function testLargeBinaryStringsAndEscapeRunsDecodeWithoutLosingBytes(): void
    {
        $decoder = new BinaryJsonDecoder;
        $bytes = str_repeat("\xffa", 524288);

        $this->assertSame($bytes, $decoder->decode('"' . $bytes . '"'));
        $this->assertSame(str_repeat('é', 10000) . "\xff", $decoder->decode('"' . str_repeat('\u00e9', 10000) . "\xff\""));
    }

    public function testRandomizedBinaryStringsRoundTripThroughMixedRawBytesAndEscapes(): void
    {
        $random = new Randomizer(new Mt19937(84));
        $decoder = new BinaryJsonDecoder;

        for ($iteration = 0; $iteration < 100; ++$iteration) {
            $bytes = $random->getBytes(256) . "\xff";
            $encoded = '"';

            foreach (str_split($bytes) as $byte) {
                $encoded .= ord($byte) < 128
                    ? substr(json_encode($byte, JSON_THROW_ON_ERROR), 1, -1)
                    : $byte;
            }

            $this->assertSame($bytes, $decoder->decode($encoded . '"'));
        }
    }
}
