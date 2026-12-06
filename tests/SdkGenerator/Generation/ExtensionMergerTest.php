<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class ExtensionMergerTest extends TestCase
{
    public function testMergesEqualAndOneSidedValuesWithoutMutatingSources(): void
    {
        $left = $this->extensions(['x-zulu' => null, 'x-shared' => (object) ['a' => 1, 'b' => 2]], 'left');
        $right = $this->extensions(['x-alpha' => false, 'x-shared' => (object) ['b' => 2, 'a' => 1]], 'right');
        $merged = (new ExtensionMerger)->merge($left, $right);

        $this->assertSame(['x-alpha', 'x-shared', 'x-zulu'], array_keys($merged));
        $this->assertSame($left['x-shared'], $merged['x-shared']);
        $this->assertSame($left['x-zulu'], $merged['x-zulu']);
        $this->assertSame($right['x-alpha'], $merged['x-alpha']);
        $this->assertSame(['x-zulu', 'x-shared'], array_keys($left));
        $this->assertSame([], (new ExtensionMerger)->merge());
    }

    public function testUnionsStructuredArraysByValueAndRetainsOriginalElementLocations(): void
    {
        $core = (object) ['group' => '', 'version' => 'v1', 'kind' => 'DeleteOptions'];
        $apps = (object) ['group' => 'apps', 'version' => 'v1', 'kind' => 'DeleteOptions'];
        $left = $this->extensions(['x-kubernetes-group-version-kind' => [$core]], 'core');
        $right = $this->extensions(['x-kubernetes-group-version-kind' => [
            $apps, (object) ['kind' => 'DeleteOptions', 'version' => 'v1', 'group' => ''],
        ]], 'apps');
        $merger = new ExtensionMerger;
        $merged = $merger->merge($left, $right)['x-kubernetes-group-version-kind'];
        $reversed = $merger->merge($right, $left)['x-kubernetes-group-version-kind'];

        $this->assertCount(2, $merged->value);
        $this->assertTrue($merged->equals($reversed));
        $this->assertContains($left['x-kubernetes-group-version-kind']->get(0), $merged->value);
        $this->assertContains($right['x-kubernetes-group-version-kind']->get(0), $merged->value);
        $this->assertCount(1, $left['x-kubernetes-group-version-kind']->value);
        $this->assertCount(2, $right['x-kubernetes-group-version-kind']->value);
    }

    public function testArrayIdentityKeepsKindsAndNestedListOrderDistinct(): void
    {
        $left = $this->extensions(['x-values' => [1, 1.0, '1', (object) [], [], [1, 2], 0.0]], 'left');
        $right = $this->extensions(['x-values' => [[2, 1], -0.0, 1, 1.0]], 'right');
        $values = (new ExtensionMerger)->merge($left, $right)['x-values'];

        $this->assertCount(8, $values->value);
        $this->assertTrue($values->equals((new ExtensionMerger)->merge($right, $left)['x-values']));
    }

    public function testLargeIntegerMetadataDeduplicatesByExactDigits(): void
    {
        $left = $this->extensions(['x-values' => [BigInteger::fromString('18446744073709552000')]], 'left');
        $right = $this->extensions(['x-values' => [BigInteger::fromString('18446744073709552000'), BigInteger::fromString('18446744073709552001'), '18446744073709552000']], 'right');
        $values = (new ExtensionMerger)->merge($left, $right)['x-values'];

        $this->assertCount(3, $values->value);
        $this->assertTrue($values->equals((new ExtensionMerger)->merge($right, $left)['x-values']));
        $this->assertContains($left['x-values']->get(0), $values->value);
    }

    #[DataProvider('conflictingValues')]
    public function testRejectsNonArrayConflictsWithBothLocations(mixed $left, mixed $right): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Extension [x-value] conflicts at [/left.json#/x-value (source: left, definition: /sdk.php)] and [/right.json#/x-value (source: right, definition: /sdk.php)]');

        (new ExtensionMerger)->merge(
            $this->extensions(['x-value' => $left], 'left'),
            $this->extensions(['x-value' => $right], 'right'),
        );
    }

    /**
     * Reject incompatible scalar and object metadata without recursively merging it.
     */
    public static function conflictingValues(): iterable
    {
        yield 'different scalars' => [true, false];
        yield 'integer and float' => [1, 1.0];
        yield 'different objects' => [(object) ['a' => 1], (object) ['b' => 2]];
        yield 'object and list' => [(object) [], []];
        yield 'null and string' => [null, ''];
    }

    /**
     * Retain separate input documents and literal extension pointers.
     *
     * @return array<string, SourceNode>
     */
    private function extensions(array $values, string $source): array
    {
        return SourceNode::from((object) $values, new SourcePointer('/sdk.php', $source, '/' . $source . '.json'))->value;
    }
}
