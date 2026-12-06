<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\OrderedMap;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Pairs;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\NullTag;
use PHPUnit\Framework\Attributes\DataProvider;
use SplObjectStorage;

use function iterator_to_array;

class CollectionTagTest extends TestCase
{
    #[DataProvider('collectionClasses')]
    public function testDefinitionsCreateTheCorrectRepresentationAndRetainResolvedNodes(string $name, string $class): void
    {
        $schema = Schema::core();
        $definition = $schema->collection($name);
        $node = $definition->newNode($schema);
        $node->comment = 'Retained metadata';
        $node->anchor = 'collection';

        $this->assertInstanceOf($class, $node);
        $this->assertSame($schema, $node->schema);
        $this->assertSame($definition, $node->definition);
        $this->assertSame($node, $definition->resolve($node, new ParseContext($schema)));
        $this->assertSame('Retained metadata', $node->comment);
        $this->assertSame('collection', $node->anchor);
    }

    /**
     * Supply the standard collection tags and their PHP node classes.
     */
    public static function collectionClasses(): array
    {
        return [
            ['!!map', Mapping::class],
            ['!!seq', Sequence::class],
            ['!!set', Set::class],
            ['!!pairs', Pairs::class],
            ['!!omap', OrderedMap::class],
        ];
    }

    public function testSetValidationPreservesNullNodesAndReportsNonNullMeaning(): void
    {
        $schema = Schema::core();
        $null = $this->scalar(null, $schema);
        $null->anchor = 'nil';
        $literal = $this->scalar('null', $schema);
        $unknown = new Scalar(null, new UnknownNullCollectionTag, $schema, '!unknown');
        $set = new Set($schema, [
            new Pair($this->scalar('valid', $schema), $null),
            new Pair($this->scalar('string', $schema), $literal),
            new Pair($this->scalar('unknown', $schema), $unknown),
        ]);
        $errors = [];

        $set->definition->validate($set, function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = [$node, $code];
        }, new KeyComparator);

        $this->assertSame([[$literal, 'TAG_RESOLVE_FAILED'], [$unknown, 'TAG_RESOLVE_FAILED']], $errors);
        $this->assertCount(3, $set);
        $this->assertSame($null, $set->get($this->scalar('valid', $schema)));
        $this->assertSame('nil', $null->anchor);
        $this->assertSame($literal, $set->get($this->scalar('string', $schema)));
    }

    public function testSetAliasValuesAreCheckedAgainstCompletedTargets(): void
    {
        $schema = Schema::core();
        $null = $this->scalar(null, $schema);
        $valid = new Alias('nil');
        $invalid = new Alias('text');
        $set = new Set($schema, [
            new Pair($this->scalar('valid', $schema), $valid),
            new Pair($this->scalar('invalid', $schema), $invalid),
        ]);
        $targets = new SplObjectStorage;
        $targets[$valid] = $null;
        $targets[$invalid] = $this->scalar('null', $schema);
        $errors = [];
        $onError = function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = $node;
        };

        $set->definition->validate($set, $onError, new KeyComparator);
        $this->assertSame([], $errors);
        $set->definition->validate($set, $onError, new KeyComparator($targets));
        $this->assertSame([$invalid], $errors);
        $this->assertSame($valid, $set->get($this->scalar('valid', $schema)));
    }

    #[DataProvider('rowTags')]
    public function testRowsAreValidatedWithoutCoercingOrFlatteningTheirNodes(string $name): void
    {
        $schema = Schema::core();
        $key = $this->scalar('a', $schema);
        $value = $this->scalar(1, $schema);
        $valid = new Mapping($schema, [new Pair($key, $value)]);
        $valid->anchor = 'row';
        $valid->tag = '!custom';
        $valid->comment = 'Row metadata';
        $valid->range = [3, 12, 14];
        $scalar = $this->scalar('a', $schema);
        $empty = new Mapping($schema);
        $multiple = new Mapping($schema, [
            new Pair($key, $value),
            new Pair($this->scalar('b', $schema), $value),
        ]);
        $definition = $schema->collection($name);
        $node = $definition->newNode($schema);
        $node->push($valid, $scalar, $empty, $multiple);
        $errors = [];

        $definition->validate($node, function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = $node;
        }, new KeyComparator);

        $this->assertSame([$scalar, $empty, $multiple], $errors);
        $this->assertSame([$valid, $scalar, $empty, $multiple], iterator_to_array($node));
        $this->assertSame('row', $valid->anchor);
        $this->assertSame('!custom', $valid->tag);
        $this->assertSame('Row metadata', $valid->comment);
        $this->assertSame([3, 12, 14], $valid->range);
        $this->assertCount(2, $multiple);
    }

    /**
     * Supply tags with the same single-entry row representation.
     */
    public static function rowTags(): array
    {
        return [['!!pairs'], ['!!omap']];
    }

    public function testOrderedMapsCheckCanonicalKeysAndAttributeAliasedDuplicatesToTheLaterRow(): void
    {
        $schema = Schema::core();
        $firstKey = new Scalar(16, $schema->scalar('!!int', 'HEX'), $schema);
        $laterKey = $this->scalar(16, $schema);
        $first = new Mapping($schema, [new Pair($firstKey, $this->scalar('a', $schema))]);
        $later = new Mapping($schema, [new Pair($laterKey, $this->scalar('b', $schema))]);
        $alias = new Alias('first');
        $ordered = new OrderedMap($schema, [$first, $later, $alias]);
        $targets = new SplObjectStorage;
        $targets[$alias] = $first;
        $errors = [];
        $onError = function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = [$node, $code];
        };

        $ordered->definition->validate($ordered, $onError, new KeyComparator);
        $this->assertSame([[$laterKey, 'DUPLICATE_KEY']], $errors);
        $errors = [];
        $ordered->definition->validate($ordered, $onError, new KeyComparator($targets));
        $this->assertSame([[$laterKey, 'DUPLICATE_KEY'], [$alias, 'DUPLICATE_KEY']], $errors);

        $pairs = new Pairs($schema, [$first, $later, $alias]);
        $errors = [];
        $pairs->definition->validate($pairs, $onError, new KeyComparator($targets));
        $this->assertSame([], $errors);
        $this->assertSame($alias, $pairs->get(2));
    }

    public function testAliasRowsMustResolveToSingleEntryMappings(): void
    {
        $schema = Schema::core();
        $alias = new Alias('empty');
        $rows = new Pairs($schema, [$alias]);
        $targets = new SplObjectStorage;
        $targets[$alias] = new Mapping($schema);
        $errors = [];

        $rows->definition->validate($rows, function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = $node;
        }, new KeyComparator($targets));

        $this->assertSame([$alias], $errors);
        $this->assertSame($alias, $rows->get(0));
    }

    /**
     * Construct scalar nodes without passing through native collection creation.
     */
    private function scalar(mixed $value, Schema $schema): Scalar
    {
        return new Scalar($value, $schema->identify($value), $schema);
    }
}

class UnknownNullCollectionTag extends NullTag
{
    /**
     * Give a null PHP payload an unrelated domain meaning.
     */
    public function name(): string
    {
        return '!unknown';
    }
}
