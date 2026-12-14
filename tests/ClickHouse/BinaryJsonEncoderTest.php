<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function implode;
use function json_encode;
use function range;
use function str_repeat;

class BinaryJsonEncoderTest extends TestCase
{
    public function testStandaloneValuesPreserveEveryByte(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $encoder = new BinaryJsonEncoder;
        $decoder = new BinaryJsonDecoder;

        $this->assertSame($bytes, $decoder->decode($encoder->encode($bytes)));
        $this->assertSame([$bytes, null, true, 1.0], $decoder->decode($encoder->encode([$bytes, null, true, 1.0])));
        $this->assertSame($bytes, $decoder->decode($encoder->encode(["key\xff" => $bytes]))->{"key\xff"});
    }

    public function testStandaloneMapsPreserveDuplicateKeys(): void
    {
        $encoder = new BinaryJsonEncoder;
        $map = MapValue::fromPairs([['a', 1], ['a', 2]]);

        $this->assertSame('{"a":1,"a":2}', $encoder->encode($map));
        $this->assertSame('[{"keys":"a","values":1},{"keys":"a","values":2}]', $encoder->encode($map, mapsAsPairs: true));
        $this->assertSame('[{"keys":true,"values":1}]', $encoder->encode(MapValue::fromPairs([[true, 1]])));
        $this->assertSame('{"a":1,"a":2}', $encoder->encode($map));
    }

    public function testIntegerBoundariesRetainExactJsonBytes(): void
    {
        $values = [PHP_INT_MIN, PHP_INT_MAX, 0, -1];
        $encoder = new BinaryJsonEncoder;

        $this->assertSame(json_encode($values, JSON_THROW_ON_ERROR), $encoder->encode($values));
        $this->assertSame('[{"keys":-1,"values":' . PHP_INT_MAX . '}]', $encoder->encode(MapValue::fromPairs([[-1, PHP_INT_MAX]]), mapsAsPairs: true));
    }

    #[DataProvider('scalarLeaves')]
    public function testScalarFastPathPreservesTheNestingLimit(mixed $value): void
    {
        $encoder = new BinaryJsonEncoder;
        $expected = $encoder->encode($value);

        for ($depth = 0; $depth < 511; ++$depth) {
            $value = [$value];
        }

        $this->assertSame(str_repeat('[', 511) . $expected . str_repeat(']', 511), $encoder->encode($value));
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_DEPTH);

        $encoder->encode([$value]);
    }

    /**
     * Provide scalar leaves whose normalization must still enforce depth.
     */
    public static function scalarLeaves(): iterable
    {
        yield 'null' => [null];
        yield 'boolean' => [true];
        yield 'integer' => [PHP_INT_MIN];
        yield 'float' => [1.0];
        yield 'denormal' => [INF];
        yield 'binary string' => ["\xff"];
    }

    public function testMultiPointKeyDeclarationsSelectPairModeEvenForEmptyMaps(): void
    {
        $encoder = new BinaryJsonEncoder;
        $type = Type::map(Type::multiPoint(), Type::string());

        $this->assertSame('[]', $encoder->encode(MapValue::fromPairs([], $type)));
        $this->assertSame('[{"keys":[[1,2],[3,4]],"values":"route"}]', $encoder->encode(MapValue::fromPairs([[[[1, 2], [3, 4]], 'route']], $type)));
    }

    public function testSerializationRunsOnceAndCollectionsKeepNestedMaps(): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            /**
             * Return a binary String nested in a collection.
             */
            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return new Collection(['map' => MapValue::fromPairs([['a', "\xff"], ['a', "\xfe"]])]);
            }
        };

        $this->assertSame("{\"map\":{\"a\":\"\xff\",\"a\":\"\xfe\"}}", (new BinaryJsonEncoder)->encode($value));
        $this->assertSame(1, $value->calls);
    }

    public function testSqlExpressionsAreNotConvertedThroughTheirPublicProperties(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SQL expressions cannot be encoded as JSON values.');

        (new BinaryJsonEncoder)->encode(['value' => new Expression('now()')]);
    }
}
