<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Query\Column;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

use function count;
use function json_decode;

class ValueDecoderTest extends TestCase
{
    #[DataProvider('scalarValues')]
    public function testScalarValuesFollowTheirDeclaredType(string $declaration, mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, (new ValueDecoder)->decode($value, Type::parse($declaration)));
    }

    /**
     * Supply scalar values with stable PHP types and exact precision.
     */
    public static function scalarValues(): iterable
    {
        foreach (['Int8', 'Int16', 'Int32', 'Int64', 'UInt8', 'UInt16', 'UInt32'] as $name) {
            yield $name => [$name, '42', 42];
        }

        yield 'Int64 maximum' => ['Int64', (string) PHP_INT_MAX, PHP_INT_MAX];
        yield 'Int64 minimum' => ['Int64', (string) PHP_INT_MIN, PHP_INT_MIN];
        yield 'UInt32 maximum' => ['UInt32', 4294967295, 4294967295];

        foreach (['UInt64', 'Int128', 'Int256', 'UInt128', 'UInt256'] as $name) {
            yield $name . ' small' => [$name, '1', '1'];
            yield $name . ' large' => [$name, '18446744073709551615', '18446744073709551615'];
        }

        yield 'Int256 negative' => ['Int256', '-170141183460469231731687303715884105729', '-170141183460469231731687303715884105729'];

        foreach (['Decimal(9, 4)', 'Decimal32(4)', 'Decimal64(4)', 'Decimal128(4)', 'Decimal256(4)'] as $name) {
            yield $name => [$name, '1.2345', '1.2345'];
        }

        yield 'Decimal256 precision' => ['Decimal256(20)', '18446744073709551615.00000000000000000001', '18446744073709551615.00000000000000000001'];

        foreach (['Float32', 'Float64', 'BFloat16'] as $name) {
            yield $name . ' whole' => [$name, 1, 1.0];
            yield $name . ' fractional' => [$name, 1.5, 1.5];
        }

        foreach (['Year', 'Quarter', 'Month', 'Week', 'Day', 'Hour', 'Minute', 'Second', 'Millisecond', 'Microsecond', 'Nanosecond'] as $unit) {
            yield 'Interval' . $unit => ['Interval' . $unit, '-2', -2];
        }

        yield 'Bool true' => ['Bool', true, true];
        yield 'Bool false' => ['Bool', false, false];
        yield 'Nothing' => ['Nothing', null, null];
        yield 'Nullable integer' => ['Nullable(Int64)', '42', 42];
        yield 'Nullable null' => ['Nullable(Int64)', null, null];
        yield 'LowCardinality Nullable' => ['LowCardinality(Nullable(String))', null, null];
        yield 'SimpleAggregateFunction' => ['SimpleAggregateFunction(anyLast, Nullable(Int64))', '42', 42];
        yield 'SimpleAggregateFunction null' => ['SimpleAggregateFunction(anyLast, Nullable(Int64))', null, null];

        foreach ([
            'String' => "bytes\0\xff",
            'FixedString(8)' => "bytes\0\0\0",
            'Date' => '2026-09-06',
            'Date32' => '1900-01-01',
            'DateTime' => '2026-09-06 16:00:00',
            "DateTime64(9, 'UTC')" => '2026-09-06 16:00:00.123456789',
            'Time' => '16:00:00',
            'Time64(6)' => '16:00:00.123456',
            "Enum8('open' = 1)" => 'open',
            "Enum16('closed' = 257)" => 'closed',
            'UUID' => '00000000-0000-0000-0000-000000000001',
            'IPv4' => '127.0.0.1',
            'IPv6' => '::1',
            'AggregateFunction(uniq, UInt64)' => "\0\xff\x80aggregate-state",
        ] as $name => $value) {
            yield $name => [$name, $value, $value];
        }
    }

    public function testNestedArraysAndPositionalTuplesDecodeRecursively(): void
    {
        $type = Type::parse('Array(Tuple(Int64, Array(Nullable(Float64)), UInt64))');

        $this->assertSame([
            [42, [1.0, null, 1.5], '18446744073709551615'],
            [-1, [], '1'],
        ], (new ValueDecoder)->decode([
            ['42', [1, null, 1.5], '18446744073709551615'],
            ['-1', [], '1'],
        ], $type));
        $this->assertSame([], (new ValueDecoder)->decode([], Type::tuple([])));
    }

    public function testNamedTuplesPreserveNumericFieldNamesAndDoNotMutateInput(): void
    {
        $type = Type::parse('Tuple(`0` UInt64, `1` Point)');
        $value = json_decode('{"1":[1,2],"0":"42"}', flags: JSON_THROW_ON_ERROR);
        $decoded = (new ValueDecoder)->decode($value, $type);

        $this->assertNotSame($value, $decoded);
        $this->assertSame('42', $decoded->{'0'});
        $this->assertSame([1.0, 2.0], $decoded->{'1'});
        $this->assertSame([1, 2], $value->{'1'});
    }

    public function testNestedUsesItsNativeFieldsIncludingMapsWithAliasTypes(): void
    {
        $type = Type::parse('Nested(a UInt64, samples Map(String, Point))');
        $mapType = $type->arguments[1];
        $value = (new BinaryJsonDecoder)->decode('[{"a":"1","samples":[{"keys":"origin","values":[1,2]},{"keys":"origin","values":[3,4]}]}]');
        $decoder = new ValueDecoder;
        $decoded = $decoder->decode($value, $type);

        $this->assertSame('1', $decoded[0]->a);
        $this->assertSame($mapType, $decoded[0]->samples->type);
        $this->assertSame('Map(String, Point)', (string) $decoded[0]->samples->type);
        $this->assertSame([
            ['origin', [1.0, 2.0]],
            ['origin', [3.0, 4.0]],
        ], $decoded[0]->samples->pairs());

        $array = $decoder->decode([$value, []], Type::array($type));

        $this->assertSame($mapType, $array[0][0]->samples->type);
        $this->assertSame([], $array[1]);

        $request = (new RequestCompiler(new SqlLexer, new BinaryJsonEncoder))->compile('SELECT ?', [$decoded[0]->samples]);

        $this->assertSame('SELECT {p0:Map(String, Point)}', $request->sql);
    }

    public function testNestedNumericFieldsUseObjectProperties(): void
    {
        $type = Type::parse('Nested(`0` Int64, `1` Point)');
        $value = json_decode('[{"1":[1,2],"0":"42"}]', flags: JSON_THROW_ON_ERROR);
        $decoded = (new ValueDecoder)->decode($value, $type);

        $this->assertSame(42, $decoded[0]->{'0'});
        $this->assertSame([1.0, 2.0], $decoded[0]->{'1'});
    }

    public function testMapKeysAndValuesKeepTheirNativeDeclarationsThroughContainers(): void
    {
        $type = Type::parse('Tuple(Array(Map(Point, Map(String, UInt64))))');
        $mapType = $type->arguments[0]->arguments[0];
        $nestedType = $mapType->arguments[1];
        $value = (new BinaryJsonDecoder)->decode('[[[{"keys":[1,2],"values":[{"keys":"id","values":"42"}]}]]]');
        $decoded = (new ValueDecoder)->decode($value, $type);
        $map = $decoded[0][0];

        $this->assertSame($mapType, $map->type);
        $this->assertSame([1.0, 2.0], $map->pairs()[0][0]);
        $this->assertSame($nestedType, $map->pairs()[0][1]->type);
        $this->assertSame([['id', '42']], $map->pairs()[0][1]->pairs());
    }

    public function testRowAndAggregateDecodingReuseTheSameNativeMapType(): void
    {
        $type = Type::map(Type::string(), Type::point());
        $columns = [new Column('samples', $type), new Column('id', Type::uint64())];
        $decoder = new ValueDecoder;

        foreach ([[], [(object) ['keys' => 'point', 'values' => [1, 2]]], []] as $entries) {
            $row = $decoder->decodeRow([$entries, '42'], $columns);

            $this->assertSame($type, $row->samples->type);
            $this->assertSame('42', $row->id);
            $this->assertCount(count($entries), $row->samples);
        }

        $this->assertSame($type, $columns[0]->type);
        $this->assertEquals((object) [], $decoder->decodeRow([], []));
    }

    #[DataProvider('geoValues')]
    public function testGeoFamiliesDecodeCoordinatesWithoutChangingTheirShape(string $declaration, array $value, array $expected): void
    {
        $this->assertSame($expected, (new ValueDecoder)->decode($value, Type::parse($declaration)));
    }

    /**
     * Supply concrete and polymorphic geo shapes with whole-number coordinates.
     */
    public static function geoValues(): iterable
    {
        yield 'Point' => ['Point', [1, 2], [1.0, 2.0]];

        foreach (['MultiPoint', 'Ring', 'LineString'] as $name) {
            yield $name => [$name, [[1, 2], [3, 4]], [[1.0, 2.0], [3.0, 4.0]]];
            yield $name . ' empty' => [$name, [], []];
        }

        foreach (['MultiLineString', 'Polygon'] as $name) {
            yield $name => [$name, [[[1, 2], [3, 4]]], [[[1.0, 2.0], [3.0, 4.0]]]];
            yield $name . ' empty' => [$name, [[]], [[]]];
        }

        yield 'MultiPolygon' => ['MultiPolygon', [[[[1, 2]]]], [[[[1.0, 2.0]]]]];
        yield 'Geometry point' => ['Geometry', [1, 2], [1.0, 2.0]];
        yield 'Geometry line' => ['Geometry', [[1, 2], [3, 4]], [[1.0, 2.0], [3.0, 4.0]]];
        yield 'Geometry polygon' => ['Geometry', [[[1, 2], [3, 4]]], [[[1.0, 2.0], [3.0, 4.0]]]];
        yield 'Geometry empty' => ['Geometry', [], []];
        yield 'Geometry nested empty' => ['Geometry', [[]], [[]]];
    }

    public function testGeometryNullEmptyAndDenormalValuesMatchTheNativePacket(): void
    {
        $columns = [
            new Column('absent', Type::geometry()),
            new Column('shapes', Type::array(Type::geometry())),
            new Column('ring', Type::ring()),
            new Column('polygon', Type::polygon()),
            new Column('point', Type::geometry()),
        ];
        $values = (new BinaryJsonDecoder)->decode('[null,[null,[1,2]],[],[[]],["nan","inf"]]');
        $row = (new ValueDecoder)->decodeRow($values, $columns);

        $this->assertNull($row->absent);
        $this->assertSame([null, [1.0, 2.0]], $row->shapes);
        $this->assertSame([], $row->ring);
        $this->assertSame([[]], $row->polygon);
        $this->assertNan($row->point[0]);
        $this->assertSame(INF, $row->point[1]);
    }

    public function testFloatDenormalsDecodeAtScalarAndCompositeLeaves(): void
    {
        $decoder = new ValueDecoder;

        foreach (['Float32', 'Float64', 'BFloat16'] as $name) {
            $this->assertNan($decoder->decode('nan', Type::parse($name)));
            $this->assertSame(INF, $decoder->decode('inf', Type::parse($name)));
            $this->assertSame(-INF, $decoder->decode('-inf', Type::parse($name)));
        }

        $point = $decoder->decode(['-inf', 'nan'], Type::point());

        $this->assertSame(-INF, $point[0]);
        $this->assertNan($point[1]);
    }

    public function testQBitUsesItsElementTypeAndRetainsDeclaredDimension(): void
    {
        $type = Type::parse('QBit(Float32, 3)');
        $column = new Column('vector', $type);
        $row = (new ValueDecoder)->decodeRow([[1, 2, 3]], [$column]);

        $this->assertSame([1.0, 2.0, 3.0], $row->vector);
        $this->assertSame($type, $column->type);
        $this->assertSame('QBit(Float32, 3)', (string) $column->type);
    }

    public function testGeneralPolymorphicAndUnknownValuesKeepTheirReceivedRepresentation(): void
    {
        $value = (object) ['number' => 1, 'wide' => '18446744073709551615', 'text' => 'nan', 'nested' => [1, '2', null]];
        $decoder = new ValueDecoder;

        foreach (['JSON', 'Dynamic', 'Variant(UInt64, String)', 'FutureType(42)'] as $declaration) {
            $this->assertSame($value, $decoder->decode($value, Type::parse($declaration)));
            $this->assertSame([1, '2', null], $decoder->decode([1, '2', null], Type::parse($declaration)));
        }
    }

    public function testRowLengthMustMatchMetadata(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('row does not match its column metadata');

        (new ValueDecoder)->decodeRow(['42'], [new Column('id', Type::uint64()), new Column('name', Type::string())]);
    }
}
