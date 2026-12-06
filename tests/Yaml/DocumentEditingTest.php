<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function iterator_to_array;

class DocumentEditingTest extends TestCase
{
    public function testReadsPreserveLiteralKeysTypesAndNullValues(): void
    {
        $document = Yaml::parseDocument("root:\n  'a.b': null\n  '*': wildcard\n  '0': string\n  0: integer\n  list: [one, null, three]\n");

        $this->assertSame($document->value, $document->get());
        $this->assertTrue($document->has());
        $this->assertTrue($document->has(['root', 'a.b']));
        $this->assertNull($document->get(['root', 'a.b'])->value);
        $this->assertNull($document->get('root.a.b'));
        $this->assertFalse($document->has('missing.child'));
        $this->assertSame('wildcard', $document->get('root.*')->value);
        $this->assertSame('string', $document->get('root.0')->value);
        $this->assertSame('integer', $document->get(['root', 0])->value);
        $this->assertSame('three', $document->get('root.list.-1')->value);
        $this->assertNull($document->get(['root', 'list', 1])->value);
        $this->assertSame('0', $document->getPair('root.0')->key->value);
        $this->assertSame($document->get('root.list'), $document->getPair('root.list')->value);
        $this->assertNull($document->getPair('root.list.0'));
        $this->assertNull($document->getPair('missing.child'));
        $this->assertNull($document->getPair([]));
    }

    public function testSetBuildsMissingContainersFromPathSegments(): void
    {
        $document = Document::from((object) []);
        $this->assertSame($document, $document->set('jobs.build.steps.0.run', 'echo ready'));
        $this->assertInstanceOf(Sequence::class, $document->get('jobs.build.steps'));
        $this->assertSame('echo ready', $document->get('jobs.build.steps.0.run')->value);

        $document->set(['literal', '0', 'a.b'], 'literal value');
        $this->assertInstanceOf(Mapping::class, $document->get('literal'));
        $this->assertSame('literal value', $document->get(['literal', '0', 'a.b'])->value);
        $document->set(['integer', 0, 'value'], 42);
        $this->assertInstanceOf(Sequence::class, $document->get('integer'));
        $this->assertSame(42, $document->get('integer.0.value')->value);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testSetPreservesExistingPairsAndScalarPresentation(): void
    {
        $document = Yaml::parseDocument("value: &original 'old' # retained\ncopy: *original\n");
        $pair = $document->getPair('value');
        $original = $pair->value;
        $document->set('value', 'new');

        $this->assertSame($pair, $document->getPair('value'));
        $this->assertNotSame($original, $pair->value);
        $this->assertSame('old', $original->value);
        $this->assertSame('new', $pair->value->value);
        $this->assertSame('original', $pair->value->anchor);
        $this->assertSame(ScalarStyle::SingleQuoted, $pair->value->style);
        $this->assertSame($original->comment, $pair->value->comment);
        $this->assertSame(['value' => 'new', 'copy' => 'new'], $document->toNative());

        $explicit = $document->createNode(42);
        $document->set('value', $explicit);
        $this->assertSame($explicit, $document->get('value'));
        $this->assertNull($explicit->anchor);
    }

    public function testSequenceReplacementAppendAndRemovalKeepDenseIndexes(): void
    {
        $document = Document::from(['items' => ['first', 'middle', 'last']]);
        $document->set('items.-1', 'changed')->set(['items', 3], 'tail');
        $this->assertSame($document, $document->forget('items.1')->forget('missing.child')->forget('items.99'));

        $this->assertSame(['items' => ['first', 'changed', 'tail']], $document->toNative());
        $this->assertSame([0, 1, 2], array_keys(iterator_to_array($document->get('items'))));
        $document->forget('items');
        $this->assertFalse($document->has('items'));
    }

    public function testRootReplacementAndRemovalWorkWithScalarDocuments(): void
    {
        $document = Document::from('original');
        $document->set([], ['key' => 'value']);
        $this->assertSame('value', $document->get('key')->value);
        $document->set([], 'scalar');
        $this->assertSame('scalar', $document->get()->value);
        $this->assertSame($document, $document->forget([]));
        $this->assertTrue($document->has());
        $this->assertNull($document->get()->value);
        $this->assertSame("null\n", $document->toYaml());
    }

    #[DataProvider('failedEdits')]
    public function testFailedEditsDoNotInstallPartialBranches(string $source, string|array $path, string $exceptionClass): void
    {
        $document = Yaml::parseDocument($source);
        $before = $document->toYaml();

        try {
            $document->set($path, 'new');
            $this->fail('Expected the unsupported edit to fail.');
        } catch (InvalidArgumentException|OutOfBoundsException $exception) {
            $this->assertInstanceOf($exceptionClass, $exception);
        }

        $this->assertSame($before, $document->toYaml());
    }

    /**
     * Cover incompatible existing nodes and invalid indexes in new and existing sequences.
     */
    public static function failedEdits(): array
    {
        return [
            ['{}', 'new.steps.1.run', OutOfBoundsException::class],
            ['{}', 'new.steps.-1.run', OutOfBoundsException::class],
            ['{items: [one]}', 'items.2', OutOfBoundsException::class],
            ['{items: [one]}', ['items', '0'], InvalidArgumentException::class],
            ['{items: [one]}', 'items.00', InvalidArgumentException::class],
            ['{items: [one]}', 'items.+0', InvalidArgumentException::class],
            ['{items: [one]}', 'items.-0', InvalidArgumentException::class],
            ['{items: [one]}', 'items.99999999999999999999999', InvalidArgumentException::class],
            ['{value: null}', 'value.child', InvalidArgumentException::class],
            ['{value: text}', 'value.child', InvalidArgumentException::class],
            ["target: &target {}\ncopy: *target", 'copy.child', InvalidArgumentException::class],
        ];
    }

    public function testPathsDoNotFollowAliasesButCanReplaceThem(): void
    {
        $document = Yaml::parseDocument("target: &target {key: original}\ncopy: *target\n");
        $this->assertInstanceOf(Alias::class, $document->get('copy'));

        foreach (['get', 'has', 'getPair', 'forget'] as $method) {
            try {
                $document->{$method}('copy.key');
                $this->fail('Expected alias traversal to fail.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('scalar or alias', $exception->getMessage());
            }
        }

        $document->set('copy', 'replacement');
        $this->assertSame('replacement', $document->get('copy')->value);
        $this->assertSame('original', $document->get('target.key')->value);
    }

    #[DataProvider('invalidPairPaths')]
    public function testPairLookupUsesTheSameFinalStepRulesAsNodeLookup(string|array $path): void
    {
        $document = Document::from(['scalar' => 'value', 'sequence' => ['item']]);
        $this->expectException(InvalidArgumentException::class);

        $document->getPair($path);
    }

    /**
     * Reject scalar traversal and non-integer sequence paths even when requesting pairs.
     */
    public static function invalidPairPaths(): array
    {
        return [['scalar.child'], [['sequence', '0']], ['sequence.00']];
    }

    #[DataProvider('depthParents')]
    public function testNativeConstructionCountsExistingAndMissingPathParents(string $source): void
    {
        $document = Yaml::parseDocument($source);
        $before = $document->toYaml();

        try {
            $document->set('parent.value', ['leaf'], maxDepth: 3);
            $this->fail('Expected the native leaf to exceed the destination depth.');
        } catch (DepthLimitException $exception) {
            $this->assertStringContainsString('construction depth', $exception->getMessage());
        }

        $this->assertSame($before, $document->toYaml());
        $document->set('parent.value', ['leaf'], maxDepth: 4);
        $this->assertSame('leaf', $document->get('parent.value.0', maxDepth: 4)->value);
        $this->expectException(DepthLimitException::class);
        $document->get('parent.value.0', maxDepth: 3);
    }

    /**
     * Exercise construction beneath both parsed parents and missing branches.
     */
    public static function depthParents(): array
    {
        return [['{}'], ['{parent: {value: old}}']];
    }

    public function testNestedNativeSharingReservesNamesAgainstTheCompleteDocument(): void
    {
        $document = Yaml::parseDocument("original: &a1 old\nnested: {}\nlater: *a1\n");
        $shared = (object) ['name' => 'new'];
        $document->set('nested.items', [$shared, $shared], maxDepth: 5);

        $this->assertSame('a2', $document->get('nested.items.0')->anchor);
        $this->assertSame('a2', $document->get('nested.items.1')->name);
        $this->assertSame('old', $document->toNative()['later']);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));

        $recursive = (object) [];
        $recursive->self = $recursive;
        $document->set('nested.recursive', $recursive);
        $node = $document->get('nested.recursive');
        $this->assertSame($node->anchor, $node->get('self')->name);
        $this->assertSame([], Yaml::parseDocument($document->toYaml())->errors);
    }

    public function testNativeReplacementKeepsTheAnchorForExistingAndNewAliases(): void
    {
        $document = Yaml::parseDocument("target: &keep {}\nlater: *keep\n");
        $recursive = (object) [];
        $recursive->self = $recursive;
        $document->set('target', $recursive);
        $target = $document->get('target');
        $this->assertSame($target, $target->get('self')->resolve($document));
        $this->assertSame($target, $document->get('later')->resolve($document));
        $this->assertSame([], Yaml::parseDocument($document->toYaml())->errors);

        $document->set('another', $target);
        try {
            $document->set('target', $recursive);
            $this->fail('The retained anchor already belongs to another node.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('more than one node', $exception->getMessage());
        }
        $this->assertSame($target, $document->get('target'));

        $sequence = Yaml::parseDocument('[&keep {}, *keep]');
        $sequence->set([-2], $recursive);
        $replacement = $sequence->get([0]);
        $this->assertSame($replacement, $replacement->get('self')->resolve($sequence));
        $this->assertSame($replacement, $sequence->get([1])->resolve($sequence));
    }

    public function testGeneratedAnchorsLeaveDanglingAliasesForExplicitRepair(): void
    {
        $document = Yaml::parseDocument("target: {inner: &a1 old}\nlater: *a1\n");
        $shared = (object) ['name' => 'new'];
        $document->set('target', [$shared, $shared]);

        $this->assertNotSame($document->get('later')->name, $document->get('target.1')->name);
        try {
            $document->toYaml();
            $this->fail('The old alias no longer has a target.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('Alias "a1" has no preceding anchor', $exception->getMessage());
        }

        $document->createAlias($document->get('target'), 'a1');
        $this->assertSame($document->get('target'), $document->get('later')->resolve($document));
        $this->assertSame($document->get('target.0'), $document->get('target.1')->resolve($document));
    }

    public function testRootReplacementReservesAnchorsOnlyAgainstItsNewContents(): void
    {
        $document = Document::from([[[['deep']]]]);
        $shared = (object) [];
        $document->set([], [$shared, $shared], maxDepth: 2);
        $this->assertSame($document->get('0'), $document->get('1')->resolve($document));
    }

    public function testNativeSharingReservesAnAnchorOnTheNewKey(): void
    {
        $tag = new class extends StringTag {
            /**
             * Anchor the named key for later references.
             */
            public function create(mixed $value, CreateContext $context): Scalar
            {
                $node = parent::create($value, $context);

                if ($value === 'items') {
                    $node->anchor = 'a1';
                }

                return $node;
            }
        };
        $schema = Schema::core()->withTags(fn ($tags) => [$tag, ...$tags]);
        $document = Document::from((object) [], new CreateOptions(schema: $schema));
        $shared = (object) ['name' => 'shared'];
        $document->set('items', [$shared, $shared]);
        $document->set('keyCopy', new Alias('a1'));

        $this->assertSame('a1', $document->getPair('items')->key->anchor);
        $this->assertSame('a2', $document->get('items.0')->anchor);
        $this->assertSame('a2', $document->get('items.1')->name);
        $this->assertSame('items', $document->toNative()['keyCopy']);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }
}
