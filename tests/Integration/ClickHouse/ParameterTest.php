<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Types\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function is_object;

class ParameterTest extends TestCase
{
    #[DataProvider('typedValues')]
    public function testBoundAndRenderedValuesRetainTheirNativeRepresentation(mixed $parameter, mixed $expected): void
    {
        $connection = ClickHouse::connection();
        $query = $connection->query()->selectRaw('? AS value', [$parameter]);

        foreach ([$query->first()->value, $connection->selectOne($query->toRawSql())->value] as $actual) {
            if (is_object($expected)) {
                $this->assertInstanceOf($expected::class, $actual);
                $this->assertSame((array) $expected, (array) $actual);
            } else {
                $this->assertSame($expected, $actual);
            }
        }
    }

    /**
     * Supply exact scalar and composite values for both execution forms.
     */
    public static function typedValues(): iterable
    {
        yield 'signed integer boundary' => [PHP_INT_MIN, PHP_INT_MIN];
        yield 'unsigned integer boundary' => [Parameter::of(Type::uint64(), '18446744073709551615'), '18446744073709551615'];
        yield 'wide signed integer' => [Parameter::of(Type::int256(), '-123456789012345678901234567890'), '-123456789012345678901234567890'];
        yield 'wide decimal' => [Parameter::of(Type::decimal256(9), '123456789012345678901234567890.123456789'), '123456789012345678901234567890.123456789'];
        yield 'boolean' => [true, true];
        yield 'float' => [1.2345678901234567, 1.2345678901234567];
        yield 'null' => [null, null];
        yield 'typed null' => [Parameter::of(Type::nullable(Type::uint64()), null), null];
        yield 'binary string' => ["\0\x01\x7f\xff\\'\n", "\0\x01\x7f\xff\\'\n"];
        yield 'fixed string' => [Parameter::of(Type::fixedString(4), 'hi'), "hi\0\0"];
        yield 'nullable array' => [Parameter::of(Type::array(Type::nullable(Type::string())), ["\xff", null, 'NULL']), ["\xff", null, 'NULL']];
        yield 'empty array' => [Parameter::of(Type::array(Type::uint64()), []), []];
        yield 'tuple' => [Parameter::of(Type::tuple([Type::string(), Type::uint64()]), ['api', 42]), ['api', '42']];
        yield 'named tuple' => [Parameter::of(Type::tuple(['name' => Type::string(), 'id' => Type::uint64()]), ['id' => 42, 'name' => 'api']), (object) ['name' => 'api', 'id' => '42']];
        yield 'point' => [Parameter::of(Type::point(), [1.25, 2.5]), [1.25, 2.5]];
        yield 'geometry' => [Parameter::of(Type::geometry(), [1.25, 2.5]), [1.25, 2.5]];
        yield 'variant string' => [Parameter::of(Type::variant(Type::int64(), Type::string()), 'api'), 'api'];
    }

    public function testNativeNamesIdentifiersAndReservedBodyNameRetainBindingOwnership(): void
    {
        $row = ClickHouse::selectOne(
            'SELECT {column:Identifier}, {_request_body:String} AS body, {_request_body:String} AS repeated, ? AS positional, {p0:Array(UInt64)} AS ids FROM (SELECT 42 AS `odd.column`)',
            ['column' => 'odd.column', '_request_body' => "\xff\0", 'value', 'p0' => [1, 2]],
        );

        $this->assertSame(42, $row->{'odd.column'});
        $this->assertSame("\xff\0", $row->body);
        $this->assertSame($row->body, $row->repeated);
        $this->assertSame('value', $row->positional);
        $this->assertSame(['1', '2'], $row->ids);
    }

    public function testMapsPreserveDuplicateBinaryKeysAndConcreteGeometryValues(): void
    {
        $connection = ClickHouse::connection();

        foreach ([
            [Type::map(Type::string(), Type::nullable(Type::string())), [["\xff", null], ["\xff", "\0"]]],
            [Type::map(Type::string(), Type::point()), [['location', [1.25, 2.5]]]],
            [Type::map(Type::string(), Type::uint64()), []],
        ] as [$type, $pairs]) {
            $query = $connection->query()->selectRaw('? AS value', [Parameter::of($type, MapValue::fromPairs($pairs))]);

            foreach ([$query->first(), $connection->selectOne($query->toRawSql())] as $row) {
                $this->assertInstanceOf(MapValue::class, $row->value);
                $this->assertSame($pairs, $row->value->pairs());
            }
        }
    }

    #[DataProvider('dateTimeValues')]
    public function testDateTimeParametersAndRawSqlPreserveExactInstants(mixed $parameter, string $function, int $expected): void
    {
        $connection = ClickHouse::connection();
        $query = $connection->query()->selectRaw("{$function}(?) AS ticks", [$parameter]);

        $this->assertSame($expected, $query->first()->ticks);
        $this->assertSame($expected, $connection->selectOne($query->toRawSql())->ticks);
    }

    /**
     * Supply timezone folds and precisions without floating-point epoch arithmetic.
     */
    public static function dateTimeValues(): iterable
    {
        $date = new DateTimeImmutable('2026-10-25T02:30:00.123456+02:00');

        yield 'inferred' => [$date, 'toUnixTimestamp64Micro', 1792888200123456];
        yield 'future microsecond' => [new DateTimeImmutable('2255-03-14T16:00:00.000001+00:00'), 'toUnixTimestamp64Micro', 9000000000000001];
        yield 'negative milliseconds' => [Parameter::of(Type::dateTime64(3, 'UTC'), new DateTimeImmutable('1969-12-31T23:59:58.123456+00:00')), 'toUnixTimestamp64Milli', -1876];
        yield 'upscaled microseconds' => [Parameter::of(Type::dateTime64(9), $date), 'toUnixTimestamp64Nano', 1792888200123456000];
        yield 'explicit nanoseconds' => [Parameter::of(Type::dateTime64(9), '1792888200.123456789'), 'toUnixTimestamp64Nano', 1792888200123456789];
        yield 'Paris first occurrence' => [Parameter::of(Type::dateTime64(6, 'Europe/Paris'), $date), 'toUnixTimestamp64Micro', 1792888200123456];
        yield 'Paris second occurrence' => [Parameter::of(Type::dateTime64(6, 'Europe/Paris'), new DateTimeImmutable('2026-10-25T02:30:00.123456+01:00')), 'toUnixTimestamp64Micro', 1792891800123456];
    }

    public function testExplicitDynamicParametersPreserveNumbersAndNull(): void
    {
        // @TODO Enable after verifying https://github.com/ClickHouse/ClickHouse/issues/118382 is fixed in the supported baseline.
        $this->markTestSkipped('ClickHouse changes numeric and null Dynamic parameters during substitution.');

        foreach ([42, 1.25, null] as $value) {
            $this->assertSame($value, ClickHouse::scalar('SELECT ?', [Parameter::of(Type::dynamic(), $value)]));
        }
    }

    public function testMapRootParametersAcceptPolymorphicDescendants(): void
    {
        // @TODO Enable after verifying https://github.com/ClickHouse/ClickHouse/issues/109662 is fixed in the supported baseline.
        $this->markTestSkipped('ClickHouse cannot cast the substituted polymorphic Map text back to Map.');

        foreach ([
            [Type::geometry(), [['location', [1.25, 2.5]]]],
            [Type::variant(Type::int64(), Type::string()), [['service', 'api']]],
        ] as [$valueType, $pairs]) {
            $map = ClickHouse::scalar('SELECT ?', [Parameter::of(Type::map(Type::string(), $valueType), MapValue::fromPairs($pairs))]);
            $this->assertInstanceOf(MapValue::class, $map);
            $this->assertSame($pairs, $map->pairs());
        }

        $map = ClickHouse::scalar('SELECT ?', [Parameter::of(
            Type::map(Type::string(), Type::json()),
            MapValue::fromPairs([['payload', (object) ['count' => 42]]]),
        )]);
        $this->assertInstanceOf(MapValue::class, $map);
        $this->assertSame(['payload'], $map->keys());
        $this->assertInstanceOf(stdClass::class, $map->get('payload'));
        $this->assertSame(['count' => '42'], (array) $map->get('payload'));
    }
}
