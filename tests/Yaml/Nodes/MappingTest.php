<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\MappingTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use OutOfBoundsException;
use OverflowException;

use function array_keys;
use function array_map;
use function iterator_to_array;
use function strtolower;

class MappingTest extends TestCase
{
    public function testSingleKeyAccessPreservesYamlTypesAndLiteralDots(): void
    {
        $map = new Mapping(Schema::core());
        $this->assertSame($map, $map->set(1, 'integer')->set('1', 'string')->set('a.b', null));
        $this->assertSame('integer', $map->get(1)->value);
        $this->assertSame('string', $map->get('1')->value);
        $this->assertTrue($map->has('a.b'));
        $this->assertNull($map->get('a.b')->value);
        $this->assertNull($map->get('a'));
        $this->assertCount(3, $map);
        $this->assertSame([1, '1', 'a.b'], array_map(fn (Pair $pair) => $pair->key->value, iterator_to_array($map)));
    }

    public function testNativeLookupsAndEditsHonorTagCreationAndValidation(): void
    {
        $map = new Mapping(Schema::custom([new MappingTag, new LookupStringTag, new IntegerTag]));
        $map->set('NAME', 1);

        $this->assertSame('name', $map->getPair('NAME')->key->value);
        $this->assertSame(1, $map->get('NAME')->value);
        $this->assertTrue($map->has('NAME'));
        $map->replaceKey('NAME', 'RENAMED');
        $this->assertSame(1, $map->get('RENAMED')->value);
        $map->forget('RENAMED');
        $this->assertCount(0, $map);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Empty lookup keys are not allowed.');
        $map->has('');
    }

    public function testReplacingASharedScalarValueDoesNotMutateTheIndexedKey(): void
    {
        $schema = Schema::core();
        $shared = Scalar::fromResolved('shared', $schema->string(), $schema, 'shared', 'tag:yaml.org,2002:str');
        $shared->comment = 'Keep this';
        $shared->anchor = 'original';
        $shared->style = ScalarStyle::SingleQuoted;
        $shared->range = [0, 6, 7];
        $map = new Mapping($schema, [new Pair($shared, $shared)]);
        $map->set('shared', 'replacement');

        $this->assertSame($shared, $map->getPair('shared')->key);
        $replacement = $map->get('shared');
        $this->assertNotSame($shared, $replacement);
        $this->assertSame('shared', $shared->value);
        $this->assertSame('shared', $shared->source);
        $this->assertSame('replacement', $replacement->value);
        $this->assertSame('Keep this', $replacement->comment);
        $this->assertSame('original', $replacement->anchor);
        $this->assertSame(ScalarStyle::SingleQuoted, $replacement->style);
        $this->assertSame([0, 6, 7], $replacement->range);
        $this->assertSame('tag:yaml.org,2002:str', $replacement->tag);
        $this->assertNull($replacement->source);

        $map->set('shared', 12);
        $this->assertSame('tag:yaml.org,2002:int', $map->get('shared')->definition->name());
        $this->assertNull($map->get('shared')->tag);
        $this->assertNull($map->get('shared')->style);
        $this->assertSame('shared', $shared->value);
    }

    public function testInferredReplacementDropsExplicitOnlyTagsAndIncompatibleNumericFormats(): void
    {
        $schema = Schema::core();
        $map = new Mapping($schema);
        $binary = (new CreateContext($schema))->create('bytes', '!!binary');
        $hexadecimal = new Scalar(16, $schema->scalar('!!int', 'HEX'), $schema);
        $map->set('binary', $binary)->set('hex', $hexadecimal);
        $map->set('binary', 'text')->set('hex', 32);

        $this->assertSame($schema->string(), $map->get('binary')->definition);
        $this->assertNull($map->get('binary')->tag);
        $this->assertSame('HEX', $map->get('hex')->definition->format());

        $map->set('hex', -1);
        $this->assertNull($map->get('hex')->definition->format());
        $this->assertSame(16, $hexadecimal->value);
    }

    public function testRetainedKeysDoNotLeaveAliasesPointingAtDiscardedLookupCandidates(): void
    {
        $key = (object) ['name' => 'key'];
        $map = new Mapping(Schema::core());
        $map->set($key, 'old');
        $original = $map->pairs()->current()->key;
        $map->set($key, $key);

        $this->assertSame($original, $map->pairs()->current()->key);
        $this->assertInstanceOf(Mapping::class, $map->get($key));
        $this->assertSame('key', $map->get($key)->get('name')->value);
        $this->assertNull($original->anchor);
    }

    public function testNativeKeysAndValuesAreIndependentWithoutDocumentOwnership(): void
    {
        $key = (object) ['name' => 'key'];
        $map = new Mapping(Schema::core());
        $map->set($key, $key);
        $pair = $map->pairs()->current();

        $this->assertInstanceOf(Mapping::class, $pair->value);
        $this->assertNotSame($pair->key, $pair->value);
        $this->assertNull($pair->key->anchor);
        $this->assertNull($pair->value->anchor);
        $this->assertSame('key', $pair->value->get('name')->value);
    }

    public function testNestedNativeEditsDoNotRedirectAnOuterAlias(): void
    {
        $document = Yaml::parseDocument("original: &a1 old\nnested: {}\nlater: *a1\n");
        $shared = (object) ['name' => 'new'];
        $mapping = $document->value->get('nested');
        $mapping->set('items', [$shared, $shared]);

        $this->assertSame('old', $document->toNative()['later']);
        $this->assertSame('old', Yaml::parse($document->toYaml())['later']);
        $this->assertNotSame($mapping->get('items')->get(0), $mapping->get('items')->get(1));

        $mapping->replaceKey('items', [$shared, $shared]);
        $this->assertTrue($mapping->has([$shared, $shared]));
        $this->assertSame('old', Yaml::parse($document->toYaml())['later']);
        $mapping->forget([$shared, $shared]);
        $this->assertCount(0, $mapping);
    }

    public function testRecursiveNativeEditsFailWithoutChangingTheMapping(): void
    {
        $mapping = new Mapping(Schema::core());
        $mapping->set('value', 'original');
        $recursive = (object) [];
        $recursive->self = $recursive;

        try {
            $mapping->set('value', $recursive);
            $this->fail('Expected recursive native wrapping to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Document::createNode()', $exception->getMessage());
        }

        $this->assertSame('original', $mapping->get('value')->value);
    }

    public function testKeyReplacementPreservesOrderAndValueWhileRejectingDuplicates(): void
    {
        $map = new Mapping(Schema::core());
        $map->set('first', 1)->set('second', 2);
        $value = $map->get('first');
        $map->replaceKey('first', 'renamed');

        $this->assertFalse($map->has('first'));
        $this->assertSame($value, $map->get('renamed'));
        $this->assertSame(['renamed', 'second'], array_map(fn (Pair $pair) => $pair->key->value, iterator_to_array($map)));

        try {
            $map->replaceKey('renamed', 'second');
            $this->fail('Expected a duplicate replacement key to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Mapping keys must be unique.', $exception->getMessage());
        }

        $this->assertSame($value, $map->get('renamed'));
        $this->expectException(OutOfBoundsException::class);
        $map->replaceKey('missing', 'new');
    }

    public function testCompletePairReplacementAndRemovalKeepTheIndexConsistent(): void
    {
        $schema = Schema::core();
        $map = new Mapping($schema);
        $map->set('first', 1)->set('second', 2)->set('third', 3);
        $replacement = new Pair(new Scalar('second', $schema->string(), $schema), new Scalar('changed', $schema->string(), $schema));
        $map->setPair($replacement)->forget('first')->forget('missing')->set('fourth', 4);

        $this->assertSame($replacement, $map->getPair('second'));
        $this->assertFalse($map->has('first'));
        $this->assertSame([0, 1, 2], array_keys(iterator_to_array($map)));
        $this->assertSame(['second', 'third', 'fourth'], array_map(fn (Pair $pair) => $pair->key->value, iterator_to_array($map)));
    }

    public function testAliasKeysUseNodeIdentityAndNotTheAnchorName(): void
    {
        $key = new Alias('name');
        $map = new Mapping(Schema::core());
        $map->set($key, 'value');

        $this->assertSame('value', $map->get($key)->value);
        $this->assertFalse($map->has(new Alias('name')));
        $key->name = 'changed';
        $this->assertSame('value', $map->get($key)->value);
    }

    public function testCopiesRebuildIndexesAndRetainSharedAndRecursiveNodeIdentity(): void
    {
        $schema = Schema::core();
        $key = new Scalar('shared', $schema->string(), $schema);
        $map = new Mapping($schema, [new Pair($key, $key)]);
        $map->set('self', $map);
        $copy = $map->copy();

        $this->assertNotSame($key, $copy->getPair('shared')->key);
        $this->assertSame($copy->getPair('shared')->key, $copy->get('shared'));
        $this->assertSame($copy, $copy->get('self'));
        $copy->replaceKey('shared', 'renamed')->forget('self');
        $this->assertFalse($copy->has('shared'));
        $this->assertSame('shared', $copy->get('renamed')->value);
        $this->assertSame($key, $map->get('shared'));
        $this->assertSame($map, $map->get('self'));
    }

    public function testDeepKeysUseTheExplicitLimitThroughConstructionCopyAndEdits(): void
    {
        $schema = Schema::core();
        $first = new Scalar('first', $schema->string(), $schema);
        $second = new Scalar('second', $schema->string(), $schema);
        $native = 'first';

        for ($depth = 0; $depth < 513; ++$depth) {
            $first = new Sequence($schema, [$first]);
            $second = new Sequence($schema, [$second]);
            $native = [$native];
        }

        $value = new Scalar('value', $schema->string(), $schema);
        $map = new Mapping($schema, [new Pair($first, $value), new Pair($second, $value)], maxDepth: 600);
        $copy = $map->copy(600);
        $this->assertNotSame($first, $copy->getPair($native, 600)->key);
        $this->assertSame('value', $copy->get($native, 600)->value);
        $this->assertTrue($copy->has($native, 600));
        $copy->set($native, 'updated', 600);
        $replacement = new Pair($second->copy(600), $value);
        $copy->setPair($replacement, 600);
        $this->assertSame($replacement, $copy->getPair($second, 600));
        $copy->replaceKey($native, 'renamed', 600)->forget($second, 600);
        $this->assertSame('updated', $copy->get('renamed')->value);
        $this->assertCount(1, $copy);

        $set = new Set($schema);
        $set->add($native, 600)->add($second, 600);
        $this->assertCount(2, $set);
        $this->assertNull($set->get($native, 600)->value);

        $this->expectException(OverflowException::class);
        $map->get($first->copy(600));
    }

    public function testFailedParsedKeyComparisonDoesNotPublishAnEntry(): void
    {
        $schema = Schema::core();
        $first = new Sequence($schema, [new Scalar('first', $schema->string(), $schema)]);
        $second = new Sequence($schema, [new Scalar('second', $schema->string(), $schema)]);
        $value = new Scalar(null, $schema->scalar('!!null'), $schema);
        $map = new Mapping($schema, [new Pair($first, $value)]);

        try {
            $map->appendParsedPair(new Pair($second, $value), new KeyComparator(maxDepth: 1));
            $this->fail('Expected the key comparison depth limit to fail.');
        } catch (OverflowException $exception) {
            $this->assertStringContainsString('depth', $exception->getMessage());
        }

        $this->assertCount(1, $map);
        $this->assertFalse($map->has($second));
        $map->set('tail', 1)->forget('tail')->set('new', 2);
        $this->assertCount(2, $map);
        $this->assertSame(2, $map->get('new')->value);
    }
}

class LookupStringTag extends StringTag
{
    /**
     * Normalize native keys through the same hook used for insertion.
     */
    public function create(mixed $value, CreateContext $context): Scalar
    {
        return parent::create(strtolower($value), $context);
    }

    /**
     * Reject an unsupported domain key before it reaches the index.
     */
    public function validate(mixed $value): void
    {
        parent::validate($value);

        if ($value === '') {
            throw new InvalidArgumentException('Empty lookup keys are not allowed.');
        }
    }
}
