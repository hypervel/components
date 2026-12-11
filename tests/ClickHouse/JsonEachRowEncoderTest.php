<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use DateTime;
use DateTimeImmutable;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\JsonEachRowEncoder;
use Hypervel\ClickHouse\Client\JsonNumber;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Query\Expression;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;
use WeakReference;

use function array_keys;
use function array_map;
use function implode;
use function iterator_to_array;
use function json_encode;
use function range;
use function strrev;

class JsonEachRowEncoderTest extends TestCase
{
    #[DataProvider('rowSources')]
    public function testRowsUseOneColumnOrderWithoutChangingInput(bool $streaming): void
    {
        $rows = [['name' => 'first', 'id' => 1], ['id' => 2, 'name' => 'second']];
        $source = $streaming ? (static function () use ($rows) {
            yield from $rows;
        })() : $rows;
        $encoder = new JsonEachRowEncoder($source, ['id', 'name']);

        $this->assertSame(['id', 'name'], $encoder->columns);
        $this->assertSame(["{\"id\":1,\"name\":\"first\"}\n", "{\"id\":2,\"name\":\"second\"}\n"], iterator_to_array($encoder));
        $this->assertSame(['name', 'id'], array_keys($rows[0]));
        $this->assertFalse($encoder->mapsAsPairs);
    }

    public static function rowSources(): iterable
    {
        yield 'materialized' => [false];
        yield 'streaming' => [true];
    }

    public function testArrayBatchesAreShapeValidatedDuringConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every insert row must contain exactly the same column keys.');

        new JsonEachRowEncoder([['id' => 1], ['other' => 2]]);
    }

    public function testStreamingRowsRemainLazyAndFailBeforeTheInvalidRowIsYielded(): void
    {
        $visited = 0;
        $rows = (static function () use (&$visited) {
            ++$visited;
            yield ['id' => 1];
            ++$visited;
            yield ['other' => 2];
        })();
        $encoder = new JsonEachRowEncoder($rows);

        $this->assertSame(0, $visited);

        $iterator = $encoder->getIterator();
        $this->assertSame("{\"id\":1}\n", $iterator->current());
        $this->assertSame(1, $visited);
        $this->expectException(InvalidArgumentException::class);

        $iterator->next();
    }

    #[DataProvider('rowSources')]
    public function testBinaryValuesAndKeysRetainEveryByte(bool $streaming): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $column = "key\xff\"\\\n";
        $rows = [[$column => $bytes], [$column => strrev($bytes)]];
        $source = $streaming ? (static function () use ($rows) {
            yield from $rows;
        })() : $rows;
        $encoder = new JsonEachRowEncoder($source);
        $encoded = iterator_to_array($encoder);
        $decoder = new BinaryJsonDecoder;

        $this->assertCount(2, $encoded);
        $this->assertSame($bytes, $decoder->decode($encoded[0])->{$column});
        $this->assertSame(strrev($bytes), $decoder->decode($encoded[1])->{$column});
    }

    public function testDatesAndScalarValuesUseTheirRowFormatRepresentations(): void
    {
        $encoder = new JsonEachRowEncoder([[
            'date' => new DateTimeImmutable('2026-09-06T12:34:56.123456+05:30'),
            'values' => [true, false, null, 1, 1.0, '18446744073709551615', NAN, INF, -INF],
            'object' => (object) ['a' => 1],
        ]]);
        $row = (new BinaryJsonDecoder)->decode(iterator_to_array($encoder)[0]);

        $this->assertSame('2026-09-06T12:34:56.123456+05:30', $row->date);
        $this->assertSame([true, false, null, 1, 1.0, '18446744073709551615', 'nan', 'inf', '-inf'], $row->values);
        $this->assertSame(1, $row->object->a);
    }

    #[DataProvider('rowSources')]
    public function testOrdinaryRowsMatchEncodingBeforeAndAfterBinaryFallback(bool $streaming): void
    {
        $row = ['value' => [
            'text' => "é😀/\u{2028}\u{2029}\n\t\"\\" . implode('', array_map(chr(...), range(0, 31))) . "\x7f",
            'numbers' => [PHP_INT_MIN, PHP_INT_MAX, 1.0, -0.0, 1e25, PHP_FLOAT_MAX],
            'values' => [true, false, null, [], (object) [], [2 => 'sparse']],
            'object' => (object) ['nested' => ["key\"\\/\n\0\u{2028}" => 'value']],
        ]];
        $binary = ['value' => "\xff"];
        $expected = (new BinaryJsonEncoder)->encode((object) $row) . "\n";
        $rows = [$row, $binary, $row];
        $source = $streaming ? new LazyCollection(static function () use ($rows) {
            yield from $rows;
        }) : $rows;
        $encoder = new JsonEachRowEncoder($source);

        $this->assertSame([$expected], iterator_to_array(new JsonEachRowEncoder([$row])));
        $this->assertSame([$expected, "{\"value\":\"\xff\"}\n", $expected], iterator_to_array($encoder));
        $this->assertSame([$expected, "{\"value\":\"\xff\"}\n", $expected], iterator_to_array($encoder));
    }

    #[DataProvider('rowSources')]
    public function testNativeRowEncodingPreservesTheNestingLimit(bool $streaming): void
    {
        $value = 1;

        for ($depth = 0; $depth < 510; ++$depth) {
            $value = [$value];
        }

        $rows = [['value' => $value]];
        $source = $streaming ? new LazyCollection(static fn () => yield from $rows) : $rows;
        $expected = (new BinaryJsonEncoder)->encode((object) $rows[0]) . "\n";
        $this->assertSame([$expected], iterator_to_array(new JsonEachRowEncoder($source)));

        $rows = [['value' => [$value]]];
        $source = $streaming ? new LazyCollection(static fn () => yield from $rows) : $rows;
        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_DEPTH);

        iterator_to_array(new JsonEachRowEncoder($source));
    }

    #[DataProvider('rowSources')]
    public function testNulPrefixedColumnNamesAreNotOmitted(bool $streaming): void
    {
        $rows = [["\0hidden" => 42, 'public' => 1]];
        $source = $streaming ? (static function () use ($rows) {
            yield from $rows;
        })() : $rows;

        $this->assertSame(["{\"\\u0000hidden\":42,\"public\":1}\n"], iterator_to_array(new JsonEachRowEncoder($source)));
    }

    public function testNestedExactNumbersAreNotEncodedAsObjects(): void
    {
        $rows = [['value' => (object) ['number' => new JsonNumber('18446744073709551615')]]];

        $this->assertSame(["{\"value\":{\"number\":18446744073709551615}}\n"], iterator_to_array(new JsonEachRowEncoder($rows)));
    }

    public function testMapObjectEncodingPreservesDuplicateAndNonArrayKeys(): void
    {
        $map = MapValue::fromPairs([['a', 1], ['a', 2], [1.25, 3], ["\0hidden", 4]]);
        $encoder = new JsonEachRowEncoder([['map' => $map]]);

        $this->assertFalse($encoder->mapsAsPairs);
        $this->assertSame("{\"map\":{\"a\":1,\"a\":2,\"1.25\":3,\"\\u0000hidden\":4}}\n", iterator_to_array($encoder)[0]);
    }

    #[DataProvider('objectConversions')]
    public function testObjectConversionsPreserveNestedMapsAndSelectTheirInputMode(string $conversion): void
    {
        foreach ([['a', false], [true, true], [[1, 2], true]] as [$key, $pairs]) {
            $map = MapValue::fromPairs([[$key, 1], [$key, 2]]);
            $value = match ($conversion) {
                'object' => new class($map) {
                    /**
                     * Expose the unconverted Map as a public property.
                     */
                    public function __construct(public MapValue $map)
                    {
                    }
                },
                'serializable' => new class($map) implements JsonSerializable {
                    /**
                     * Hold the Map for JSON conversion.
                     */
                    public function __construct(protected MapValue $map)
                    {
                    }

                    /**
                     * Expose the Map without projecting its entries.
                     */
                    public function jsonSerialize(): mixed
                    {
                        return ['map' => $this->map];
                    }
                },
                'arrayable' => new class($map) implements Arrayable {
                    /**
                     * Hold the Map for array conversion.
                     */
                    public function __construct(protected MapValue $map)
                    {
                    }

                    /**
                     * Expose the Map without projecting its entries.
                     */
                    public function toArray(): array
                    {
                        return ['map' => $this->map];
                    }
                },
                'collection' => new Collection(['map' => $map]),
                'lazy collection' => new LazyCollection(static function () use ($map) {
                    yield 'map' => $map;
                }),
            };
            $encoder = new JsonEachRowEncoder([['payload' => $value]]);
            $expected = $pairs
                ? json_encode([['keys' => $key, 'values' => 1], ['keys' => $key, 'values' => 2]], JSON_THROW_ON_ERROR)
                : '{"a":1,"a":2}';

            $this->assertSame($pairs, $encoder->mapsAsPairs);
            $this->assertSame(['{"payload":{"map":' . $expected . "}}\n"], iterator_to_array($encoder));
        }
    }

    /**
     * Provide supported object conversions that must not project nested Maps.
     */
    public static function objectConversions(): iterable
    {
        yield ['object'];
        yield ['serializable'];
        yield ['arrayable'];
        yield ['collection'];
        yield ['lazy collection'];
    }

    public function testSerializableBinaryStringsTakePrecedenceOverStringCasting(): void
    {
        $value = new class implements JsonSerializable, Stringable {
            public int $calls = 0;

            /**
             * Return bytes that PHP's JSON encoder cannot encode directly.
             */
            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return "\xff\0\n";
            }

            /**
             * Reject a conversion that must not override JsonSerializable.
             */
            public function __toString(): string
            {
                throw new LogicException('String casting must not be called.');
            }
        };
        $encoder = new JsonEachRowEncoder([['value' => $value]]);

        $this->assertSame(1, $value->calls);
        $this->assertSame(["{\"value\":\"\xff\\u0000\\n\"}\n"], iterator_to_array($encoder));
        $this->assertSame(iterator_to_array($encoder), iterator_to_array($encoder));
        $this->assertSame(1, $value->calls);
    }

    public function testArrayReplaySnapshotsMutableObjectsAndDatesInsideMaps(): void
    {
        $object = (object) ['value' => 1];
        $date = new DateTime('2026-09-06T12:34:56.123456+05:30');
        $map = MapValue::fromPairs([['object', $object], ['date', $date]], Type::parse('Map(String, Dynamic)'));
        $rows = [['object' => $object, 'map' => $map]];
        $encoder = new JsonEachRowEncoder($rows);
        $first = iterator_to_array($encoder);
        $object->value = 2;
        $date->modify('+1 day');

        $this->assertSame(["{\"object\":{\"value\":1},\"map\":{\"object\":{\"value\":1},\"date\":\"2026-09-06T12:34:56.123456+05:30\"}}\n"], $first);
        $this->assertSame($first, iterator_to_array($encoder));
        $this->assertSame($object, $map->pairs()[0][1]);
        $this->assertSame($date, $map->pairs()[1][1]);
        $this->assertSame($map, $rows[0]['map']);
    }

    public function testSelfReturningSerializersUseOnlyPublicProperties(): void
    {
        $value = new class implements JsonSerializable {
            public string $visible = 'value';

            protected string $hidden = 'secret';

            /**
             * Request ordinary public-property serialization.
             */
            public function jsonSerialize(): mixed
            {
                return $this;
            }
        };

        $this->assertSame(["{\"object\":{\"visible\":\"value\"}}\n"], iterator_to_array(new JsonEachRowEncoder([['object' => $value]])));
    }

    public function testStringableKeysAreConvertedOnceBeforeMapModeSelection(): void
    {
        $key = new class implements Stringable {
            public int $calls = 0;

            /**
             * Return an object-readable Map key.
             */
            public function __toString(): string
            {
                ++$this->calls;

                return 'key';
            }
        };
        $encoder = new JsonEachRowEncoder([['map' => MapValue::fromPairs([[$key, 1]])]]);

        $this->assertFalse($encoder->mapsAsPairs);
        $this->assertSame(1, $key->calls);
        $this->assertSame(["{\"map\":{\"key\":1}}\n"], iterator_to_array($encoder));
        iterator_to_array($encoder);
        $this->assertSame(1, $key->calls);
    }

    public function testArrayPreflightSelectsPairModeForEveryMapInTheBatch(): void
    {
        $encoder = new JsonEachRowEncoder([
            ['map' => MapValue::fromPairs([['a', 1], ['a', 2]])],
            ['map' => MapValue::fromPairs([[true, 3], [false, 4]])],
        ]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertSame([
            "{\"map\":[{\"keys\":\"a\",\"values\":1},{\"keys\":\"a\",\"values\":2}]}\n",
            "{\"map\":[{\"keys\":true,\"values\":3},{\"keys\":false,\"values\":4}]}\n",
        ], iterator_to_array($encoder));
    }

    #[DataProvider('pairKeyTypes')]
    public function testDeclaredKeyTypesSelectPairModeEvenForEmptyMaps(string $declaration): void
    {
        $encoder = new JsonEachRowEncoder([['map' => MapValue::fromPairs([], Type::parse($declaration))]]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertSame(["{\"map\":[]}\n"], iterator_to_array($encoder));
    }

    /**
     * Provide key types whose JSON kind cannot be represented by object names.
     */
    public static function pairKeyTypes(): iterable
    {
        yield ['Map(Bool, String)'];
        yield ['Map(Tuple(UInt64, String), String)'];
        yield ['Map(Array(UInt64), String)'];
        yield ['Map(Variant(UInt64, String), String)'];
        yield ['Map(Dynamic, String)'];
    }

    public function testNestedMapsSelectPairModeWithoutChangingPlainArrayShapes(): void
    {
        $encoder = new JsonEachRowEncoder([[
            'map' => MapValue::fromArray(['nested' => MapValue::fromPairs([[[1, 2], 'value']])]),
            'json' => ['field' => [1, 2]],
            'tuple' => ['first' => 'a', 'second' => 2],
        ]]);
        $row = (new BinaryJsonDecoder)->decode(iterator_to_array($encoder)[0]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertCount(1, $row->map);
        $this->assertSame('nested', $row->map[0]->keys);
        $this->assertCount(1, $row->map[0]->values);
        $this->assertSame([1, 2], $row->map[0]->values[0]->keys);
        $this->assertSame('value', $row->map[0]->values[0]->values);
        $this->assertSame([1, 2], $row->json->field);
        $this->assertSame('a', $row->tuple->first);
    }

    public function testPairModePreservesNamedTupleKeysAndBinaryNestedMaps(): void
    {
        $key = ['number' => 42, 'label' => "\xff"];
        $map = MapValue::fromPairs([[$key, MapValue::fromPairs([["\0", "\xfe"]])]]);
        $encoder = new JsonEachRowEncoder([['map' => $map]]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertSame(["{\"map\":[{\"keys\":{\"number\":42,\"label\":\"\xff\"},\"values\":[{\"keys\":\"\\u0000\",\"values\":\"\xfe\"}]}]}\n"], iterator_to_array($encoder));
        $this->assertSame($key, $map->pairs()[0][0]);
    }

    public function testPolymorphicMapKeysKeepTheirJsonTokensWithoutChoosingServerSubtypes(): void
    {
        $map = MapValue::fromPairs([[42, 'number'], ['42', 'numeric string'], ['word', 'text']], Type::parse('Map(Variant(UInt64, String), String)'));
        $encoder = new JsonEachRowEncoder([['map' => $map]]);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertSame(["{\"map\":[{\"keys\":42,\"values\":\"number\"},{\"keys\":\"42\",\"values\":\"numeric string\"},{\"keys\":\"word\",\"values\":\"text\"}]}\n"], iterator_to_array($encoder));
    }

    public function testStreamingMapModeMustBeChosenBeforeEncoding(): void
    {
        $rows = (static function () {
            yield ['map' => MapValue::fromPairs([[true, 1]])];
        })();
        $encoder = new JsonEachRowEncoder($rows);

        $this->assertFalse($encoder->mapsAsPairs);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mapsAsPairs()');

        iterator_to_array($encoder);
    }

    public function testExplicitPairModeSupportsStreamingSources(): void
    {
        $rows = (static function () {
            yield ['map' => MapValue::fromPairs([[true, 1]])];
        })();

        $this->assertSame(["{\"map\":[{\"keys\":true,\"values\":1}]}\n"], iterator_to_array(new JsonEachRowEncoder($rows, mapsAsPairs: true)));
    }

    public function testRequestModeCanRaiseAStreamingSourcesMapMode(): void
    {
        $rows = (static function () {
            yield ['map' => MapValue::fromPairs([[[1, 2], 'value']])];
        })();
        $encoder = new JsonEachRowEncoder($rows);

        $this->assertFalse($encoder->mapsAsPairs);
        $this->assertSame(["{\"map\":[{\"keys\":[1,2],\"values\":\"value\"}]}\n"], iterator_to_array($encoder->encodeRows(true)));
        $this->assertFalse($encoder->mapsAsPairs);
    }

    public function testSharedRequestModeReusesTheNormalizedArraySnapshot(): void
    {
        $value = new class implements JsonSerializable {
            public int $calls = 0;

            public int $value = 1;

            /**
             * Count conversions while exposing the current value.
             */
            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return $this->value;
            }
        };
        $encoder = new JsonEachRowEncoder([['map' => MapValue::fromArray(['key' => $value])]]);
        $value->value = 2;

        $this->assertSame(["{\"map\":{\"key\":1}}\n"], iterator_to_array($encoder));
        $pairs = ["{\"map\":[{\"keys\":\"key\",\"values\":1}]}\n"];
        $this->assertSame($pairs, iterator_to_array($encoder->encodeRows(true)));
        $this->assertSame($pairs, iterator_to_array($encoder->encodeRows(true)));
        $this->assertSame(1, $value->calls);
        $this->assertFalse($encoder->mapsAsPairs);
    }

    public function testEncodingUsesExactlyTheRequestedMapMode(): void
    {
        $encoder = new JsonEachRowEncoder([['map' => MapValue::fromArray(['key' => 1])]], mapsAsPairs: true);

        $this->assertTrue($encoder->mapsAsPairs);
        $this->assertSame(["{\"map\":{\"key\":1}}\n"], iterator_to_array($encoder->encodeRows(false)));
        $this->assertSame(["{\"map\":[{\"keys\":\"key\",\"values\":1}]}\n"], iterator_to_array($encoder));
    }

    public function testGeneratorConversionsAreLazyAndDoNotRetainPreviousValues(): void
    {
        $references = [];
        $calls = 0;
        $rows = (static function () use (&$references, &$calls) {
            for ($index = 0; $index < 3; ++$index) {
                $value = new class($index, $calls) implements JsonSerializable {
                    /**
                     * Track this row's conversion through the shared counter.
                     */
                    public function __construct(protected int $index, protected int &$calls)
                    {
                    }

                    /**
                     * Record lazy conversion of this row's value.
                     */
                    public function jsonSerialize(): mixed
                    {
                        ++$this->calls;

                        return (object) ['index' => $this->index];
                    }
                };
                $references[] = WeakReference::create($value);

                yield ['value' => $value];

                unset($value);
            }
        })();
        $encoder = new JsonEachRowEncoder($rows);
        $iterator = $encoder->getIterator();

        $this->assertSame(0, $calls);
        $this->assertSame("{\"value\":{\"index\":0}}\n", $iterator->current());
        $this->assertSame(1, $calls);
        $iterator->next();
        $this->assertSame("{\"value\":{\"index\":1}}\n", $iterator->current());
        $this->assertSame(2, $calls);
        $this->assertNull($references[0]->get());
        $iterator->next();
        $this->assertSame(3, $calls);
        $this->assertNull($references[1]->get());
        $iterator->next();
        $this->assertFalse($iterator->valid());

        // PHP retains the final yielded value until the source generator is released.
        unset($iterator, $encoder, $rows);

        $this->assertNull($references[2]->get());
    }

    public function testGeneratorConversionFailuresKeepTheirOriginalException(): void
    {
        $failure = new LogicException('Caller conversion failed.');
        $rows = (static function () use ($failure) {
            yield ['value' => 1];
            yield ['value' => new class($failure) implements JsonSerializable {
                /**
                 * Hold the exact failure to propagate during conversion.
                 */
                public function __construct(protected LogicException $failure)
                {
                }

                /**
                 * Fail when this row reaches normalization.
                 */
                public function jsonSerialize(): mixed
                {
                    throw $this->failure;
                }
            }];
        })();
        $iterator = (new JsonEachRowEncoder($rows))->getIterator();

        $this->assertSame("{\"value\":1}\n", $iterator->current());
        $this->expectExceptionObject($failure);

        $iterator->next();
    }

    #[DataProvider('invalidColumns')]
    public function testInvalidExplicitColumnsFailBeforeEncoding(array $columns): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JsonEachRowEncoder([], $columns);
    }

    /**
     * Provide invalid explicit column lists.
     */
    public static function invalidColumns(): iterable
    {
        yield [['id', 'id']];
        yield [['']];
        yield [[0]];
        yield [[['id']]];
        yield [['name' => 'id']];
    }

    public function testEmptyRowsAndNumericColumnNamesRemainObjects(): void
    {
        $this->assertSame([], iterator_to_array(new JsonEachRowEncoder([])));
        $this->assertSame(["{}\n", "{}\n"], iterator_to_array(new JsonEachRowEncoder([[], []])));
        $this->assertSame(["{\"0\":\"value\"}\n"], iterator_to_array(new JsonEachRowEncoder([['0' => 'value']])));
    }

    public function testExpressionsAreRejectedInsteadOfBeingSerializedAsObjects(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SQL expressions cannot be encoded');

        new JsonEachRowEncoder([['id' => new Expression('generateUUIDv4()')]]);
    }

    public function testResourcesFailDuringArrayPreflight(): void
    {
        $resource = fopen('php://memory', 'r+');

        try {
            $this->expectException(JsonException::class);
            $this->expectExceptionCode(JSON_ERROR_UNSUPPORTED_TYPE);
            $this->expectExceptionMessage('Type is not supported');

            new JsonEachRowEncoder([['value' => $resource]]);
        } finally {
            fclose($resource);
        }
    }

    public function testRecursiveValuesFailDuringArrayPreflight(): void
    {
        $value = (object) [];
        $value->self = $value;

        $this->expectException(JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_DEPTH);

        new JsonEachRowEncoder([['value' => $value]]);
    }
}
