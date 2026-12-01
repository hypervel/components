<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Aliases;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\OrderedMap;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Schema;

class AliasesTest extends TestCase
{
    public function testBindingsFollowDocumentOrderAndDoNotRebindRepeatedNodes(): void
    {
        $schema = Schema::core();
        $first = $this->scalar('first', $schema);
        $second = $this->scalar('second', $schema);
        $first->anchor = $second->anchor = 'value';
        $before = new Alias('value');
        $after = new Alias('value');
        $root = new Sequence($schema, [$first, $before, $second, $first, $after]);
        $aliases = new Aliases($root);

        $this->assertSame($first, $aliases->targets[$before]);
        $this->assertSame($second, $aliases->targets[$after]);

        $first->anchor = 'changed';
        $root->splice(0, 1);
        $root->splice(1, 0, $second);
        $errors = [];
        $rebuilt = new Aliases($root, onError: function (Node $node) use (&$errors): void {
            $errors[] = $node;
        });
        $this->assertSame([$before], $errors);
        $this->assertNull($rebuilt->targets[$before]);
        $this->assertSame($second, $rebuilt->targets[$after]);
        $this->assertSame($first, $aliases->targets[$before]);
    }

    public function testSharedAliasesRequireTheSameTargetAtEveryReachedOccurrence(): void
    {
        $schema = Schema::core();
        $first = $this->scalar('first', $schema);
        $second = $this->scalar('second', $schema);
        $first->anchor = $second->anchor = 'value';
        $alias = new Alias('value');
        $errors = [];
        $root = new Sequence($schema, [$first, $alias, $alias, $second, $alias]);
        $resolved = new Aliases($root, onError: function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = [$node, $message, $code];
        });

        $this->assertSame($first, $resolved->targets[$alias]);
        $this->assertCount(1, $errors);
        $this->assertSame($alias, $errors[0][0]);
        $this->assertStringContainsString('distinct Alias nodes', $errors[0][1]);
        $this->assertSame('BAD_ALIAS', $errors[0][2]);
    }

    public function testUndefinedThenDefinedReuseIsStillAConflictingBinding(): void
    {
        $schema = Schema::core();
        $target = $this->scalar('target', $schema);
        $target->anchor = 'value';
        $alias = new Alias('value');
        $errors = [];
        $resolved = new Aliases(new Sequence($schema, [$alias, $target, $alias]), onError: function (Node $node, string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertNull($resolved->targets[$alias]);
        $this->assertCount(2, $errors);
        $this->assertStringContainsString('no preceding anchor', $errors[0]);
        $this->assertStringContainsString('conflicting targets', $errors[1]);
    }

    public function testCollectionAnchorsAreAvailableBeforeTheirChildren(): void
    {
        $schema = Schema::core();
        $root = new Sequence($schema);
        $root->anchor = 'root';
        $map = new Mapping($schema);
        $alias = new Alias('root');
        $map->set($alias, 'ancestor')->set(new Sequence($schema), 'empty');
        $root->push($map, $map);
        $resolved = new Aliases($root);
        $resolved->validate();

        $this->assertSame($root, $resolved->targets[$alias]);
        $this->assertCount(2, $map);
    }

    public function testAllTargetsAreKnownBeforeComparingAnAncestorKey(): void
    {
        $schema = Schema::core();
        $root = new Sequence($schema);
        $root->anchor = 'root';
        $mapping = new Mapping($schema);
        $late = $this->scalar('late', $schema);
        $late->anchor = 'value';
        $laterAlias = new Alias('value');
        $root->push($mapping, $late, $laterAlias);
        $candidate = new Sequence($schema, [$mapping, $late, $this->scalar('late', $schema)]);
        $mapping->set(new Alias('root'), 'first')->set($candidate, 'second');
        $errors = [];
        $resolved = new Aliases($root, onError: function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = [$node, $code];
        });
        $resolved->validate();

        $this->assertSame($late, $resolved->targets[$laterAlias]);
        $this->assertSame([[$candidate, 'DUPLICATE_KEY']], $errors);
    }

    public function testResolvedCollectionTagsUseTheSameCompletedTable(): void
    {
        $schema = Schema::core();
        $null = $this->scalar(null, $schema);
        $null->anchor = 'nil';
        $row = new Mapping($schema, [new Pair($this->scalar('key', $schema), $null)]);
        $row->anchor = 'row';
        $set = new Set($schema, [new Pair($this->scalar('member', $schema), new Alias('nil'))]);
        $duplicateRow = new Alias('row');
        $ordered = new OrderedMap($schema, [$row, $duplicateRow]);
        $errors = [];
        $resolved = new Aliases(new Sequence($schema, [$null, $set, $ordered]), onError: function (Node $node, string $message, string $code) use (&$errors): void {
            $errors[] = [$node, $code];
        });
        $resolved->validate();

        $this->assertSame([[$duplicateRow, 'DUPLICATE_KEY']], $errors);
    }

    public function testDirectCyclesStopAtRepeatedIdentityAndDepthFailuresRemainDistinct(): void
    {
        $root = new Sequence(Schema::core());
        $root->push($root);
        $this->assertCount(0, (new Aliases($root, maxDepth: 2))->targets);
        $this->expectException(DepthLimitException::class);

        new Aliases($root, maxDepth: 1);
    }

    public function testCountsOnlyRepeatedTargetsWithoutExpandingTheirChildrenAgain(): void
    {
        $schema = Schema::core();
        $value = $this->scalar('value', $schema);
        $value->anchor = 'value';
        $alias = new Alias('value');
        $shared = new Sequence($schema, [$alias, $alias]);
        $root = new Sequence($schema, [$value, $shared, $shared, new Alias('value')]);
        $resolved = new Aliases($root);

        $this->assertCount(2, $resolved->referenceCounts);
        $this->assertSame(4, $resolved->referenceCounts[$value]);
        $this->assertSame(2, $resolved->referenceCounts[$shared]);
        $this->assertFalse(isset($resolved->referenceCounts[$root]));

        $root->splice(1, 3);
        $rebuilt = new Aliases($root);
        $this->assertCount(0, $rebuilt->referenceCounts);
        $this->assertSame(4, $resolved->referenceCounts[$value]);
    }

    /**
     * Create a native scalar using one shared schema.
     */
    private function scalar(mixed $value, Schema $schema): Scalar
    {
        return new Scalar($value, $schema->identify($value), $schema);
    }
}
