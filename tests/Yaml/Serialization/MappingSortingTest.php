<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Serialization\Stringifier;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function array_map;
use function implode;
use function iterator_to_array;
use function strcmp;

class MappingSortingTest extends TestCase
{
    #[DataProvider('orderedKeys')]
    public function testDefaultSortUsesNaturalScalarValuesWithoutChangingTheDocument(array $input, array $expected): void
    {
        $source = implode("\n", array_map(static fn (string $key, int $index): string => $key . ': value' . $index, $input, array_keys($input)));
        $document = Yaml::parseDocument($source)->throwIfInvalid();
        $original = iterator_to_array($document->value->pairs());
        $output = (new Stringifier($document, new DumpOptions(sortMapEntries: true)))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $values = array_map(static fn (Pair $pair): string => $pair->value->value, iterator_to_array($parsed->value->pairs()));
        $this->assertSame(array_map(static fn (int $index): string => 'value' . $index, $expected), $values);
        $this->assertSame($original, iterator_to_array($document->value->pairs()));
    }

    /**
     * Cover type grouping, exact numeric order, stable ties and precise timestamps.
     */
    public static function orderedKeys(): iterable
    {
        yield 'kinds' => [['z', '10', 'true', '2', 'null', 'false', 'a'], [4, 5, 2, 3, 1, 6, 0]];
        yield 'negative integers' => [['-2', '-10', '0', '-18446744073709551616', '18446744073709551616'], [3, 1, 0, 2, 4]];
        yield 'rounding boundary' => [['9007199254740993', '9007199254740992.0', '9007199254740992'], [1, 2, 0]];
        yield 'fractions' => [['-1', '-1.5', '0', '-0.5', '1.5', '1'], [1, 0, 3, 2, 5, 4]];
        yield 'nonfinite' => [['.nan', '.inf', '18446744073709551616', '-.inf', '0'], [3, 4, 2, 1, 0]];
        yield 'stable distinct tags' => [['!!float 1', '1', '!!str 1'], [0, 1, 2]];
        yield 'timestamps' => [[
            '!!timestamp 2001-09-09T01:46:40.12345678Z',
            '!!timestamp 2001-09-09T01:46:39.99999999Z',
            '!!timestamp 2001-09-09T01:46:40.1234567Z',
            '!!timestamp 2001-09-09T01:46:40.123456Z',
        ], [1, 3, 2, 0]];
        yield 'negative epochs' => [['!!timestamp 1969-12-31T23:59:59.9Z', '!!timestamp 1969-12-31T23:59:59.1Z'], [1, 0]];
    }

    public function testComplexKeysRequireAnExplicitComparatorEvenForOnePair(): void
    {
        $document = Yaml::parseDocument("? [a, b]\n: value")->throwIfInvalid();
        $this->expectException(DumpException::class);
        $this->expectExceptionMessage('requires a mapping sort callback');
        (new Stringifier($document, new DumpOptions(sortMapEntries: true)))->stringify();
    }

    public function testCustomComparatorCanSortCollectionKeys(): void
    {
        $document = Yaml::parseDocument("? [b]\n: second\n? [a]\n: first")->throwIfInvalid();
        $output = (new Stringifier($document, new DumpOptions(
            sortMapEntries: static fn (Pair $left, Pair $right): int => strcmp($left->value->value, $right->value->value),
        )))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame('first', iterator_to_array($parsed->value->pairs())[0]->value->value);
    }

    public function testSortingDoesNotRedirectAliasesAcrossShadowedAnchors(): void
    {
        $document = Yaml::parseDocument("a: &same first\nz: *same\nb: &same second")->throwIfInvalid();
        $this->expectException(DumpException::class);
        $this->expectExceptionMessage('does not follow its target anchor');
        (new Stringifier($document, new DumpOptions(sortMapEntries: true)))->stringify();
    }
}
