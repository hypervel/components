<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTime;
use DateTimeImmutable;
use Error;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;
use WeakReference;

use function array_column;
use function substr;

class RequestCompilerTest extends TestCase
{
    #[DataProvider('scalarValues')]
    public function testScalarInferenceAndExplicitTypes(mixed $value, string $type, string $encoded): void
    {
        $request = $this->compiler()->compile('select ?', [$value]);

        $this->assertSame("select {p0:{$type}}", $request->sql);
        $this->assertSame(['p0' => $encoded], $request->parameters);
        $this->assertSame('select ?', $request->originalSql);
        $this->assertSame($type, (string) $request->resolvedBindings[0]['parameter']->type);
    }

    /**
     * Provide native scalar representations without server-side range coercion.
     */
    public static function scalarValues(): iterable
    {
        yield 'true' => [true, 'Bool', '1'];
        yield 'false' => [false, 'Bool', '0'];
        yield 'minimum integer' => [PHP_INT_MIN, 'Int64', (string) PHP_INT_MIN];
        yield 'maximum integer' => [PHP_INT_MAX, 'Int64', (string) PHP_INT_MAX];
        yield 'float' => [1.2345678901234567, 'Float64', '1.2345678901234567'];
        yield 'negative zero' => [-0.0, 'Float64', '-0.0'];
        yield 'nan' => [NAN, 'Float64', 'nan'];
        yield 'positive infinity' => [INF, 'Float64', 'inf'];
        yield 'negative infinity' => [-INF, 'Float64', '-inf'];
        yield 'empty string' => ['', 'String', ''];
        yield 'binary string' => ["a\0\xff\\\n\t\r'z", 'String', "a\0\xff\\\\\\n\\t\\r'z"];
        yield 'wide integer' => [Parameter::of(Type::uint256(), '115792089237316195423570985008687907853269984665640564039457584007913129639935'), 'UInt256', '115792089237316195423570985008687907853269984665640564039457584007913129639935'];
        yield 'decimal' => [Parameter::of(Type::decimal(30, 9), '1234567890123456789.123456789'), 'Decimal(30, 9)', '1234567890123456789.123456789'];
        yield 'typed null' => [Parameter::of(Type::nullable(Type::string()), null), 'Nullable(String)', '\N'];
        yield 'backed enum' => [RequestCompilerBackedValue::Active, 'String', 'active'];
        yield 'unit enum' => [RequestCompilerUnitValue::Active, 'String', 'Active'];
    }

    public function testUntypedNullHasNoWireParameter(): void
    {
        $request = $this->compiler()->compile('select ?, ?', [null, 1]);

        $this->assertSame('select NULL, {p0:Int64}', $request->sql);
        $this->assertSame(['p0' => '1'], $request->parameters);
        $this->assertNull($request->resolvedBindings[0]['wireName']);
        $this->assertNull($request->resolvedBindings[0]['parameter']->value);
    }

    public function testPositionalAndRemappedNativeNamesShareTheCollisionFreeAllocator(): void
    {
        $sql = 'select ?, {_request_body:String}, {p0:UInt64}, {_request_body:String}';
        $request = $this->compiler()->compile($sql, [7 => 'positional', '_request_body' => "a\nb", 'p0' => 42]);

        $this->assertSame('select {p1:String}, {p2:String}, {p0:UInt64}, {p2:String}', $request->sql);
        $this->assertSame(['p1' => 'positional', 'p2' => 'a\nb', 'p0' => '42'], $request->parameters);
        $this->assertSame($sql, $request->originalSql);
        $this->assertSame([null, '_request_body', 'p0', '_request_body'], array_column($request->resolvedBindings, 'name'));
        $this->assertSame($request->resolvedBindings[1]['parameter'], $request->resolvedBindings[3]['parameter']);

        foreach ($request->resolvedBindings as $binding) {
            $this->assertSame($binding['name'] === null ? '?' : '{' . $binding['name'] . ':' . $binding['parameter']->type . '}', substr($sql, $binding['offset'], $binding['length']));
        }
    }

    #[DataProvider('reservedNullableValues')]
    public function testReservedNativeNameDoesNotChangeNullableValues(?string $value, string $encoded): void
    {
        $request = $this->compiler()->compile('select {_request_body:Nullable(String)}', ['_request_body' => $value]);

        $this->assertSame('select {p0:Nullable(String)}', $request->sql);
        $this->assertSame(['p0' => $encoded], $request->parameters);
    }

    /**
     * Distinguish null from values the server's whole-text reader treats as null.
     */
    public static function reservedNullableValues(): iterable
    {
        yield [null, '\N'];
        yield ['NULL', 'NULL'];
        yield ['null', 'null'];
        yield ['ᴺᵁᴸᴸ', 'ᴺᵁᴸᴸ'];
        yield ['\N', '\\\N'];
        yield ["\n\t\\", '\n\t\\\\'];
    }

    public function testNativeIdentifiersRemainOneRawComponent(): void
    {
        $value = "events.by\ntenant";
        $request = $this->compiler()->compile('select ? from {table:Identifier}', [Parameter::identifier($value), 'table' => $value]);

        $this->assertSame('select {p0:Identifier} from {table:Identifier}', $request->sql);
        $this->assertSame(['p0' => $value, 'table' => $value], $request->parameters);
    }

    #[DataProvider('compositeValues')]
    public function testCompositeTypesOwnTheirNativeSyntax(mixed $value, string $type, string $encoded): void
    {
        $request = $this->compiler()->compile('select ?', [$value]);

        $this->assertSame("select {p0:{$type}}", $request->sql);
        $this->assertSame(['p0' => $encoded], $request->parameters);
    }

    /**
     * Cover inferred and explicit collections without flattening their values.
     */
    public static function compositeValues(): iterable
    {
        yield 'inferred list' => [[1, 2], 'Array(Int64)', '[1,2]'];
        yield 'nullable list' => [[null, 'a', null], 'Array(Nullable(String))', "[NULL,'a',NULL]"];
        yield 'collection' => [new Collection([true, false]), 'Array(Bool)', '[1,0]'];
        yield 'nested list' => [[[1, 2], [3]], 'Array(Array(Int64))', '[[1,2],[3]]'];
        yield 'empty typed list' => [Parameter::of(Type::array(Type::string()), []), 'Array(String)', '[]'];
        yield 'all-null typed list' => [Parameter::of(Type::array(Type::nullable(Type::string())), [null, null]), 'Array(Nullable(String))', '[NULL,NULL]'];
        yield 'binary quoted children' => [["a\n\t\0\xff'\\b"], 'Array(String)', "['a\n\t\0\xff\\'\\\\b']"];
        yield 'unnamed tuple' => [Parameter::of(Type::tuple([Type::string(), Type::uint64()]), ['a', '18446744073709551615']), 'Tuple(String, UInt64)', "('a',18446744073709551615)"];
        yield 'named tuple ordering' => [Parameter::of(Type::tuple(['name' => Type::string(), 'id' => Type::uint64()]), ['id' => 42, 'name' => 'a']), 'Tuple(name String, id UInt64)', "('a',42)"];
        yield 'empty tuple' => [Parameter::of(Type::tuple([]), []), 'Tuple()', '()'];
        yield 'duplicate map keys' => [MapValue::fromPairs([['a', 1], ['a', 2]]), 'Map(String, Int64)', "{'a':1,'a':2}"];
        yield 'typed empty map' => [Parameter::of(Type::map(Type::string(), Type::uint64()), []), 'Map(String, UInt64)', '{}'];
        yield 'decoded map metadata' => [MapValue::fromPairs([], Type::map(Type::string(), Type::uint64())), 'Map(String, UInt64)', '{}'];
        yield 'nullable map values' => [Parameter::of(Type::map(Type::string(), Type::nullable(Type::string())), ['a' => null]), 'Map(String, Nullable(String))', "{'a':NULL}"];
        yield 'composite map keys' => [MapValue::fromPairs([[[1, 2], 'a'], [[1, 2], 'b']]), 'Map(Array(Int64), String)', "{[1,2]:'a',[1,2]:'b'}"];
        yield 'low cardinality' => [Parameter::of(Type::lowCardinality(Type::nullable(Type::string())), "a\n"), 'LowCardinality(Nullable(String))', 'a\n'];
        yield 'simple aggregate' => [Parameter::of(Type::simpleAggregateFunction('sum', [Type::uint64()]), '42'), 'SimpleAggregateFunction(sum, UInt64)', '42'];
    }

    #[DataProvider('aliasValues')]
    public function testAliasValuesUseStructuralEncodingAndRetainTheirNativeDeclarations(string $type, mixed $value, string $encoded): void
    {
        $compiler = $this->compiler();
        $request = $compiler->compile('select {value:' . $type . '}', ['value' => $value]);

        $this->assertSame('select {value:' . $type . '}', $request->sql);
        $this->assertSame(['value' => $encoded], $request->parameters);
        $this->assertSame($type, (string) $request->resolvedBindings[0]['parameter']->type);
        $this->assertSame(['p0' => $encoded], $compiler->compile('select ?', [Parameter::of(Type::parse($type), $value)])->parameters);
    }

    /**
     * Provide native aliases and nested shapes without duplicating server count checks.
     */
    public static function aliasValues(): iterable
    {
        yield 'point' => ['Point', [1, 2], '(1,2)'];
        yield 'multipoint' => ['MultiPoint', [[1, 2], [3, 4]], '[(1,2),(3,4)]'];
        yield 'ring' => ['Ring', [[1, 2], [3, 4]], '[(1,2),(3,4)]'];
        yield 'line' => ['LineString', [[1, 2], [3, 4]], '[(1,2),(3,4)]'];
        yield 'multiline' => ['MultiLineString', [[[1, 2], [3, 4]]], '[[(1,2),(3,4)]]'];
        yield 'polygon' => ['Polygon', [[[1, 2], [3, 4]]], '[[(1,2),(3,4)]]'];
        yield 'multipolygon' => ['MultiPolygon', [[[[1, 2], [3, 4]]]], '[[[(1,2),(3,4)]]]'];
        yield 'nested' => ['Nested(id UInt64, name String)', [['name' => 'a', 'id' => 1]], "[(1,'a')]"];
        yield 'nested binary' => ['Nested(value String)', [["a\0\xff'\\b"]], "[('a\0\xff\\'\\\\b')]"];
        yield 'vector' => ['QBit(Float32, 3)', [1.25, 2.5, 3.75], '[1.25,2.5,3.75]'];
        yield 'server-owned dimension' => ['QBit(Float32, 3)', [1, 2], '[1,2]'];
        yield 'empty ring' => ['Ring', [], '[]'];
        yield 'array of points' => ['Array(Point)', [[1, 2]], '[(1,2)]'];
        yield 'tuple of aliases' => ['Tuple(point Point, vector QBit(Float32, 2))', ['vector' => [3, 4], 'point' => [1, 2]], '((1,2),[3,4])'];
        yield 'map of aliases' => ['Map(String, Ring)', ['path' => [[1, 2]]], "{'path':[(1,2)]}"];
        yield 'explicit point child' => ['Ring', [Parameter::of(Type::point(), [1, 2])], '[(1,2)]'];
        yield 'explicit vector child' => ['Array(QBit(Float32, 3))', [Parameter::of(Type::qbit(Type::float32(), 3), [1, 2, 3])], '[[1,2,3]]'];
        yield 'child wrapper is an encoding hint' => ['Array(QBit(Float32, 3))', [Parameter::of(Type::qbit(Type::float32(), 2), [1, 2, 3])], '[[1,2,3]]'];
        yield 'geometry point' => ['Geometry', [1, 2], '(1,2)'];
        yield 'geometry line' => ['Geometry', [[1, 2], [3, 4]], '[(1,2),(3,4)]'];
        yield 'geometry polygon' => ['Geometry', [[[1, 2], [3, 4]]], '[[(1,2),(3,4)]]'];
        yield 'geometry empty' => ['Geometry', [], '[]'];
        yield 'geometry nested empty' => ['Geometry', [[]], '[[]]'];
        yield 'geometry null' => ['Geometry', null, '\N'];
        yield 'geometry collection' => ['Geometry', new Collection([1, 2]), '(1,2)'];
        yield 'array of geometries' => ['Array(Geometry)', [[1, 2], [[3, 4]], null], '[(1,2),[(3,4)],NULL]'];
        yield 'map of geometries' => ['Map(String, Geometry)', ['point' => [1, 2]], "{'point':(1,2)}"];
        yield 'tuple of geometries' => ['Tuple(shape Geometry)', [[1, 2]], '((1,2))'];
        yield 'ordinary variant does not infer geometry' => ['Array(Variant(Array(Int64), Point))', [[1, 2]], '[[1,2]]'];
    }

    public function testDecodedNamedTuplesAndNestedRowsCanBeReboundWithoutLosingNumericFieldNames(): void
    {
        $row = (object) ['name' => 'a', 'id' => 42];
        $numeric = (object) [0 => 42, 1 => 'a'];
        $request = $this->compiler()->compile('select {tuple:Tuple(id UInt64, name String)}, {rows:Nested(id UInt64, name String)}, {numeric:Nested(`1` String, `0` UInt64)}', [
            'tuple' => $row,
            'rows' => [$row],
            'numeric' => [$numeric],
        ]);

        $row->name = 'changed';
        $numeric->{'1'} = 'changed';

        $this->assertSame(['tuple' => "(42,'a')", 'rows' => "[(42,'a')]", 'numeric' => "[('a',42)]"], $request->parameters);
        $this->assertSame([[42, 'a']], $request->resolvedBindings[1]['parameter']->value);
    }

    public function testDeclaredMapAliasesSurviveInferenceAndNestedRebinding(): void
    {
        $map = MapValue::fromPairs([[[1, 2], 'a']], Type::map(Type::point(), Type::string()));
        $request = $this->compiler()->compile('select ?, ?', [$map, [$map]]);

        $this->assertSame('select {p0:Map(Point, String)}, {p1:Array(Map(Point, String))}', $request->sql);
        $this->assertSame(['p0' => "{(1,2):'a'}", 'p1' => "[{(1,2):'a'}]"], $request->parameters);
    }

    public function testExplicitGeometryInnerTypeUsesTheSharedPolymorphicEncoder(): void
    {
        $request = $this->compiler()->compile('select ?', [Parameter::of(Type::geometry(), Parameter::of(Type::point(), [1, 2]))]);

        $this->assertSame('select {p0:Geometry}', $request->sql);
        $this->assertSame(['p0' => '(1,2)'], $request->parameters);
        $this->assertSame('Point', (string) $request->resolvedBindings[0]['parameter']->value->type);
    }

    public function testGeometryShapeWalkUsesTheExistingDepthLimitForRecursiveLists(): void
    {
        $value = [];
        $value[] = &$value;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Maximum ClickHouse parameter nesting depth');

        $this->compiler()->compile('select {shape:Geometry}', ['shape' => $value]);
    }

    #[DataProvider('dateValues')]
    public function testDatesPreserveTheirInstantOrLocalCalendarDate(string $source, ?string $declaration, string $encoded): void
    {
        $date = new DateTimeImmutable($source);
        $request = $this->compiler()->compile('select ?', [$declaration === null ? $date : Parameter::of(Type::parse($declaration), $date)]);

        $this->assertSame(['p0' => $encoded], $request->parameters);
        $this->assertSame($declaration === null ? "DateTime64(6, 'UTC')" : (string) Type::parse($declaration), (string) $request->resolvedBindings[0]['parameter']->type);
    }

    /**
     * Pin sign-aware microseconds, target scales, timezones, and calendar dates.
     */
    public static function dateValues(): iterable
    {
        yield 'inferred' => ['1970-01-01T00:00:01.123456Z', null, '1.123456'];
        yield 'negative whole' => ['1969-12-31T23:59:59.000000Z', null, '-1.000000'];
        yield 'negative fraction' => ['1969-12-31T23:59:58.123456Z', null, '-1.876544'];
        yield 'milliseconds' => ['1969-12-31T23:59:58.123456Z', 'DateTime64(3)', '-1.876544'];
        yield 'nanoseconds' => ['1970-01-01T00:00:01.123456Z', 'DateTime64(9)', '1.123456'];
        yield 'utc' => ['1970-01-01T01:00:01.123456+01:00', "DateTime64(6, 'UTC')", '1.123456'];
        yield 'non-utc' => ['1970-01-01T01:00:01.123456+01:00', "DateTime64(6, 'Europe/Paris')", '1.123456'];
        yield 'datetime' => ['1970-01-01T01:00:01.123456+01:00', 'DateTime', '1'];
        yield 'date' => ['2026-09-06T00:30:00+05:30', 'Date', '2026-09-06'];
        yield 'date32' => ['1965-09-06T00:30:00+05:30', 'Date32', '1965-09-06'];
    }

    public function testExplicitDatetimeStringsRemainUnchangedAndFoldInstantsRemainDistinct(): void
    {
        $request = $this->compiler()->compile('select ?, ?, ?', [
            Parameter::of(Type::dateTime64(9, 'Europe/Paris'), '2026-09-06 12:34:56.123456789'),
            new DateTimeImmutable('2026-10-25T02:30:00.123456+02:00'),
            new DateTimeImmutable('2026-10-25T02:30:00.123456+01:00'),
        ]);

        $this->assertSame('2026-09-06 12:34:56.123456789', $request->parameters['p0']);
        $this->assertSame(3600, (int) $request->parameters['p2'] - (int) $request->parameters['p1']);
        $this->assertStringEndsWith('.123456', $request->parameters['p1']);
        $this->assertStringEndsWith('.123456', $request->parameters['p2']);
    }

    public function testPolymorphicParametersAddAnEnclosingLayerOnlyAtTopLevel(): void
    {
        $value = "a\n\t\\b";
        $request = $this->compiler()->compile('select ?, ?, ?', [
            Parameter::of(Type::variant(Type::string(), Type::uint64()), $value),
            Parameter::of(Type::dynamic(), $value),
            Parameter::of(Type::array(Type::variant(Type::string(), Type::uint64())), [$value, null]),
        ]);

        $this->assertSame('a\\\n\\\t\\\\\\\b', $request->parameters['p0']);
        $this->assertSame($request->parameters['p0'], $request->parameters['p1']);
        $this->assertSame("['a\n\t\\\\b',NULL]", $request->parameters['p2']);
    }

    public function testCompositeEncodingQuotesEnumsAndRejectsDelimiterInjectionInUnquotedValues(): void
    {
        $request = $this->compiler()->compile(
            "select {enums:Array(Enum('a' = 1, 'b' = 2))}, {numbers:Array(Decimal(10, 2))}",
            ['enums' => ['a', "b'"], 'numbers' => ['-12.50', '1e-3']],
        );

        $this->assertSame("['a','b\\'']", $request->parameters['enums']);
        $this->assertSame('[-12.50,1e-3]', $request->parameters['numbers']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not valid for its type');

        $this->compiler()->compile('select {ids:Array(Int64)}', ['ids' => ['1,2']]);
    }

    public function testJsonParametersCaptureOneBinarySafeDocument(): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            /**
             * Return a binary value that native json_encode cannot preserve.
             */
            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return ['value' => "\xff\n\\"];
            }
        };
        $request = $this->compiler()->compile('select {document:JSON}, {document:JSON}', ['document' => $value]);

        $this->assertSame(1, $value->calls);
        $this->assertSame("{\"value\":\"\xff\\n\\\\\"}", $request->resolvedBindings[0]['parameter']->value);
        $this->assertSame("{\"value\":\"\xff\\\\n\\\\\\\\\"}", $request->parameters['document']);
    }

    public function testCapturedValuesDoNotRetainMutableCallerObjects(): void
    {
        $value = new class implements Stringable {
            public int $calls = 0;

            public string $value = 'original';

            /**
             * Count conversions at the operation boundary.
             */
            public function __toString(): string
            {
                ++$this->calls;

                return $this->value;
            }
        };
        $date = new DateTime('1970-01-01T00:00:01.123456Z');
        $reference = WeakReference::create($value);
        $request = $this->compiler()->compile('select {value:String}, {value:String}, ?', ['value' => $value, $date]);

        $this->assertSame(1, $value->calls);
        $value->value = 'changed';
        $date->modify('+1 day');
        unset($value);

        $this->assertNull($reference->get());
        $this->assertSame(['value' => 'original', 'p0' => '1.123456'], $request->parameters);
        $this->assertSame('original', $request->resolvedBindings[0]['parameter']->value);
    }

    public function testDiagnosticResolutionIgnoresExtrasAndDoesNotParseMissingDeclarations(): void
    {
        $compiler = $this->compiler();
        $sql = 'select ?, ?, {missing:Array()}, {matched:Tuple(String, UInt64)}';
        $resolved = $compiler->resolve($sql, ['first', 'matched' => ['a', 42], 'extra' => new Expression('ignored')], strict: false);

        $this->assertCount(2, $resolved);
        $this->assertSame('first', $resolved[0]['parameter']->value);
        $this->assertSame(['a', 42], $resolved[1]['parameter']->value);
        $this->assertSame('matched', $resolved[1]['name']);
        $this->assertSame([], $compiler->resolve('select 1', ['unused', 'also' => []], strict: false));
        $this->assertSame([], $compiler->resolve("select 'unclosed", [], strict: false));
    }

    #[DataProvider('invalidBindings')]
    public function testInvalidBindingsFailBeforeARequestIsCreated(string $sql, array $bindings, string $message, bool $strict = true): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->compiler()->resolve($sql, $bindings, strict: $strict);
    }

    /**
     * Exercise count, shape, inference, and matched-declaration validation.
     */
    public static function invalidBindings(): iterable
    {
        yield ['select ?', [], 'Missing'];
        yield ['select {name:String}', [], 'Missing'];
        yield ['select 1', [1], 'Too many'];
        yield ['select ?', [1, 'extra' => 2], 'Too many'];
        yield ['select {name:String}, {name:UInt64}', ['name' => '1'], 'Conflicting'];
        yield ['select {name:String}, {name:UInt64}', ['name' => '1'], 'Conflicting', false];
        yield ['select {name:String}', ['name' => Parameter::of(Type::uint64(), 1)], 'conflicts'];
        yield ['select {name:String}', ['name' => null], 'nullable'];
        yield ['select ?', [[]], 'Empty or all-null'];
        yield ['select ?', [[null, null]], 'Empty or all-null'];
        yield ['select ?', [[1, '2']], 'Mixed'];
        yield ['select ?', [['key' => 1]], 'explicit Tuple'];
        yield ['select ?', [MapValue::fromPairs([])], 'Empty or all-null'];
        yield ['select ?', [MapValue::fromPairs([['a', null]])], 'Empty or all-null'];
        yield ['select ?', [new Expression('now()')], 'SQL expressions'];
        yield ['select {table:Identifier}', ['table' => ''], 'nonempty string'];
        yield ['select {table:Identifier}', ['table' => Parameter::of(Type::string(), 'events')], 'conflicts'];
        yield ['select {values:Array(String)}', ['values' => 'a'], 'composite value'];
        yield ['select {value:Tuple(a String, b UInt64)}', ['value' => ['a' => 'x', 'c' => 1]], 'Missing Tuple'];
        yield ['select {value:Tuple(String, UInt64)}', ['value' => ['x']], 'one value'];
        yield ['select {value:Map(String, UInt64)}', ['value' => 1], 'array or MapValue'];
        yield ['select ?', [[]], 'Empty or all-null', false];
        yield ['select {shape:Ring}', ['shape' => Parameter::of(Type::lineString(), [[1, 2]])], 'conflicts'];
        yield ['select {point:Tuple(Float64, Float64)}', ['point' => Parameter::of(Type::point(), [1, 2])], 'conflicts'];
        yield ['select {shape:Ring}', ['shape' => [Parameter::of(Type::string(), 'point')]], 'child parameter type conflicts'];
        yield ['select {shape:Point}', ['shape' => [1]], 'one value'];
        yield ['select {shape:Ring}', ['shape' => [1, 2]], 'one value'];
        yield ['select {shape:Geometry}', ['shape' => 1], 'point coordinate list'];
        yield ['select {shape:Geometry}', ['shape' => [[1, 2], 3]], 'one value'];
        yield ['select {shape:Geometry}', ['shape' => [1, [2, 3]]], 'Float64 parameter does not accept a list'];
        yield ['select {value:UInt64}', ['value' => [1]], 'UInt64 parameter does not accept a list'];
    }

    public function testUnpreparedRequestDoesNotDiscoverPlaceholders(): void
    {
        $sql = "create view events as select {tenant:UInt64}, '?', /*";
        $request = new Request($sql, $sql);

        $this->assertSame($sql, $request->sql);
        $this->assertSame($sql, $request->originalSql);
        $this->assertSame([], $request->parameters);
        $this->assertSame([], $request->resolvedBindings);
        $this->expectException(Error::class);

        $request->sql = 'changed';
    }

    /**
     * Create a stateless compiler without a connection or transport.
     */
    protected function compiler(): RequestCompiler
    {
        return new RequestCompiler(new SqlLexer, new BinaryJsonEncoder);
    }
}

enum RequestCompilerBackedValue: string
{
    case Active = 'active';
}

enum RequestCompilerUnitValue
{
    case Active;
}
