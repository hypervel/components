<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use WeakReference;

use function array_map;
use function is_int;
use function property_exists;
use function str_replace;
use function substr;

class NativeConversionTest extends TestCase
{
    #[DataProvider('documents')]
    public function testConvertsResolvedDocuments(string $source, mixed $expected): void
    {
        $this->assertSame($expected, Yaml::parse($source));
    }

    /**
     * Supply ordinary values and the distinct native projections of collection tags.
     */
    public static function documents(): iterable
    {
        yield 'empty source' => ['', null];
        yield 'scalar' => ['42', 42];
        yield 'empty mapping' => ['{}', []];
        yield 'empty sequence' => ['[]', []];
        yield 'nested values' => ["on: [push, pull_request]\nenabled: true\nretries: 3\n", ['on' => ['push', 'pull_request'], 'enabled' => true, 'retries' => 3]];
        yield 'typed keys' => ['{ 1: int, 1.0: float, true: bool, null: nil }', [1 => 'int', '1.0' => 'float', 'true' => 'bool', 'null' => 'nil']];
        yield 'exponent key' => ['{ 1e3: value }', ['1000.0' => 'value']];
        yield 'binary key' => ['{ !!binary /wA=: bytes }', ["\xff\0" => 'bytes']];
        yield 'scalar alias' => ['[ &number 42, *number ]', [42, 42]];
        yield 'collection alias' => ['[ &list [1, null], *list ]', [[1, null], [1, null]]];
        yield 'set' => ['!!set { red, blue }', ['red', 'blue']];
        yield 'set collection member' => ['!!set { ? [a, b] }', [['a', 'b']]];
        yield 'set null alias' => ["nil: &nil null\nset: !!set { item: *nil }", ['nil' => null, 'set' => ['item']]];
        yield 'pairs preserve repetitions' => ['!!pairs [ { a: 1 }, { a: 2 } ]', [['a', 1], ['a', 2]]];
        yield 'pairs keep collection keys' => ['!!pairs [ { ? [a, b] : value } ]', [[['a', 'b'], 'value']]];
        yield 'pairs alias row' => ['!!pairs [ &row { a: 1 }, *row ]', [['a', 1], ['a', 1]]];
        yield 'ordered map' => ['!!omap [ { b: 2 }, { a: 1 } ]', ['b' => 2, 'a' => 1]];
        yield 'ordered integer keys' => ['!!omap [ { 0: first }, { 1: second } ]', ['first', 'second']];
        yield 'collection key' => ["? [a, b]\n: value", ['[ a, b ]' => 'value']];
    }

    public function testLargeIntegerValuesRemainExact(): void
    {
        $value = Yaml::parse('18446744073709551615');
        $this->assertInstanceOf(BigInteger::class, $value);
        $this->assertSame('18446744073709551615', (string) $value);
    }

    #[DataProvider('objectDocuments')]
    public function testConvertsMappingsToObjectsWithoutChangingSequenceOrSpecialCollectionShapes(string $source, mixed $expected): void
    {
        $this->assertEquals($expected, Yaml::parse($source, conversion: new ConversionOptions(associative: false)));
    }

    /**
     * Supply object mappings alongside lists and specialized collection projections.
     */
    public static function objectDocuments(): iterable
    {
        yield 'empty mapping' => ['{}', new stdClass];
        yield 'empty sequence' => ['[]', []];
        yield 'integer-keyed mapping' => ['{ 0: first, 1: second }', (object) ['first', 'second']];
        yield 'nested mappings and lists' => ['{ settings: {}, steps: [{ run: build }, []] }', (object) ['settings' => new stdClass, 'steps' => [(object) ['run' => 'build'], []]]];
        yield 'set' => ['!!set { red, blue }', ['red', 'blue']];
        yield 'set mapping member' => ['!!set { ? { name: red } }', [(object) ['name' => 'red']]];
        yield 'pairs' => ['!!pairs [{ a: {} }, { a: [] }]', [['a', new stdClass], ['a', []]]];
        yield 'ordered map' => ['!!omap [{ a: {} }, { b: [] }]', ['a' => new stdClass, 'b' => []]];
        yield 'empty and interior null names' => ['{ "": empty, "a\0b": interior }', (object) ['' => 'empty', "a\0b" => 'interior']];
        yield 'set null-prefix member' => ['!!set { "\0name" }', ["\0name"]];
        yield 'pairs null-prefix key' => ['!!pairs [{ "\0name": value }]', [["\0name", 'value']]];
        yield 'ordered map null-prefix key' => ['!!omap [{ "\0name": value }]', ["\0name" => 'value']];
    }

    #[DataProvider('invalidObjectKeys')]
    public function testObjectModeRejectsNullPrefixedPropertyNamesAtTheirSourceKey(string $source, string $key): void
    {
        $document = Yaml::parseDocument($source, new ParseOptions(schema: Schema::core()->withMergeKeys()));
        $this->assertSame([$key => 'value'], $document->toNative());

        try {
            $document->toNative(new ConversionOptions(associative: false));
        } catch (ConversionException $exception) {
            $this->assertStringContainsString('PHP object property', $exception->getMessage());
            $this->assertStringContainsString('starts with a null byte', $exception->getMessage());
            $this->assertNotNull($exception->range);
            $this->assertSame('"' . str_replace("\0", '\0', $key) . '"', substr($source, $exception->range[0], $exception->range[1] - $exception->range[0]));

            return;
        }

        $this->fail('A null-prefixed PHP property name was accepted.');
    }

    /**
     * Reject inaccessible and visibility-mangled properties, including inherited keys.
     */
    public static function invalidObjectKeys(): iterable
    {
        yield 'plain prefix' => ['{ "\0name": value }', "\0name"];
        yield 'visibility prefix' => ['{ "\0*\0name": value }', "\0*\0name"];
        yield 'merged key' => ['{ <<: { "\0name": value } }', "\0name"];
    }

    public function testObjectAliasesOwnIndependentMappingsIncludingThoseInsideSequencesAndMerges(): void
    {
        $document = Yaml::parseDocument(
            '{ original: &original { child: { value: 1 } }, alias: *original, list: &list [*original], listAlias: *list, merged: { <<: *original } }',
            new ParseOptions(schema: Schema::core()->withMergeKeys()),
        );
        $value = $document->toNative(new ConversionOptions(associative: false));
        $occurrences = [$value->original, $value->alias, $value->list[0], $value->listAlias[0], $value->merged];

        foreach ($occurrences as $index => $occurrence) {
            $this->assertSame(1, $occurrence->child->value);
            $occurrence->child->value = $index + 2;
        }

        $this->assertSame([2, 3, 4, 5, 6], array_map(fn ($occurrence) => $occurrence->child->value, $occurrences));
        $this->assertSame(1, $document->toNative()['original']['child']['value']);
    }

    #[DataProvider('collisions')]
    public function testRejectsDistinctYamlKeysThatPhpWouldOverwrite(string $source): void
    {
        $document = Yaml::parseDocument($source, new ParseOptions(schema: Schema::core()->withMergeKeys()));
        $document->throwIfInvalid();
        foreach ([true, false] as $associative) {
            try {
                $document->toNative(new ConversionOptions(associative: $associative));
            } catch (ConversionException $exception) {
                $this->assertStringContainsString('Distinct YAML keys', $exception->getMessage());

                continue;
            }

            $this->fail('Distinct YAML keys overwrote a native key.');
        }
    }

    /**
     * Exercise the shared insertion boundary through ordinary, ordered and merged maps.
     */
    public static function collisions(): iterable
    {
        yield 'integer and string with null value' => ['{ 1: null, "1": text }'];
        yield 'native maximum' => ['{ ' . PHP_INT_MAX . ': integer, "' . PHP_INT_MAX . '": text }'];
        yield 'first oversized integer' => ['{ 9223372036854775808: integer, "9223372036854775808": text }'];
        yield 'float and string' => ['{ 1.0: float, "1.0": text }'];
        yield 'boolean and string' => ['{ true: bool, "true": text }'];
        yield 'collection and string' => ['{ ? [a, b] : list, "[ a, b ]": text }'];
        yield 'ordered map' => ['!!omap [ { 1: null }, { "1": text } ]'];
        yield 'merge and local' => ['{ <<: { 1: null }, "1": text }'];
        yield 'merge sources' => ['{ <<: [ { 1: null }, { "1": text } ] }'];
    }

    public function testMergePrecedenceUsesYamlKeysBeforeNativeProjection(): void
    {
        $options = new ParseOptions(schema: Schema::core()->withMergeKeys());
        $source = "first: &first { a: 1, shared: first }\nsecond: &second { b: 2, shared: second }\nresult:\n  before: local\n  <<: [*first, *second]\n  a: override\n  after: local\n";
        $this->assertSame(['before' => 'local', 'shared' => 'first', 'b' => 2, 'a' => 'override', 'after' => 'local'], Yaml::parse($source, $options)['result']);
        $this->assertSame(['b' => 'nested', 'a' => 'local'], Yaml::parse('{ <<: { <<: { a: inherited, b: nested } }, a: local }', $options));
        $this->assertSame([16 => 'local'], Yaml::parse('{ <<: { 0x10: inherited }, 16: local }', $options));
    }

    #[DataProvider('literalMergeKeys')]
    public function testStringMergeSpellingsStayLiteral(string $key): void
    {
        $this->assertSame(['<<' => ['a' => 1]], Yaml::parse("{ {$key}: { a: 1 } }", new ParseOptions(schema: Schema::core()->withMergeKeys())));
    }

    /**
     * Keep explicit and quoted string spellings distinct from the merge tag.
     */
    public static function literalMergeKeys(): array
    {
        return [['"<<"'], ['!!str <<'], ['! <<']];
    }

    #[DataProvider('unconvertibleDocuments')]
    public function testRejectsUnsupportedMeaningAndInvalidMergeOperands(string $source, string $message): void
    {
        $document = Yaml::parseDocument($source, new ParseOptions(schema: Schema::core()->withMergeKeys()));
        $document->throwIfInvalid();
        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage($message);

        $document->toNative();
    }

    /**
     * Cover nodes that remain representable but cannot be projected natively.
     */
    public static function unconvertibleDocuments(): iterable
    {
        yield 'unknown scalar' => ['!Unknown value', 'has no native conversion'];
        yield 'unknown collection' => ['!Unknown [value]', 'has no native conversion'];
        yield 'unknown pair row' => ['!!pairs [ !Unknown { a: value } ]', 'has no native conversion'];
        yield 'unknown ordered row' => ['!!omap [ !Unknown { a: value } ]', 'has no native conversion'];
        yield 'unknown merge source' => ['{ <<: !Unknown { a: value } }', 'has no native conversion'];
        yield 'unknown collection key child' => ['{ ? [!Unknown value] : result }', 'has no native conversion'];
        yield 'scalar merge' => ['{ <<: 42 }', 'must be a mapping'];
        yield 'sequence scalar merge' => ['{ <<: [42] }', 'Every merge source'];
        yield 'recursive alias' => ['&root [*root]', 'cyclic YAML graph'];
        yield 'recursive merge' => ['&root { <<: *root }', 'cyclic YAML graph'];
    }

    public function testCollectionKeyProjectionOmitsCommentsAndAnchorsAndInlinesAliases(): void
    {
        $source = "name: &name value\n? [*name, { *name : *name }] # key comment\n: result\n";
        $this->assertSame(['name' => 'value', '[ value, { value: value } ]' => 'result'], Yaml::parse($source));

        $document = Yaml::parseDocument("? !!set { item: &nil null }\n: value\n");
        $set = $document->value->pairs()->current()->key;
        $set->get('item')->comment = 'ignored';
        $this->assertSame(['!!set { item }' => 'value'], $document->toNative());
    }

    public function testReviverRunsPerOccurrenceAfterAliasConversionAndReindexesRemovedItems(): void
    {
        $paths = [];
        $options = new ConversionOptions(reviver: function (mixed $key, mixed $value, array $path) use (&$paths): mixed {
            $paths[] = $path;

            return match (true) {
                $path === [0, 0] => VisitAction::Remove,
                $path === [1, 0] => 99,
                default => $value,
            };
        });
        $document = Yaml::parseDocument('[ &list [1, 2], *list ]');
        $this->assertSame([[2], [99, 2]], $document->toNative($options));
        $this->assertSame([[0, 0], [0, 1], [0], [1, 0], [1, 1], [1], []], $paths);
        $this->assertSame([[1, 2], [1, 2]], $document->toNative());
    }

    public function testReviverDoesNotTraverseReturnedContainersOrTreatNullAsRemoval(): void
    {
        $calls = 0;
        $this->assertSame(['a' => ['nested' => 1], 'b' => null], Yaml::parse('{ a: 1, b: 2 }', conversion: new ConversionOptions(
            reviver: function (mixed $key, mixed $value) use (&$calls): mixed {
                ++$calls;

                return match ($key) {
                    'a' => ['nested' => $value],
                    'b' => null,
                    default => $value,
                };
            },
        )));
        $this->assertSame(3, $calls);
        $this->assertNull(Yaml::parse('1', conversion: new ConversionOptions(reviver: fn () => VisitAction::Remove)));
    }

    public function testObjectReviverVisitsAliasChildrenOncePerOccurrenceWithStringPropertyPaths(): void
    {
        $paths = [];
        $document = Yaml::parseDocument('[ &list [{ 0: 1 }], *list ]');
        $value = $document->toNative(new ConversionOptions(
            reviver: function (mixed $key, mixed $value, array $path) use (&$paths): mixed {
                $paths[] = [$key, $path];

                return is_int($value) ? $value + 1 : $value;
            },
            associative: false,
        ));

        $this->assertSame(2, $value[0][0]->{'0'});
        $this->assertSame(2, $value[1][0]->{'0'});
        $this->assertNotSame($value[0][0], $value[1][0]);
        $this->assertSame([
            ['0', [0, 0, '0']], [0, [0, 0]], [0, [0]],
            ['0', [1, 0, '0']], [0, [1, 0]], [1, [1]], [null, []],
        ], $paths);
    }

    public function testObjectReviverRemovesPropertiesWithoutReindexingOrTraversingReturnedValues(): void
    {
        $calls = 0;
        $value = Yaml::parse('{ 0: remove, 1: replace, 2: null }', conversion: new ConversionOptions(
            reviver: function (mixed $key, mixed $value) use (&$calls): mixed {
                ++$calls;

                return match ($key) {
                    '0' => VisitAction::Remove,
                    '1' => (object) ['nested' => $value],
                    default => $value,
                };
            },
            associative: false,
        ));

        $this->assertFalse(property_exists($value, '0'));
        $this->assertSame('replace', $value->{'1'}->nested);
        $this->assertTrue(property_exists($value, '2'));
        $this->assertNull($value->{'2'});
        $this->assertSame(4, $calls);
        $this->assertNull(Yaml::parse('{}', conversion: new ConversionOptions(
            reviver: fn () => VisitAction::Remove,
            associative: false,
        )));
    }

    public function testReviverExceptionsPropagateUnchanged(): void
    {
        $failure = new RuntimeException('Application transformation failed.');

        try {
            Yaml::parse('1', conversion: new ConversionOptions(reviver: fn () => throw $failure));
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);

            return;
        }

        $this->fail('The reviver exception was swallowed.');
    }

    #[DataProvider('reviverTraversalControls')]
    public function testReviversRejectTraversalControls(VisitAction $control): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Revivers support VisitAction::Remove');

        Yaml::parse('value', conversion: new ConversionOptions(reviver: fn () => $control));
    }

    /**
     * Supply controls that apply only to node traversal.
     */
    public static function reviverTraversalControls(): array
    {
        return [[VisitAction::Skip], [VisitAction::Stop]];
    }

    public function testConversionChecksDepthWithoutAliases(): void
    {
        $document = Yaml::parseDocument('[[value]]');
        $this->assertSame([['value']], $document->toNative(new ConversionOptions(maxDepth: 3)));
        $this->expectException(DepthLimitException::class);
        $document->toNative(new ConversionOptions(maxDepth: 2));
    }

    #[DataProvider('releasedDocuments')]
    public function testConversionDoesNotRetainDocumentsUntilCycleCollection(string $source, bool $collision): void
    {
        $document = Yaml::parseDocument($source);
        $reference = WeakReference::create($document);
        $failed = false;

        try {
            $document->toNative();
        } catch (ConversionException $exception) {
            $this->assertStringContainsString('Distinct YAML keys', $exception->getMessage());
            $failed = true;
            unset($exception);
        }

        $this->assertSame($collision, $failed);
        unset($document);

        $this->assertNull($reference->get());
    }

    /**
     * Exercise ordinary and complex keys on success and after native collisions.
     */
    public static function releasedDocuments(): array
    {
        return [
            ['{ name: value }', false],
            ['{ ? [a, b] : value }', false],
            ['{ 1: value, "1": collision }', true],
            ['{ ? [a, b] : value, "[ a, b ]": collision }', true],
        ];
    }

    public function testNativeEntryPointRejectsMultipleDocuments(): void
    {
        $this->expectException(ParseException::class);
        Yaml::parse("one\n---\ntwo");
    }
}
