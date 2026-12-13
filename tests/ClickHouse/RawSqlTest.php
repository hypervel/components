<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTimeImmutable;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\Parameter;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;

use function bin2hex;
use function str_replace;
use function strtr;

class RawSqlTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('typedValues')]
    public function testResolvedValuesRetainTheirDeclaredTypes(mixed $value, string $sql): void
    {
        $this->assertSame('select ' . $sql, $this->grammar()->substituteBindingsIntoRawSql('select ?', [$value]));
    }

    /**
     * Supply scalar and composite values whose raw SQL must retain native types.
     */
    public static function typedValues(): iterable
    {
        yield 'string' => ['value', "'value'"];
        yield 'integer' => [42, "CAST('42', 'Int64')"];
        yield 'minimum integer' => [PHP_INT_MIN, "CAST('-9223372036854775808', 'Int64')"];
        yield 'true' => [true, "CAST('1', 'Bool')"];
        yield 'false' => [false, "CAST('0', 'Bool')"];
        yield 'float' => [1.2345678901234567, "CAST('1.2345678901234567', 'Float64')"];
        yield 'negative zero' => [-0.0, "CAST('-0.0', 'Float64')"];
        yield 'nan' => [NAN, "CAST('nan', 'Float64')"];
        yield 'infinity' => [INF, "CAST('inf', 'Float64')"];
        yield 'negative infinity' => [-INF, "CAST('-inf', 'Float64')"];
        yield 'untyped null' => [null, 'NULL'];
        yield 'typed null' => [Parameter::of(Type::nullable(Type::uint64()), null), "CAST(NULL, 'Nullable(UInt64)')"];
        yield 'wide integer' => [Parameter::of(Type::uint64(), '18446744073709551615'), "CAST('18446744073709551615', 'UInt64')"];
        yield 'decimal' => [Parameter::of(Type::decimal(30, 9), '1234567890123456789.123456789'), "CAST('1234567890123456789.123456789', 'Decimal(30, 9)')"];
        yield 'decimal float input' => [Parameter::of(Type::decimal(4, 2), 1.15), "CAST('1.15', 'Decimal(4, 2)')"];
        yield 'UUID' => [Parameter::of(Type::uuid(), '018f6af0-0700-7000-8000-000000000001'), "CAST('018f6af0-0700-7000-8000-000000000001', 'UUID')"];
        yield 'IPv4' => [Parameter::of(Type::ipv4(), '192.0.2.1'), "CAST('192.0.2.1', 'IPv4')"];
        yield 'interval' => [Parameter::of(Type::parse('IntervalDay'), 2), "CAST('2', 'IntervalDay')"];
        yield 'nullable value' => [Parameter::of(Type::nullable(Type::uint64()), 42), "CAST(CAST('42', 'UInt64'), 'Nullable(UInt64)')"];
        yield 'low cardinality' => [Parameter::of(Type::lowCardinality(Type::string()), 'api'), "CAST('api', 'LowCardinality(String)')"];
        yield 'simple aggregate' => [Parameter::of(Type::parse('SimpleAggregateFunction(sum, UInt64)'), 42), "CAST(CAST('42', 'UInt64'), 'SimpleAggregateFunction(sum, UInt64)')"];
        yield 'array' => [[1, 2], "CAST([CAST('1', 'Int64'), CAST('2', 'Int64')], 'Array(Int64)')"];
        yield 'empty array' => [Parameter::of(Type::array(Type::uint64()), []), "CAST([], 'Array(UInt64)')"];
        yield 'tuple' => [Parameter::of(Type::tuple([Type::string(), Type::uint64()]), ['api', 42]), "CAST(tuple('api', CAST('42', 'UInt64')), 'Tuple(String, UInt64)')"];
        yield 'singleton tuple' => [Parameter::of(Type::tuple([Type::string()]), ['api']), "CAST(tuple('api'), 'Tuple(String)')"];
        yield 'empty tuple' => [Parameter::of(Type::tuple([]), []), "CAST(tuple(), 'Tuple()')"];
        yield 'named tuple' => [Parameter::of(Type::tuple(['name' => Type::string(), 'id' => Type::uint64()]), ['id' => 42, 'name' => 'api']), "CAST(tuple('api', CAST('42', 'UInt64')), 'Tuple(name String, id UInt64)')"];
        yield 'empty map' => [Parameter::of(Type::map(Type::string(), Type::uint64()), MapValue::fromPairs([])), "CAST(map(), 'Map(String, UInt64)')"];
        yield 'duplicate map keys' => [MapValue::fromPairs([['api', 1], ['api', 2]]), "CAST(map('api', CAST('1', 'Int64'), 'api', CAST('2', 'Int64')), 'Map(String, Int64)')"];
        yield 'point' => [Parameter::of(Type::point(), [1, 2]), "CAST(tuple(CAST('1', 'Float64'), CAST('2', 'Float64')), 'Point')"];
        yield 'ring' => [Parameter::of(Type::ring(), [[1, 2]]), "CAST([CAST(tuple(CAST('1', 'Float64'), CAST('2', 'Float64')), 'Tuple(Float64, Float64)')], 'Ring')"];
        yield 'QBit' => [Parameter::of(Type::qBit(Type::float32(), 2), [1.25, 2.5]), "CAST([CAST('1.25', 'Float32'), CAST('2.5', 'Float32')], 'QBit(Float32, 2)')"];
        yield 'geometry' => [Parameter::of(Type::geometry(), [1, 2]), "CAST(CAST(tuple(CAST('1', 'Float64'), CAST('2', 'Float64')), 'Point'), 'Geometry')"];
        yield 'variant' => [Parameter::of(Type::variant(Type::int64(), Type::string()), 'api'), "CAST('api', 'Variant(Int64, String)')"];
        yield 'dynamic' => [Parameter::of(Type::dynamic(), 42), "CAST(CAST('42', 'Int64'), 'Dynamic')"];
        yield 'null dynamic' => [Parameter::of(Type::dynamic(), null), "CAST(NULL, 'Dynamic')"];
        yield 'JSON' => [Parameter::of(Type::json(), ['service' => 'api']), "CAST('{\"service\":\"api\"}', 'JSON')"];

        $point = "tuple(CAST('1', 'Float64'), CAST('2', 'Float64'))";
        $pointShape = "CAST({$point}, 'Tuple(Float64, Float64)')";
        $lineShape = "CAST([{$pointShape}], 'Array(Tuple(Float64, Float64))')";
        $multiLineShape = "CAST([{$lineShape}], 'Array(Array(Tuple(Float64, Float64)))')";
        yield 'geometry line' => [Parameter::of(Type::geometry(), [[1, 2]]), "CAST(CAST([{$pointShape}], 'LineString'), 'Geometry')"];
        yield 'geometry multiline' => [Parameter::of(Type::geometry(), [[[1, 2]]]), "CAST(CAST([{$lineShape}], 'MultiLineString'), 'Geometry')"];
        yield 'geometry multipolygon' => [Parameter::of(Type::geometry(), [[[[1, 2]]]]), "CAST(CAST([{$multiLineShape}], 'MultiPolygon'), 'Geometry')"];
        yield 'geometry empty' => [Parameter::of(Type::geometry(), []), "CAST(CAST([], 'LineString'), 'Geometry')"];
        yield 'geometry nested empty' => [Parameter::of(Type::geometry(), [[]]), "CAST(CAST([CAST([], 'Array(Tuple(Float64, Float64))')], 'MultiLineString'), 'Geometry')"];
        yield 'geometry deeply empty' => [Parameter::of(Type::geometry(), [[[]]]), "CAST(CAST([CAST([CAST([], 'Array(Tuple(Float64, Float64))')], 'Array(Array(Tuple(Float64, Float64)))')], 'MultiPolygon'), 'Geometry')"];
        yield 'geometry text' => [Parameter::of(Type::geometry(), Parameter::of(Type::string(), '(1,2)')), "CAST('(1,2)', 'Geometry')"];
        yield 'geometry explicit tuple' => [Parameter::of(Type::geometry(), Parameter::of(Type::tuple([Type::float64(), Type::float64()]), [1, 2])), "CAST(CAST({$point}, 'Point'), 'Geometry')"];
        yield 'geometry explicit array of points' => [Parameter::of(Type::geometry(), Parameter::of(Type::array(Type::point()), [[1, 2]])), "CAST(CAST([{$pointShape}], 'LineString'), 'Geometry')"];

        foreach ([Type::multiPoint(), Type::ring(), Type::lineString()] as $type) {
            yield 'geometry explicit ' . $type => [Parameter::of(Type::geometry(), Parameter::of($type, [[1, 2]])), "CAST(CAST([{$pointShape}], '{$type}'), 'Geometry')"];
        }

        yield 'geometry explicit polygon' => [Parameter::of(Type::geometry(), Parameter::of(Type::polygon(), [[[1, 2]]])), "CAST(CAST([{$lineShape}], 'Polygon'), 'Geometry')"];
        $geometry = "CAST(CAST({$point}, 'Point'), 'Geometry')";
        yield 'geometry array with null' => [Parameter::of(Type::array(Type::geometry()), [[1, 2], null]), "CAST([{$geometry}, CAST(NULL, 'Geometry')], 'Array(Geometry)')"];
        yield 'geometry map' => [Parameter::of(Type::map(Type::string(), Type::geometry()), MapValue::fromPairs([['point', [1, 2]]])), "CAST(map('point', {$geometry}), 'Map(String, Geometry)')"];
        yield 'geometry Nested' => [Parameter::of(Type::nested(['location' => Type::geometry()]), [['location' => [1, 2]]]), "CAST([CAST(tuple({$geometry}), 'Tuple(location Geometry)')], 'Nested(location Geometry)')"];
        $variant = Type::variant(Type::point(), Type::string());
        yield 'variant point array' => [Parameter::of(Type::array($variant), [Parameter::of($variant, Parameter::of(Type::point(), [1, 2])), 'api']), "CAST([CAST(CAST({$point}, 'Point'), 'Variant(Point, String)'), CAST('api', 'Variant(Point, String)')], 'Array(Variant(Point, String))')"];
    }

    #[DataProvider('datetimeValues')]
    public function testDateTimeEpochsRetainSourcePrecision(mixed $value, string $epoch, int $scale, string $type): void
    {
        $this->assertSame(
            "select CAST(CAST('{$epoch}', 'Decimal128({$scale})'), '" . str_replace("'", "\\'", $type) . "')",
            $this->grammar()->substituteBindingsIntoRawSql('select ?', [$value]),
        );
    }

    /**
     * Supply object and explicit-string epochs independently of target precision.
     */
    public static function datetimeValues(): iterable
    {
        $date = new DateTimeImmutable('2026-10-25T02:30:00.123456+02:00');
        yield 'inferred object' => [$date, '1792888200.123456', 6, "DateTime64(6, 'UTC')"];
        yield 'object downscale' => [Parameter::of(Type::dateTime64(3, 'UTC'), $date), '1792888200.123456', 6, "DateTime64(3, 'UTC')"];
        yield 'object upscale' => [Parameter::of(Type::dateTime64(9, 'UTC'), $date), '1792888200.123456', 6, "DateTime64(9, 'UTC')"];
        yield 'non-UTC declaration' => [Parameter::of(Type::dateTime64(6, 'Europe/Paris'), $date), '1792888200.123456', 6, "DateTime64(6, 'Europe/Paris')"];
        yield 'zoneless declaration' => [Parameter::of(Type::dateTime64(6), $date), '1792888200.123456', 6, 'DateTime64(6)'];
        yield 'future microsecond' => [new DateTimeImmutable('2255-03-14T16:00:00.000001+00:00'), '9000000000.000001', 6, "DateTime64(6, 'UTC')"];
        yield 'negative downscale' => [Parameter::of(Type::dateTime64(3, 'UTC'), new DateTimeImmutable('1969-12-31T23:59:58.123456+00:00')), '-1.876544', 6, "DateTime64(3, 'UTC')"];
        yield 'negative whole second' => [new DateTimeImmutable('1969-12-31T23:59:59+00:00'), '-1.000000', 6, "DateTime64(6, 'UTC')"];
        yield 'explicit nanoseconds' => [Parameter::of(Type::dateTime64(9, 'UTC'), '1792888200.123456789'), '1792888200.123456789', 9, "DateTime64(9, 'UTC')"];
        yield 'excess fraction remains server-owned' => [Parameter::of(Type::dateTime64(9, 'UTC'), '1792888200.123456789012345'), '1792888200.123456789012345', 9, "DateTime64(9, 'UTC')"];
        yield 'integer epoch' => [Parameter::of(Type::dateTime64(3, 'UTC'), '1792888200'), '1792888200', 0, "DateTime64(3, 'UTC')"];
    }

    public function testCalendarStringsAndWholeSecondDateTimesUseTheirNativeCasts(): void
    {
        $grammar = $this->grammar();
        $this->assertSame("select CAST('2026-09-06 12:34:56.123456789', 'DateTime64(9)')", $grammar->substituteBindingsIntoRawSql('select {value:DateTime64(9)}', ['value' => '2026-09-06 12:34:56.123456789']));
        $this->assertSame("select CAST(1792888200, 'DateTime(\\'UTC\\')')", $grammar->substituteBindingsIntoRawSql('select {value:DateTime(\'UTC\')}', ['value' => new DateTimeImmutable('2026-10-25T02:30:00+02:00')]));
        $this->assertSame("select CAST('2026-09-06', 'Date32')", $grammar->substituteBindingsIntoRawSql('select {value:Date32}', ['value' => new DateTimeImmutable('2026-09-06T23:00:00-10:00')]));
    }

    public function testWrappedAndCompositeDateTimesUseTheSameExactEpochRepresentation(): void
    {
        $value = new DateTimeImmutable('2026-10-25T02:30:00.123456+02:00');
        $sql = $this->grammar()->substituteBindingsIntoRawSql('select {values:Array(Nullable(DateTime64(9)))}', ['values' => [$value, null]]);

        $this->assertSame("select CAST([CAST(CAST(CAST('1792888200.123456', 'Decimal128(6)'), 'DateTime64(9)'), 'Nullable(DateTime64(9))'), CAST(NULL, 'Nullable(DateTime64(9))')], 'Array(Nullable(DateTime64(9)))')", $sql);
    }

    public function testNativeDeclarationsDrivePlainValuesAndIdentifierQuoting(): void
    {
        $sql = $this->grammar()->substituteBindingsIntoRawSql(
            'select {pair:Tuple(String, UInt64)} from {table:Identifier} where {column:Identifier} = ?',
            ['pair' => ['api', '18446744073709551615'], 'table' => 'schema.table', 'column' => 'odd`column', 'api'],
        );

        $this->assertSame("select CAST(tuple('api', CAST('18446744073709551615', 'UInt64')), 'Tuple(String, UInt64)') from `schema.table` where `odd``column` = 'api'", $sql);
        $this->assertSame('select `schema.table`', $this->grammar()->substituteBindingsIntoRawSql('select ?', [Parameter::identifier('schema.table')]));
    }

    public function testBinaryLeavesUseConnectionEscapingWithoutLosingBytes(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $value = "a\0\xff\\\n\t\r'z";
        $connection->expects('escape')->with($value, true)->returns("unhex('" . bin2hex($value) . "')");

        $this->assertSame("select unhex('" . bin2hex($value) . "')", (new Grammar($connection))->substituteBindingsIntoRawSql('select ?', [$value]));
    }

    public function testDiagnosticsLeaveUnmatchedPlaceholdersAndIgnoreUnusedBindings(): void
    {
        $grammar = $this->grammar();
        $this->assertSame("select 'first', ?, {missing:Tuple(}, 'named'", $grammar->substituteBindingsIntoRawSql(
            'select ?, ?, {missing:Tuple(}, {value:String}',
            ['first', 'value' => 'named', 'unused' => []],
        ));
        $this->assertSame("select 'first'", $grammar->substituteBindingsIntoRawSql('select ?', ['first', []]));
        $this->assertSame('select {missing:Tuple(}', $grammar->substituteBindingsIntoRawSql('select {missing:Tuple(}', []));
        $this->assertSame("select 'already rendered'", $grammar->substituteBindingsIntoRawSql("select 'already rendered'", [new RawSqlStringValue]));
    }

    public function testOnlyCodePlaceholdersAreReplaced(): void
    {
        $sql = "select '?', \"?\", `?`, \$tag\$? {quoted:String}\$tag\$, ? /* ? /* ? */ */ -- ?\n, {value:String}";

        $this->assertSame(str_replace(', ? /*', ", 'first' /*", str_replace('{value:String}', "'second'", $sql)), $this->grammar()->substituteBindingsIntoRawSql($sql, ['first', 'value' => 'second']));
    }

    public function testMatchedConflictingDeclarationsStillFail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting ClickHouse types');
        $this->grammar()->substituteBindingsIntoRawSql('select {value:String}, {value:UInt64}', ['value' => '42']);
    }

    public function testMatchedUninferableValuesStillFail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Empty or all-null');
        $this->grammar()->substituteBindingsIntoRawSql('select ?', [[]]);
    }

    public function testResolvedSnapshotsRenderWithoutConvertingCallerValuesAgain(): void
    {
        $value = new RawSqlStringValue;
        $compiler = new RequestCompiler(new SqlLexer, new BinaryJsonEncoder);
        $request = $compiler->compile('select {value:String}, {value:String}', ['value' => $value]);
        $value->value = 'changed';

        $this->assertSame("select 'original', 'original'", $this->grammar()->substituteResolvedBindingsIntoRawSql($request->originalSql, $request->resolvedBindings));
        $this->assertSame(1, $value->conversions);
    }

    public function testBuilderRawSqlUsesTheSameResolvedRenderer(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->expects('prepareBindings')->with([['api'], 42])->returns([['api'], 42]);
        $connection->allows('escape')->resolves(static fn (string $value, bool $binary = false): string => "'" . str_replace("'", "\\'", $value) . "'");
        $query = new Builder($connection, new Grammar($connection), new Processor);

        $this->assertSame("select * from `events` where `tags` = CAST(['api'], 'Array(String)') and `id` = CAST('42', 'Int64')", $query->from('events')->where('tags', ['api'])->where('id', 42)->toRawSql());
    }

    /**
     * Build a real grammar with a deterministic scalar-escaping boundary.
     */
    protected function grammar(): Grammar
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->allows('getTablePrefix')->returns('');
        $connection->allows('escape')->resolves(static fn (string $value, bool $binary = false): string => "'"
            . strtr($value, ['\\' => '\\\\', "'" => "\\'", "\0" => '\0', "\n" => '\n', "\r" => '\r', "\t" => '\t']) . "'");

        return new Grammar($connection);
    }
}

class RawSqlStringValue implements Stringable
{
    public string $value = 'original';

    public int $conversions = 0;

    /**
     * Count conversions so a diagnostic cannot silently reuse caller state.
     */
    public function __toString(): string
    {
        ++$this->conversions;

        return $this->value;
    }
}
