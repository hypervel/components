<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function array_map;
use function iterator_to_array;

class SequenceTest extends TestCase
{
    public function testIndexesSupportNegativeOffsetsAndAppendingWithoutGaps(): void
    {
        $sequence = new Sequence(Schema::core());
        $this->assertSame($sequence, $sequence->push('first', null)->set(2, 'last'));
        $this->assertSame('first', $sequence->get(-3)->value);
        $this->assertNull($sequence->get(-2)->value);
        $this->assertTrue($sequence->has(1));
        $this->assertFalse($sequence->has(-4));
        $sequence->set(-1, 'changed');
        $this->assertSame('changed', $sequence->get(2)->value);
        $this->assertSame([0, 1, 2], array_keys(iterator_to_array($sequence)));
    }

    #[DataProvider('invalidIndexes')]
    public function testSettingOutsideTheContiguousRangeFails(int $index): void
    {
        $sequence = new Sequence(Schema::core());
        $sequence->push('first', 'last');
        $this->expectException(OutOfBoundsException::class);

        $sequence->set($index, 'value');
    }

    /**
     * Supply indexes beyond either permitted edge.
     */
    public static function invalidIndexes(): array
    {
        return [[3], [-3]];
    }

    public function testScalarReplacementRetainsPresentationWithoutMutatingASharedNode(): void
    {
        $schema = Schema::core();
        $shared = new Scalar('old', $schema->string(), $schema);
        $shared->style = ScalarStyle::Folded;
        $shared->comment = 'Retained';
        $sequence = new Sequence($schema, [$shared, $shared]);
        $sequence->set(0, 'new');

        $this->assertSame('new', $sequence->get(0)->value);
        $this->assertSame('Retained', $sequence->get(0)->comment);
        $this->assertSame(ScalarStyle::Folded, $sequence->get(0)->style);
        $this->assertSame($shared, $sequence->get(1));
        $this->assertSame('old', $shared->value);
    }

    public function testPushWrapsNativeSiblingsIndependentlyAndPreservesExplicitNodes(): void
    {
        $schema = Schema::core();
        $explicit = new Scalar('explicit', $schema->string(), $schema);
        $explicit->anchor = 'a1';
        $shared = (object) ['value' => 'shared'];
        $sequence = new Sequence($schema);
        $sequence->push($shared, $shared, $explicit);

        $this->assertNull($sequence->get(0)->anchor);
        $this->assertInstanceOf(Mapping::class, $sequence->get(1));
        $this->assertNotSame($sequence->get(0), $sequence->get(1));
        $this->assertNull($sequence->get(1)->anchor);
        $this->assertSame('shared', $sequence->get(1)->get('value')->value);
        $this->assertSame($explicit, $sequence->get(2));
    }

    public function testSpliceWrapsNativeValuesAndReturnsRemovedNodes(): void
    {
        $schema = Schema::core();
        $sequence = new Sequence($schema);
        $sequence->push('first', 'removed', 'last');
        $original = $sequence->get(1);
        $shared = (object) ['value' => 'shared'];
        $removed = $sequence->splice(1, 1, $shared, $shared);

        $this->assertSame([$original], $removed);
        $this->assertSame('first', $sequence->get(0)->value);
        $this->assertNotSame($sequence->get(1), $sequence->get(2));
        $this->assertSame('shared', $sequence->get(2)->get('value')->value);
        $this->assertSame('last', $sequence->get(3)->value);
        $this->assertCount(2, $sequence->splice(-2));
        $this->assertCount(2, $sequence);
    }

    public function testSpliceRejectsANegativeRemovalCount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Sequence(Schema::core()))->splice(0, -1);
    }

    #[DataProvider('nativeEdits')]
    public function testNestedNativeEditsDoNotRedirectAnOuterAlias(string $method): void
    {
        $document = Yaml::parseDocument("original: &a1 old\nnested: []\nlater: *a1\n");
        $sequence = $document->value->get('nested');
        $shared = (object) ['name' => 'new'];

        match ($method) {
            'set' => $sequence->set(0, [$shared, $shared]),
            'push' => $sequence->push($shared, $shared),
            'splice' => $sequence->splice(0, 0, $shared, $shared),
        };

        $this->assertSame('old', $document->toNative()['later']);
        $this->assertSame('old', Yaml::parse($document->toYaml())['later']);
    }

    /**
     * Cover each native sequence edit's construction path.
     */
    public static function nativeEdits(): array
    {
        return [['set'], ['push'], ['splice']];
    }

    public function testRecursiveNativeEditsFailWithoutInstallingPartialSiblings(): void
    {
        $sequence = new Sequence(Schema::core());
        $sequence->push('original');
        $recursive = (object) [];
        $recursive->self = $recursive;

        try {
            $sequence->push('not installed', $recursive);
            $this->fail('Expected recursive native wrapping to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Document::createNode()', $exception->getMessage());
        }

        $this->assertCount(1, $sequence);
        $this->assertSame('original', $sequence->get(0)->value);
    }

    public function testRemovingAnEntryKeepsDenseIndexesAndMissingRemovalIsHarmless(): void
    {
        $sequence = new Sequence(Schema::core());
        $sequence->push('first', 'middle', 'last')->forget(-2)->forget(9);

        $this->assertSame(['first', 'last'], array_map(fn (Scalar $node) => $node->value, iterator_to_array($sequence)));
        $this->assertSame([0, 1], array_keys(iterator_to_array($sequence)));
    }

    public function testFailedBatchConstructionDoesNotInstallPartialEntries(): void
    {
        $sequence = new Sequence(Schema::core());
        $sequence->push('original');

        try {
            $sequence->push('not installed', $this);
            $this->fail('Expected unsupported object construction to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(self::class, $exception->getMessage());
        }

        $this->assertCount(1, $sequence);
        $this->assertSame('original', $sequence->get(0)->value);
    }

    public function testCopiesKeepTheSameSharedAndRecursiveRepresentation(): void
    {
        $schema = Schema::core();
        $shared = new Scalar('shared', $schema->string(), $schema);
        $sequence = new Sequence($schema, [$shared, $shared]);
        $sequence->push($sequence);
        $copy = $sequence->copy();

        $this->assertNotSame($shared, $copy->get(0));
        $this->assertSame($copy->get(0), $copy->get(1));
        $this->assertSame($copy, $copy->get(2));
        $copy->get(0)->comment = 'copy';
        $this->assertNull($shared->comment);
    }
}
