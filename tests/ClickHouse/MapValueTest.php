<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Error;
use Generator;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

use function array_column;
use function array_reverse;
use function iterator_to_array;
use function json_encode;

class MapValueTest extends TestCase
{
    public function testArrayConstructionKeepsOrdinaryArrayErgonomics(): void
    {
        $values = ['env' => 'production', 42 => null, '042' => false];
        $map = MapValue::fromArray($values);

        $this->assertNull($map->type);
        $this->assertSame($values, $map->toArray());
        $this->assertSame([['env', 'production'], [42, null], ['042', false]], $map->pairs());
        $this->assertSame('production', $map['env']);
        $this->assertSame(false, $map['042']);
        $this->assertCount(3, $map);
    }

    public function testPairsKeepOrderDuplicatesAndArbitraryKeysFromAnIterable(): void
    {
        $pairs = [['42', null], [42, 'second'], [[1, 'a'], 'tuple'], [true, 'bool'], [1.25, 'float']];
        $source = (function () use ($pairs): Generator {
            foreach ($pairs as $pair) {
                yield 'repeated outer key' => $pair;
            }
        })();
        $map = MapValue::fromPairs($source);
        $iterated = [];

        foreach ($map as $key => $value) {
            $iterated[] = [$key, $value];
        }

        $this->assertSame($pairs, $map->pairs());
        $this->assertSame($pairs, $iterated);
        $this->assertSame(array_column($pairs, 0), $map->keys());
        $this->assertSame(array_column($pairs, 1), $map->values());
        $this->assertCount(5, $map);
    }

    #[DataProvider('scalarKeys')]
    public function testScalarLookupsFollowPhpArrayKeyIdentity(mixed $stored, mixed $lookup, ?Type $keyType): void
    {
        $type = $keyType === null ? null : Type::map($keyType, Type::string());
        $map = MapValue::fromPairs([[$stored, 'found']], $type);

        $this->assertSame($type, $map->type);
        $this->assertSame('found', $map[$lookup]);
        $this->assertTrue($map->has($lookup));
        $this->assertSame([[$stored, 'found']], $map->pairs());
    }

    /**
     * Provide scalar identities shared with PHP arrays and Laravel collections.
     */
    public static function scalarKeys(): iterable
    {
        yield 'UInt64 integer lookup' => ['42', 42, Type::uint64()];
        yield 'Int64 string lookup' => [42, '42', Type::int64()];
        yield 'String integer lookup' => ['42', 42, Type::string()];
        yield 'untyped canonical integer string' => [42, '42', null];
        yield 'wide integer string' => ['18446744073709551615', '18446744073709551615', Type::uint64()];
        yield 'negative canonical integer string' => ['-42', -42, null];
        yield 'zero canonical integer string' => ['0', 0, null];
        yield 'binary string' => ["\0\xffkey", "\0\xffkey", Type::string()];
    }

    public function testNonCanonicalNumericStringsRemainDistinctAndBoolFloatNeverCoerce(): void
    {
        $pairs = [[42, 'integer'], ['042', 'padded'], ['+42', 'signed'], ['42.0', 'decimal'], [true, 'bool'], [42.0, 'float']];
        $map = MapValue::fromPairs($pairs);

        foreach ($pairs as [$key, $value]) {
            $this->assertSame($value, $map[$key]);
        }

        $this->assertFalse($map->has(1));
        $this->assertFalse($map->has('1'));
        $this->assertFalse($map->has(false));
        $this->assertFalse($map->has('4.2e1'));
    }

    public function testFirstNullValueSurvivesDuplicatesDefaultsAndIsset(): void
    {
        $map = MapValue::fromPairs([['42', null], [42, 'later'], ['present', false]]);
        $defaultCalls = 0;
        $default = function () use (&$defaultCalls): string {
            ++$defaultCalls;

            return 'fallback';
        };

        $this->assertTrue($map->has(42));
        $this->assertNull($map->get(42, $default));
        $this->assertFalse(isset($map[42]));
        $this->assertTrue(isset($map['present']));
        $this->assertFalse($map->get('present', $default));
        $this->assertSame(0, $defaultCalls);
        $this->assertSame('fallback', $map->get('absent', $default));
        $this->assertSame(1, $defaultCalls);
        $this->assertSame('literal', $map->get('absent', 'literal'));
        $this->assertNull($map['absent']);
        $this->assertFalse($map->has('absent'));
        $this->assertSame([42 => null, 'present' => false], $map->toArray());
    }

    public function testIndexIsAllocatedOnlyForIntegerOrStringLookupAndStoresFirstPositions(): void
    {
        $map = MapValue::fromPairs([['a', null], ['a', 2], [42, 3], [[1], 4]]);
        $index = new ReflectionProperty($map, 'index');

        $map->pairs();
        $map->keys();
        $map->values();
        $map->toArray();
        $map->jsonSerialize();
        iterator_to_array($map->getIterator(), false);
        $this->assertSame(4, $map->get([1]));
        $this->assertNull($index->getValue($map));
        $this->assertNull($map->get('a'));
        $this->assertSame(['a' => 0, 42 => 2], $index->getValue($map));
        $this->assertSame(3, $map->get('42'));
        $this->assertSame(['a' => 0, 42 => 2], $index->getValue($map));
    }

    public function testCompositeKeysCompareStrictlyByStructureIncludingObjectMembersAndMapPairs(): void
    {
        $inner = MapValue::fromPairs([['a', (object) ['id' => 1]], ['a', null]]);
        $map = MapValue::fromPairs([
            [[1, (object) ['a' => 'x', 'b' => null], $inner], 'nested'],
            [(object) ['tenant' => 42, 'tags' => ['a', 'b']], null],
            [null, 'null'],
        ]);
        $equalInner = MapValue::fromPairs([['a', (object) ['id' => 1]], ['a', null]]);
        $equalInner->get('a');

        $this->assertSame('nested', $map->get([1, (object) ['b' => null, 'a' => 'x'], $equalInner]));
        $this->assertFalse($map->has(['1', (object) ['a' => 'x', 'b' => null], $equalInner]));
        $this->assertFalse($map->has([1, ['a' => 'x', 'b' => null], $equalInner]));
        $this->assertTrue($map->has((object) ['tags' => ['a', 'b'], 'tenant' => 42]));
        $this->assertFalse(isset($map[(object) ['tags' => ['a', 'b'], 'tenant' => 42]]));
        $this->assertFalse($map->has((object) ['tenant' => '42', 'tags' => ['a', 'b']]));
        $this->assertFalse($map->has((object) ['tenant' => 42]));
        $this->assertFalse($map->has((object) ['tenant' => 42, 'tags' => ['a', 'b'], 'extra' => null]));
        $this->assertSame('null', $map->get(null));
    }

    public function testArrayOrderAndNestedMapDuplicatesRemainPartOfCompositeIdentity(): void
    {
        $map = MapValue::fromPairs([
            [['a' => 1, 'b' => 2], 'array'],
            [MapValue::fromPairs([[1, 'a'], [1, 'b']]), 'map'],
        ]);

        $this->assertSame('array', $map->get(['a' => 1, 'b' => 2]));
        $this->assertFalse($map->has(['b' => 2, 'a' => 1]));
        $this->assertSame('map', $map->get(MapValue::fromPairs([[1, 'a'], [1, 'b']])));
        $this->assertFalse($map->has(MapValue::fromPairs([[1, 'b'], [1, 'a']])));
        $this->assertFalse($map->has(MapValue::fromPairs([['1', 'a'], [1, 'b']])));
        $this->assertFalse($map->has(MapValue::fromPairs([[1, 'a']])));
    }

    public function testEqualityComparesOrderedEntriesWithoutMetadataOrLookupCaches(): void
    {
        $first = MapValue::fromPairs([
            ['a', (object) ['count' => 1, 'labels' => MapValue::fromArray(['region' => 'eu'])]],
            ['a', null],
        ]);
        $second = MapValue::fromPairs([
            ['a', (object) ['labels' => MapValue::fromArray(['region' => 'eu']), 'count' => 1]],
            ['a', null],
        ], Type::map(Type::string(), Type::dynamic()));
        $second->get('a');

        $this->assertTrue($first->equals($first));
        $this->assertTrue($first->equals($second));
        $this->assertTrue($second->equals($first));
        $this->assertFalse($first->equals(MapValue::fromPairs(array_reverse($second->pairs()))));
        $this->assertFalse($first->equals(MapValue::fromPairs([$second->pairs()[0]])));
        $this->assertFalse(MapValue::fromArray(['a' => 1])->equals(MapValue::fromArray(['a' => '1'])));
        $this->assertTrue(MapValue::fromArray([])->equals(MapValue::fromPairs([])));
    }

    #[DataProvider('arrayKeyTypes')]
    public function testDeclaredStringAndIntegerFamiliesHaveAssociativeProjections(Type $keyType): void
    {
        $map = MapValue::fromPairs([['42', null], ['42', 'duplicate']], Type::map($keyType, Type::nullable(Type::string())));

        $this->assertSame([42 => null], $map->toArray());
        $this->assertSame('{"42":null}', json_encode($map, JSON_THROW_ON_ERROR));
    }

    /**
     * Provide declared families whose decoded keys retain a PHP array-key type.
     */
    public static function arrayKeyTypes(): iterable
    {
        foreach ([
            'Int8', 'Int16', 'Int32', 'Int64', 'Int128', 'Int256',
            'UInt8', 'UInt16', 'UInt32', 'UInt64', 'UInt128', 'UInt256',
            'String', 'FixedString(16)', 'UUID', 'IPv4', 'IPv6', "Enum8('a' = 1)", "Enum16('b' = 2)",
            'Decimal(20, 4)', 'Decimal32(4)', 'Decimal64(4)', 'Decimal128(4)', 'Decimal256(4)',
            'Date', 'Date32', 'DateTime', "DateTime64(6, 'UTC')", 'Time', 'Time64(6)',
            'AggregateFunction(sum, UInt64)', 'LowCardinality(String)', 'SimpleAggregateFunction(any, UInt64)',
            'IntervalNanosecond', 'IntervalMicrosecond', 'IntervalMillisecond', 'IntervalSecond',
            'IntervalMinute', 'IntervalHour', 'IntervalDay', 'IntervalWeek', 'IntervalMonth',
            'IntervalQuarter', 'IntervalYear',
        ] as $declaration) {
            yield $declaration => [Type::parse($declaration)];
        }
    }

    #[DataProvider('pairProjections')]
    public function testOtherKeyFamiliesRetainPairProjections(array $pairs, ?Type $keyType): void
    {
        $map = MapValue::fromPairs($pairs, $keyType === null ? null : Type::map($keyType, Type::string()));

        $this->assertSame($pairs, $map->toArray());
        $this->assertSame($pairs, $map->jsonSerialize());
        $this->assertSame(json_encode($pairs, JSON_THROW_ON_ERROR), json_encode($map, JSON_THROW_ON_ERROR));
    }

    /**
     * Provide non-projectable keys, including declarations with scalar-looking values.
     */
    public static function pairProjections(): iterable
    {
        yield 'untyped Bool' => [[[true, 'yes'], [false, 'no']], null];
        yield 'untyped Float' => [[[1.25, 'a']], null];
        yield 'untyped composite' => [[[[1, 'a'], 'tuple']], null];
        yield 'untyped object' => [[[(object) ['id' => 42], 'object']], null];
        yield 'untyped null' => [[[null, 'null']], null];
        yield 'late non-array key' => [[['a', 'first'], [true, 'last']], Type::string()];
        yield 'wrapped polymorphic declaration' => [[['42', 'a']], Type::lowCardinality(Type::dynamic())];

        foreach ([Type::bool(), Type::float64(), Type::bfloat16(), Type::array(Type::string()), Type::tuple([]), Type::json(), Type::dynamic(), Type::variant(Type::uint64(), Type::string()), Type::parse('FutureType')] as $type) {
            yield (string) $type => [[['42', 'a'], ['42', 'b']], $type];
            yield 'empty ' . $type => [[], $type];
        }
    }

    #[DataProvider('objectJson')]
    public function testAssociativeJsonKeepsObjectShapeWithoutLosingNulKeys(array $pairs, string $json): void
    {
        $map = MapValue::fromPairs($pairs);

        $this->assertSame($json, json_encode($map, JSON_THROW_ON_ERROR));
        $this->assertSame($pairs, $map->pairs());
    }

    /**
     * Provide JSON object shapes requiring either arrays or list-only object casts.
     */
    public static function objectJson(): iterable
    {
        yield 'empty' => [[], '{}'];
        yield 'sequential numeric keys' => [[[0, 'a'], ['1', 'b']], '{"0":"a","1":"b"}'];
        yield 'NUL prefix' => [[["\0key", 'a'], [0, 'b']], '{"\u0000key":"a","0":"b"}'];
        yield 'NUL inside' => [[['env', 'a'], ["x\0y", 'b']], '{"env":"a","x\u0000y":"b"}'];
        yield 'duplicate' => [[['env', null], ['env', 'later']], '{"env":null}'];
    }

    public function testCollectionSerializationUsesTheSameProjections(): void
    {
        $scalar = MapValue::fromArray(['env' => 'production']);
        $composite = MapValue::fromPairs([[[42, 'a'], null]]);
        $collection = new Collection([$scalar, $composite, MapValue::fromArray([])]);

        $this->assertSame([['env' => 'production'], [[[42, 'a'], null]], []], $collection->toArray());
        $this->assertSame('[{"env":"production"},[[[42,"a"],null]],{}]', $collection->toJson());
    }

    public function testReturnedArraysCannotModifyStoredEntries(): void
    {
        $map = MapValue::fromArray(['a' => ['nested' => 1]]);
        $pairs = $map->pairs();
        $pairs[0][1]['nested'] = 2;
        $projection = $map->toArray();
        $projection['a']['nested'] = 3;

        $this->assertSame(['nested' => 1], $map['a']);
    }

    public function testJsonRecursivelySerializesNestedMapsWithoutChangingStoredValues(): void
    {
        $inner = MapValue::fromArray([0 => 'a']);
        $map = MapValue::fromArray(['nested' => $inner]);

        $this->assertSame('{"nested":{"0":"a"}}', json_encode($map, JSON_THROW_ON_ERROR));
        $this->assertSame($inner, $map->toArray()['nested']);
        $this->assertSame($inner, $map->pairs()[0][1]);
    }

    #[DataProvider('mutations')]
    public function testArrayMutationIsRejected(Closure $mutate): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Map entries are read-only');

        $mutate(MapValue::fromArray(['a' => 1]));
    }

    /**
     * Provide every ArrayAccess mutation path.
     */
    public static function mutations(): iterable
    {
        yield 'replace' => [static function (MapValue $map): void { $map['a'] = 2; }];
        yield 'append' => [static function (MapValue $map): void { $map[] = 2; }];
        yield 'unset' => [static function (MapValue $map): void { unset($map['a']); }];
    }

    public function testDeclaredMetadataIsReadOnly(): void
    {
        $map = MapValue::fromPairs([], Type::map(Type::string(), Type::string()));

        $this->expectException(Error::class);

        $map->type = null;
    }

    #[DataProvider('invalidPairs')]
    public function testMalformedPairsAreRejected(mixed $pair): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('two-element list');

        MapValue::fromPairs([$pair]);
    }

    /**
     * Provide malformed entry structures rather than server-owned key-type rules.
     */
    public static function invalidPairs(): iterable
    {
        yield 'not an array' => ['key'];
        yield 'object' => [(object) ['keys' => 'a', 'values' => 1]];
        yield 'empty' => [[]];
        yield 'missing value' => [['a']];
        yield 'extra value' => [['a', 1, 2]];
        yield 'named pair' => [['key' => 'a', 'value' => 1]];
        yield 'non-list' => [[1 => 'a', 2 => 1]];
    }

    #[DataProvider('invalidMetadata')]
    public function testMetadataMustBeAStructuredMap(Type $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Map with key and value types');

        MapValue::fromPairs([], $type);
    }

    /**
     * Provide declarations that cannot describe a decoded Map's two child types.
     */
    public static function invalidMetadata(): iterable
    {
        yield 'wrong type' => [Type::string()];
        yield 'missing children' => [Type::parse('Map')];
        yield 'opaque raw' => [Type::raw('Map(String, UInt64)')];
    }
}
