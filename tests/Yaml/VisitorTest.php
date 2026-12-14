<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Visitor;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_key_last;
use function array_map;
use function count;

class VisitorTest extends TestCase
{
    public function testReturningTheCurrentNodeOrPairContinuesThroughItsChildren(): void
    {
        $document = Yaml::parseDocument('first: &value [one, *value]');
        $root = $document->value;
        $pair = $document->getPair('first');
        $calls = [];

        $document->visit(function ($key, $node) use (&$calls) {
            $calls[] = $node;
            $this->assertLessThanOrEqual(6, count($calls));

            return $node;
        });

        $this->assertSame([$root, $pair, $pair->key, $pair->value, $pair->value->get(0), $pair->value->get(1)], $calls);
        $this->assertSame($root, $document->value);
        $this->assertSame($pair, $document->getPair('first'));
    }

    public function testClosureTraversalIncludesPairsAndCurrentAncestryWithoutFollowingAliases(): void
    {
        $document = Yaml::parseDocument('first: &value [one, *value]');
        $calls = [];
        $this->assertSame($document, $document->visit(function ($key, $node, $path) use (&$calls): void {
            $calls[] = [$key, $node::class, array_map(fn ($parent) => $parent::class, $path)];
            $path[] = 'callback-only';
        }));

        $this->assertSame([
            [null, Mapping::class, [Document::class]],
            [0, Pair::class, [Document::class, Mapping::class]],
            ['key', Scalar::class, [Document::class, Mapping::class, Pair::class]],
            ['value', Sequence::class, [Document::class, Mapping::class, Pair::class]],
            [0, Scalar::class, [Document::class, Mapping::class, Pair::class, Sequence::class]],
            [1, Alias::class, [Document::class, Mapping::class, Pair::class, Sequence::class]],
        ], $calls);
    }

    public function testSpecificTypedHandlersReplaceGenericHandlers(): void
    {
        $visitor = new class extends Visitor {
            public array $calls = [];

            /**
             * Record sets without also invoking the generic collection handler.
             */
            public function visitSet(string|int|null $key, Set $node, array $path): VisitAction
            {
                $this->calls[] = 'set';

                return VisitAction::Skip;
            }

            /**
             * Record collection kinds reached through the default delegation chain.
             */
            public function visitCollection(string|int|null $key, Collection $node, array $path): null
            {
                $this->calls[] = $node::class;

                return null;
            }

            /**
             * Record remaining node kinds without including pair wrappers.
             */
            public function visitNode(string|int|null $key, Node $node, array $path): null
            {
                $this->calls[] = $node instanceof Scalar ? $node->value : 'alias';

                return null;
            }
        };

        Yaml::parseDocument('[!!set {member: null}, &value {key: text}, *value]')->visit($visitor);
        $this->assertSame([Sequence::class, 'set', Mapping::class, 'key', 'text', 'alias'], $visitor->calls);
    }

    #[DataProvider('stopModes')]
    public function testMappingRemovalsSurviveLaterStopOrException(bool $throw): void
    {
        $document = Document::from(['first' => 1, 'second' => 2, 'third' => 3]);
        $failure = new RuntimeException('visitor failed');

        try {
            $document->visit(function ($key, $node) use ($document, $throw, $failure) {
                if (! $node instanceof Pair) {
                    return null;
                }

                if ($node->key->value === 'first') {
                    return VisitAction::Remove;
                }

                $this->assertFalse($document->has('first'));

                return $throw ? throw $failure : VisitAction::Stop;
            });
            $this->assertFalse($throw);
        } catch (RuntimeException $exception) {
            $this->assertTrue($throw);
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['second' => 2, 'third' => 3], $document->toNative());
    }

    /**
     * End traversal through either supported early-exit path.
     */
    public static function stopModes(): array
    {
        return [[false], [true]];
    }

    public function testMappingSnapshotSlotsStayStableAcrossRemovalAndJumps(): void
    {
        $document = Document::from(['first' => 1, 'second' => 2, 'third' => 3]);
        $indexes = [];
        $jumped = false;
        $document->visit(function ($key, $node) use (&$indexes, &$jumped) {
            if (! $node instanceof Pair) {
                return null;
            }

            $indexes[] = $key;

            if ($key === 0) {
                return VisitAction::Remove;
            }

            if (! $jumped) {
                $jumped = true;

                return 0;
            }

            return null;
        });

        $this->assertSame([0, 1, 1, 2], $indexes);
        $this->assertSame(['second' => 2, 'third' => 3], $document->toNative());
    }

    public function testKeyReplacementRefreshesThePairBeforeValueEdits(): void
    {
        $document = Document::from(['old' => 'original', 'tail' => 'last']);
        $original = $document->getPair('old');
        $visited = [];
        $document->visit(function ($key, $node, $path) use ($document, &$visited) {
            if (! $node instanceof Scalar) {
                return null;
            }

            $visited[] = $node->value;

            if ($key === 'key' && $node->value === 'old') {
                return $document->createNode('new');
            }

            if ($key === 'value' && $node->value === 'original') {
                $pair = $path[array_key_last($path)];
                $this->assertSame($document->getPair('new'), $pair);
                $this->assertSame('new', $pair->key->value);

                return $document->createNode('edited');
            }

            return null;
        });

        $this->assertSame(['old', 'new', 'original', 'edited', 'tail', 'last'], $visited);
        $this->assertSame('original', $original->value->value);
        $this->assertSame(['new' => 'edited', 'tail' => 'last'], $document->toNative());
        $this->assertFalse($document->has('old'));
    }

    public function testWholePairReplacementPreservesPositionAndChecksKeyCollisions(): void
    {
        $document = Document::from(['old' => 1, 'tail' => 2]);
        $replacement = $document->createPair('new', 3);
        $document->visit(fn ($key, $node) => $node instanceof Pair && $node->key->value === 'old' ? $replacement : null);

        $this->assertSame($replacement, $document->getPair('new'));
        $this->assertSame(['new' => 3, 'tail' => 2], $document->toNative());
        $collision = $document->createPair('tail', 'not installed');

        try {
            $document->visit(fn ($key, $node) => $node === $replacement ? $collision : null);
            $this->fail('Expected a duplicate replacement key to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Mapping keys must be unique.', $exception->getMessage());
        }

        $this->assertSame(['new' => 3, 'tail' => 2], $document->toNative());
    }

    public function testKeyValueAndRootRemovalProduceNullScalars(): void
    {
        $document = Document::from(['key' => 'value']);
        $document->visit(fn ($key, $node) => $node instanceof Scalar ? VisitAction::Remove : null);
        $pair = $document->value->getPair(null);
        $this->assertNull($pair->key->value);
        $this->assertNull($pair->value->value);
        $this->assertFalse($document->has('key'));
        $this->assertCount(1, $document->value);

        $document->visit(fn () => VisitAction::Remove);
        $this->assertNull($document->get()->value);
        $this->assertSame("null\n", $document->toYaml());
    }

    public function testSequenceTraversalIsLiveAndDenseAndSupportsSiblingJumps(): void
    {
        $document = Document::from(['one', 'skipped', 'removed']);
        $calls = [];
        $document->visit(function ($key, $node) use ($document, &$calls) {
            if ($node instanceof Sequence) {
                $node->push($document->createNode('tail'));

                return null;
            }

            $calls[] = [$key, $node->value];

            return match ($node->value) {
                'one' => 2,
                'removed' => VisitAction::Remove,
                default => null,
            };
        });

        $this->assertSame([[0, 'one'], [2, 'removed'], [2, 'tail']], $calls);
        $this->assertSame(['one', 'skipped', 'tail'], $document->toNative());
    }

    public function testRootReplacementIsRevisitedAndCanSkipItsChildren(): void
    {
        $document = Document::from('root');
        $calls = [];
        $document->visit(function ($key, $node) use ($document, &$calls) {
            $calls[] = $node::class;

            return $node instanceof Scalar ? $document->createNode(['child' => 1]) : VisitAction::Skip;
        });

        $this->assertSame([Scalar::class, Mapping::class], $calls);
        $this->assertSame(['child' => 1], $document->toNative());
    }

    public function testTraversalCountsNodesRatherThanPairWrappersAndBoundsPointerCycles(): void
    {
        $document = Document::from(['key' => ['leaf' => 1]]);
        $document->visit(fn () => null, 3);

        try {
            $document->visit(fn () => null, 2);
            $this->fail('Expected the nested leaf to exceed the visitor depth.');
        } catch (DepthLimitException $exception) {
            $this->assertStringContainsString('visitor depth', $exception->getMessage());
        }

        $document->value->set('self', $document->value);
        $this->expectException(DepthLimitException::class);
        $document->visit(fn () => null, 10);
    }

    public function testRejectsReplacingAnIndexedPairWithANode(): void
    {
        $document = Document::from(['key' => 1]);
        $node = $document->createNode('not a pair');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mapping entry');

        $document->visit(fn ($key, $value) => $value instanceof Pair ? $node : null);
    }

    public function testRejectsReplacingANodeWithAPair(): void
    {
        $document = Document::from('root');
        $pair = $document->createPair('key', 'value');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('node cannot be replaced');

        $document->visit(fn () => $pair);
    }

    public function testRejectsNegativeSiblingJumps(): void
    {
        $document = Document::from([1]);
        $this->expectException(InvalidArgumentException::class);

        $document->visit(fn ($key, $node) => $node instanceof Scalar ? -1 : null);
    }
}
