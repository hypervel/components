<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Error;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TypeError;

use function str_repeat;
use function strtolower;

class TypeTest extends TestCase
{
    #[DataProvider('factoryTypes')]
    public function testFactoriesRenderAndParseEverySupportedFamily(Type $type, string $declaration): void
    {
        $this->assertSame($declaration, (string) $type);
        $this->assertEquals($type, Type::parse($declaration));
    }

    /**
     * Provide the complete native factory surface.
     */
    public static function factoryTypes(): iterable
    {
        yield 'Int8' => [Type::int8(), 'Int8'];
        yield 'Int16' => [Type::int16(), 'Int16'];
        yield 'Int32' => [Type::int32(), 'Int32'];
        yield 'Int64' => [Type::int64(), 'Int64'];
        yield 'Int128' => [Type::int128(), 'Int128'];
        yield 'Int256' => [Type::int256(), 'Int256'];
        yield 'UInt8' => [Type::uint8(), 'UInt8'];
        yield 'UInt16' => [Type::uint16(), 'UInt16'];
        yield 'UInt32' => [Type::uint32(), 'UInt32'];
        yield 'UInt64' => [Type::uint64(), 'UInt64'];
        yield 'UInt128' => [Type::uint128(), 'UInt128'];
        yield 'UInt256' => [Type::uint256(), 'UInt256'];
        yield 'Float32' => [Type::float32(), 'Float32'];
        yield 'Float64' => [Type::float64(), 'Float64'];
        yield 'BFloat16' => [Type::bfloat16(), 'BFloat16'];
        yield 'Decimal' => [Type::decimal(76, 38), 'Decimal(76, 38)'];
        yield 'Decimal32' => [Type::decimal32(9), 'Decimal32(9)'];
        yield 'Decimal64' => [Type::decimal64(18), 'Decimal64(18)'];
        yield 'Decimal128' => [Type::decimal128(38), 'Decimal128(38)'];
        yield 'Decimal256' => [Type::decimal256(76), 'Decimal256(76)'];
        yield 'Bool' => [Type::bool(), 'Bool'];
        yield 'String' => [Type::string(), 'String'];
        yield 'FixedString' => [Type::fixedString(16), 'FixedString(16)'];
        yield 'UUID' => [Type::uuid(), 'UUID'];
        yield 'Date' => [Type::date(), 'Date'];
        yield 'Date32' => [Type::date32(), 'Date32'];
        yield 'DateTime' => [Type::dateTime(), 'DateTime'];
        yield 'DateTime timezone' => [Type::dateTime('UTC'), "DateTime('UTC')"];
        yield 'DateTime64' => [Type::dateTime64(), 'DateTime64(6)'];
        yield 'DateTime64 timezone' => [Type::dateTime64(6, 'Europe/Paris'), "DateTime64(6, 'Europe/Paris')"];
        yield 'DateTime64 zero precision' => [Type::dateTime64(0), 'DateTime64(0)'];
        yield 'Time' => [Type::time(), 'Time'];
        yield 'Time64' => [Type::time64(), 'Time64(6)'];
        yield 'Time64 precision' => [Type::time64(3), 'Time64(3)'];

        foreach (['Nanosecond', 'Microsecond', 'Millisecond', 'Second', 'Minute', 'Hour', 'Day', 'Week', 'Month', 'Quarter', 'Year'] as $unit) {
            yield 'Interval' . $unit => [Type::interval(strtolower($unit)), 'Interval' . $unit];
        }

        yield 'IPv4' => [Type::ipv4(), 'IPv4'];
        yield 'IPv6' => [Type::ipv6(), 'IPv6'];
        yield 'Enum8' => [Type::enum8(['low' => -128, 'high' => 127]), "Enum8('low' = -128, 'high' = 127)"];
        yield 'Enum16' => [Type::enum16(['low' => -32768, 'high' => 32767]), "Enum16('low' = -32768, 'high' = 32767)"];
        yield 'Array' => [Type::array(Type::uuid()), 'Array(UUID)'];
        yield 'Map' => [Type::map(Type::string(), Type::array(Type::int64())), 'Map(String, Array(Int64))'];
        yield 'Tuple empty' => [Type::tuple([]), 'Tuple()'];
        yield 'Tuple unnamed' => [Type::tuple([Type::uuid(), Type::int64()]), 'Tuple(UUID, Int64)'];
        yield 'Tuple named' => [Type::tuple(['tenant' => Type::uint64(), 'tags' => Type::array(Type::string())]), 'Tuple(tenant UInt64, tags Array(String))'];
        yield 'Tuple numeric key' => [Type::tuple([42 => Type::uint64()]), 'Tuple(`42` UInt64)'];
        yield 'Nested' => [Type::nested(['a' => Type::uint64(), 'b' => Type::array(Type::string())]), 'Nested(a UInt64, b Array(String))'];
        yield 'Nullable' => [Type::nullable(Type::nothing()), 'Nullable(Nothing)'];
        yield 'LowCardinality' => [Type::lowCardinality(Type::nullable(Type::string())), 'LowCardinality(Nullable(String))'];
        yield 'JSON' => [Type::json(), 'JSON'];
        yield 'JSON clauses' => [Type::json('max_dynamic_paths=2048', 'a.b UInt64', 'SKIP a.c', "SKIP REGEXP '\\{.*}'"), "JSON(max_dynamic_paths=2048, a.b UInt64, SKIP a.c, SKIP REGEXP '\\{.*}')"];
        yield 'Dynamic' => [Type::dynamic(), 'Dynamic'];
        yield 'Dynamic limit' => [Type::dynamic(32), 'Dynamic(max_types=32)'];
        yield 'Dynamic shared storage only' => [Type::dynamic(0), 'Dynamic(max_types=0)'];
        yield 'Dynamic maximum' => [Type::dynamic(254), 'Dynamic(max_types=254)'];
        yield 'Variant' => [Type::variant(Type::uint64(), Type::string()), 'Variant(UInt64, String)'];
        yield 'Nothing' => [Type::nothing(), 'Nothing'];
        yield 'QBit' => [Type::qbit(Type::float32(), 16), 'QBit(Float32, 16)'];
        yield 'AggregateFunction' => [Type::aggregateFunction('quantiles(0.5, 0.9)', [Type::uint64()]), 'AggregateFunction(quantiles(0.5, 0.9), UInt64)'];
        yield 'AggregateFunction version' => [Type::aggregateFunction('quantiles(0.5, 0.9)', [Type::uint64()], 1), 'AggregateFunction(1, quantiles(0.5, 0.9), UInt64)'];
        yield 'AggregateFunction no input' => [Type::aggregateFunction('count', []), 'AggregateFunction(count)'];
        yield 'SimpleAggregateFunction' => [Type::simpleAggregateFunction('anyLast', [Type::nullable(Type::string())]), 'SimpleAggregateFunction(anyLast, Nullable(String))'];
        yield 'Point' => [Type::point(), 'Point'];
        yield 'MultiPoint' => [Type::multiPoint(), 'MultiPoint'];
        yield 'Ring' => [Type::ring(), 'Ring'];
        yield 'LineString' => [Type::lineString(), 'LineString'];
        yield 'MultiLineString' => [Type::multiLineString(), 'MultiLineString'];
        yield 'Polygon' => [Type::polygon(), 'Polygon'];
        yield 'MultiPolygon' => [Type::multiPolygon(), 'MultiPolygon'];
        yield 'Geometry' => [Type::geometry(), 'Geometry'];
    }

    #[DataProvider('declarations')]
    public function testParserPreservesNativeFragments(string $declaration): void
    {
        $this->assertSame($declaration, (string) Type::parse($declaration));
    }

    /**
     * Provide expressions whose punctuation must stay inside the owning argument.
     */
    public static function declarations(): iterable
    {
        yield ['Tuple()'];
        yield ['Tuple(`0` UInt64)'];
        yield ["Enum8('it''s' = 1, 'a)' = 2)"];
        yield ["Enum8('a\\'b' = 1)"];
        yield ["Enum16('\\\\' = -1, '' = 2)"];
        yield ["JSON(max_dynamic_paths=2048, a.b UInt64, SKIP a.c, SKIP REGEXP '\\{.*}')"];
        yield ["JSON(SKIP REGEXP '{};--/*#')"];
        yield ["JSON(SKIP REGEXP '//')"];
        yield ['JSON(`a;}`.`b--` UInt64)'];
        yield ["AggregateFunction(quantiles(CAST([0.1, 0.9], 'Array(Float64)')), UInt64)"];
        yield ["AggregateFunction(1, custom(CAST(['a,)', 'it''s'], 'Array(String)')) RESPECT NULLS, UInt64)"];
        yield ['AggregateFunction(18446744073709551615, count)'];
        yield ['AggregateFunction(00001, sum, UInt64)'];
        yield ['Map(String, Array(Tuple(a UInt64)))'];
        yield ['QBit(BFloat16, 18446744073709551615)'];
        yield ['My$FutureType(Array(UInt8), value=18446744073709551615)'];
        yield ["Object('json')"];
        yield ['Decimal(00076, 00038)'];
        yield ['enum8(\'a\' = 1)'];
    }

    public function testOnlyKnownChildPositionsBecomeTypes(): void
    {
        $map = Type::parse('Map(String, Array(Tuple(a UInt64)))');
        $this->assertEquals(Type::string(), $map->arguments[0]);
        $tuple = $map->arguments[1]->arguments[0];
        $this->assertSame(['a'], $tuple->fieldNames);
        $this->assertEquals([Type::uint64()], $tuple->arguments);

        $aggregate = Type::parse('AggregateFunction(1, quantiles(0.5, 0.9), UInt64)');
        $this->assertEquals(['1', 'quantiles(0.5, 0.9)', Type::uint64()], $aggregate->arguments);
        $this->assertEquals(['anyLast', Type::nullable(Type::string())], Type::parse('SimpleAggregateFunction(anyLast, Nullable(String))')->arguments);
        $this->assertEquals([Type::float32(), '16'], Type::parse('QBit(Float32, 16)')->arguments);
        $this->assertSame(['a.b UInt64', 'max_dynamic_paths=2048'], Type::parse('JSON(a.b UInt64, max_dynamic_paths=2048)')->arguments);
        $this->assertSame(['Array(UInt8)', '32'], Type::parse('Future(Array(UInt8), 32)')->arguments);
        $this->assertSame(['UInt8'], Type::parse('array(UInt8)')->arguments);
    }

    public function testParserNormalizesOnlySeparatorsAndFieldQuoting(): void
    {
        $type = Type::parse(" \nTuple ( `a` UInt64 , \"two words\" Array( String ), `0` UInt8 ) \t");

        $this->assertSame(['a', 'two words', '0'], $type->fieldNames);
        $this->assertSame('Tuple(a UInt64, `two words` Array(String), `0` UInt8)', (string) $type);
        $this->assertSame('JSON(max_dynamic_paths = 2048, SKIP  a.b)', (string) Type::parse('JSON( max_dynamic_paths = 2048 , SKIP  a.b )'));
        $this->assertSame('Tuple()', (string) Type::parse('Tuple'));
        $this->assertSame('JSON', (string) Type::parse('JSON()'));
    }

    public function testFieldNamesRoundTripQuotedAndBinaryBytes(): void
    {
        $names = ['normal', 'two words', '0', 'a`b', 'a"b', 'a\b', "a\nb", "a\0b", '日本語', '} ; -- # /*'];
        $types = [];

        foreach ($names as $name) {
            $types[$name] = Type::uint64();
        }

        $type = Type::tuple($types);
        $this->assertSame($names, $type->fieldNames);
        $this->assertEquals($type, Type::parse((string) $type));
        $this->assertSame(['a`b', 'a"b', 'A'], Type::parse('Tuple(`a``b` UInt64, "a""b" String, `\x41` UInt8)')->fieldNames);
    }

    public function testFactoriesQuoteTheirValuesWithoutInterpretingThemAsSql(): void
    {
        $enum = Type::enum8(["it's\\a\n\0};--/*" => 1, '' => 0, '0' => -1]);
        $this->assertSame("Enum8('it\\'s\\\\a\\n\\0};--/*' = 1, '' = 0, '0' = -1)", (string) $enum);
        $this->assertEquals($enum, Type::parse((string) $enum));

        $timezone = Type::dateTime("server'\\zone");
        $this->assertSame("DateTime('server\\'\\\\zone')", (string) $timezone);
        $this->assertEquals($timezone, Type::parse((string) $timezone));
    }

    #[DataProvider('rawDeclarations')]
    public function testRawSyntaxIsOpaqueAndByteExact(string $declaration): void
    {
        $type = Type::raw($declaration);

        $this->assertSame($declaration, $type->name);
        $this->assertSame([], $type->arguments);
        $this->assertSame([], $type->fieldNames);
        $this->assertSame($declaration, (string) $type);
        $this->assertSame($type, $type->getSerializationType());
    }

    /**
     * Provide aliases and expressions that must not be normalized by raw rendering.
     */
    public static function rawDeclarations(): iterable
    {
        yield ['DOUBLE PRECISION'];
        yield ['CHAR VARYING'];
        yield ['NATIONAL CHARACTER LARGE OBJECT'];
        yield ['INT UNSIGNED'];
        yield ['INT(11) UNSIGNED'];
        yield ['Tuple'];
        yield ['Tuple( )'];
        yield ['Ring'];
        yield [" \n FutureType ( '};--/*#', [1, 2] ) \t"];
        yield ["FutureType('//')"];
    }

    #[DataProvider('invalidDeclarations')]
    public function testParserRejectsMalformedDeclarations(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);

        Type::parse($declaration);
    }

    /**
     * Provide invalid syntax at parsed type and fragment boundaries.
     */
    public static function invalidDeclarations(): iterable
    {
        foreach (['', ' ', '1String', 'DOUBLE PRECISION', 'String trailing', 'Array(', 'Array(String', 'Array(String))', 'Array(,String)', 'Tuple(UInt8,)', 'Tuple(a UInt8, String)', 'Tuple(UInt8, a String)', 'Tuple(`` UInt8)', 'Tuple(`unclosed UInt8)', 'Enum8(\'unclosed = 1)', "Enum8('a\\' = 1)", 'Future([1, 2)', 'Future((1, 2])', 'Future(])', 'Future(,)', 'Future(1,,2)'] as $declaration) {
            yield [$declaration];
        }

        foreach (['}', '{', ';', '-- comment', '// comment', '/* comment */', '# comment', "\0"] as $unsafe) {
            yield ['Future(value' . $unsafe . ')'];
            yield ['String' . $unsafe];
        }
    }

    #[DataProvider('invalidRawDeclarations')]
    public function testRawRejectsBrokenStructuralBoundaries(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);

        Type::raw($declaration);
    }

    /**
     * Provide raw escapes that could terminate a parameter or contain broken syntax.
     */
    public static function invalidRawDeclarations(): iterable
    {
        foreach (['', ' ', 'String, UInt8', 'String)', 'Future([1, 2)', "Future('a)", "Future('a\\", 'String}', 'String{', 'String; SELECT 1', 'String -- comment', 'String // comment', 'String # comment', 'String /* comment */', "String\0"] as $declaration) {
            yield [$declaration];
        }
    }

    #[DataProvider('invalidFactories')]
    public function testFactoriesRejectInvalidOwnedArguments(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);

        $factory();
    }

    /**
     * Provide invalid factory arguments without duplicating server semantic validation.
     */
    public static function invalidFactories(): iterable
    {
        yield [fn () => Type::decimal(0, 0)];
        yield [fn () => Type::decimal(77, 0)];
        yield [fn () => Type::decimal(10, -1)];
        yield [fn () => Type::decimal(10, 11)];
        yield [fn () => Type::decimal32(10)];
        yield [fn () => Type::decimal64(19)];
        yield [fn () => Type::decimal128(39)];
        yield [fn () => Type::decimal256(77)];
        yield [fn () => Type::fixedString(0)];
        yield [fn () => Type::dateTime('')];
        yield [fn () => Type::dateTime64(10)];
        yield [fn () => Type::dateTime64(-1)];
        yield [fn () => Type::dateTime64(6, '')];
        yield [fn () => Type::time64(10)];
        yield [fn () => Type::time64(-1)];
        yield [fn () => Type::interval('fortnight')];
        yield [fn () => Type::enum8([])];
        yield [fn () => Type::enum8(['a' => -129])];
        yield [fn () => Type::enum8(['a' => 128])];
        yield [fn () => Type::enum16(['a' => -32769])];
        yield [fn () => Type::enum16(['a' => 32768])];
        yield [fn () => Type::enum8(['a' => 1, 'b' => 1])];
        yield [fn () => Type::tuple(['' => Type::string()])];
        yield [fn () => Type::dynamic(-1)];
        yield [fn () => Type::dynamic(255)];
        yield [fn () => Type::variant()];
        yield [fn () => Type::qbit(Type::float32(), 0)];
        yield [fn () => Type::aggregateFunction('sum', [Type::uint64()], -1)];
        yield [fn () => Type::aggregateFunction('sum, UInt8', [])];
        yield [fn () => Type::simpleAggregateFunction('anyLast)', [Type::uint64()])];
        yield [fn () => Type::json('a UInt8, b UInt8')];
        yield [fn () => Type::json('SKIP a}bad')];
    }

    public function testCompositeFactoriesEnforceNativeChildTypes(): void
    {
        $this->expectException(TypeError::class);

        Type::tuple(['field' => 'String']);
    }

    public function testTypeValuesCannotBeMutated(): void
    {
        $type = Type::array(Type::string());
        $this->expectException(Error::class);

        $type->arguments[0] = Type::uint64();
    }

    #[DataProvider('serializationTypes')]
    public function testSerializationViewsResolveAliasesDeeplyWithoutChangingDeclarations(string $declaration, string $shape): void
    {
        $type = Type::parse($declaration);
        $serialization = $type->getSerializationType();

        $this->assertSame($declaration, (string) $type);
        $this->assertSame($shape, (string) $serialization);
        $this->assertSame($serialization, $serialization->getSerializationType());
    }

    /**
     * Provide complete value shapes with original aliases, dimensions, and field names.
     */
    public static function serializationTypes(): iterable
    {
        yield ['Point', 'Tuple(Float64, Float64)'];
        yield ['MultiPoint', 'Array(Tuple(Float64, Float64))'];
        yield ['Ring', 'Array(Tuple(Float64, Float64))'];
        yield ['LineString', 'Array(Tuple(Float64, Float64))'];
        yield ['MultiLineString', 'Array(Array(Tuple(Float64, Float64)))'];
        yield ['Polygon', 'Array(Array(Tuple(Float64, Float64)))'];
        yield ['MultiPolygon', 'Array(Array(Array(Tuple(Float64, Float64))))'];
        yield ['Nested(id UInt64, name String)', 'Array(Tuple(id UInt64, name String))'];
        yield ['Nested(`0` Point, `1` QBit(Float32, 3))', 'Array(Tuple(`0` Tuple(Float64, Float64), `1` Array(Float32)))'];
        yield ['QBit(Float32, 3)', 'Array(Float32)'];
        yield ['QBit(BFloat16, 18446744073709551615)', 'Array(BFloat16)'];
        yield ['Array(Map(Point, Array(Geometry)))', 'Array(Map(Tuple(Float64, Float64), Array(Geometry)))'];
        yield ['Tuple(path Ring, maybe Nullable(Point))', 'Tuple(path Array(Tuple(Float64, Float64)), maybe Nullable(Tuple(Float64, Float64)))'];
        yield ['SimpleAggregateFunction(anyLast, Polygon)', 'SimpleAggregateFunction(anyLast, Array(Array(Tuple(Float64, Float64))))'];
        yield ['Geometry', 'Geometry'];
    }

    public function testSerializationViewsPreserveUnchangedChildrenAndPolymorphicLeavesByIdentity(): void
    {
        $unchanged = Type::array(Type::map(Type::string(), Type::nullable(Type::int64())));
        $geometry = Type::geometry();
        $type = Type::tuple(['unchanged' => $unchanged, 'geometry' => $geometry, 'path' => Type::ring()]);
        $serialization = $type->getSerializationType();

        $this->assertNotSame($type, $serialization);
        $this->assertSame($unchanged, $unchanged->getSerializationType());
        $this->assertSame($unchanged, $serialization->arguments[0]);
        $this->assertSame($geometry, $serialization->arguments[1]);
        $this->assertSame(['unchanged', 'geometry', 'path'], $serialization->fieldNames);
    }

    public function testSerializationViewsRetainNativeVariantAlternativesInsideContainers(): void
    {
        $variant = Type::variant(Type::point(), Type::string());
        $array = Type::array($variant);
        $map = Type::map(Type::string(), $array);
        $tuple = Type::tuple(['values' => $map, 'point' => Type::point()]);
        $serialization = $tuple->getSerializationType();

        $this->assertSame($variant, $variant->getSerializationType());
        $this->assertSame($array, $array->getSerializationType());
        $this->assertSame($map, $serialization->arguments[0]);
        $this->assertSame('Variant(Point, String)', (string) $variant);
        $this->assertSame('Tuple(values Map(String, Array(Variant(Point, String))), point Tuple(Float64, Float64))', (string) $serialization);
    }

    public function testDeeplyNestedDeclarationsRetainEveryChild(): void
    {
        $declaration = str_repeat('Array(', 300) . 'UInt64' . str_repeat(')', 300);
        $type = Type::parse($declaration);
        $this->assertSame($declaration, (string) $type);

        for ($depth = 0; $depth < 300; ++$depth) {
            $this->assertSame('Array', $type->name);
            $type = $type->arguments[0];
        }

        $this->assertSame('UInt64', $type->name);
    }

    public function testComposedTreesRoundTripDeterministically(): void
    {
        $type = Type::string();

        for ($depth = 0; $depth < 40; ++$depth) {
            $type = match ($depth % 4) {
                0 => Type::array($type),
                1 => Type::tuple(['field ' . $depth => $type, 'id' => Type::uint64()]),
                2 => Type::map(Type::string(), $type),
                3 => Type::variant(Type::int64(), $type),
            };

            $this->assertEquals($type, Type::parse((string) $type));
        }
    }

    public function testRandomizedBinaryNamesAndNestedTypesRoundTrip(): void
    {
        $random = new Randomizer(new Mt19937(20260905));

        for ($iteration = 0; $iteration < 200; ++$iteration) {
            $name = 'field_' . $random->getBytes($random->getInt(1, 64));
            $label = $random->getBytes($random->getInt(1, 64));
            $type = Type::enum16([$label => $random->getInt(-32768, 32767)]);

            for ($depth = 0, $limit = $random->getInt(1, 12); $depth < $limit; ++$depth) {
                $type = match ($random->getInt(0, 3)) {
                    0 => Type::array($type),
                    1 => Type::tuple([$name => $type]),
                    2 => Type::map(Type::string(), $type),
                    3 => Type::variant(Type::uuid(), $type),
                };
            }

            $this->assertEquals($type, Type::parse((string) $type));
        }
    }
}
