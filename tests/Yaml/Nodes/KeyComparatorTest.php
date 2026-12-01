<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;
use SplObjectStorage;

class KeyComparatorTest extends TestCase
{
    public function testMappingEqualityIgnoresOrderButSequenceEqualityDoesNot(): void
    {
        $schema = Schema::core();
        $first = new Pair($this->scalar('a', $schema), $this->scalar(1, $schema));
        $second = new Pair($this->scalar('b', $schema), $this->scalar(2, $schema));
        $left = new Mapping($schema, [$first, $second]);
        $right = new Mapping($schema, [$second->copy(), $first->copy()]);
        $comparator = new KeyComparator;

        $this->assertTrue($comparator->equals($left, $right));
        $this->assertFalse($comparator->equals(
            new Sequence($schema, [$first->value, $second->value]),
            new Sequence($schema, [$second->value, $first->value]),
        ));
        $this->assertFalse($comparator->equals(new Mapping($schema), new Sequence($schema)));

        $right->set($first->key, $this->scalar('1', $schema));
        $this->assertFalse($comparator->equals($left, $right));
    }

    public function testTagsAndCanonicalTimestampValuesParticipateInEquality(): void
    {
        $schema = Schema::yaml11();
        $tag = $schema->scalar('!!timestamp');
        $left = new Scalar(new DateTimeImmutable('2001-12-15T02:59:43.100000+00:00'), $tag, $schema);
        $right = new Scalar(new DateTimeImmutable('2001-12-14T21:59:43.100000-05:00'), $tag, $schema);
        $comparator = new KeyComparator;

        $this->assertTrue($comparator->equals($left, $right));
        $this->assertSame($comparator->scalarKey($left), $comparator->scalarKey($right));
        $this->assertFalse($comparator->equals($left, $this->scalar('2001-12-15T02:59:43.1Z', $schema)));

        $set = $schema->collection('!!set')->newNode($schema);
        $this->assertFalse($comparator->equals($set, new Mapping($schema)));
    }

    public function testAliasKeysUseIdentityUnlessTheCallerSuppliesCompletedTargets(): void
    {
        $schema = Schema::core();
        $first = new Alias('value');
        $second = new Alias('value');
        $target = $this->scalar('same', $schema);
        $plain = new KeyComparator;

        $this->assertTrue($plain->equals($first, $first));
        $this->assertFalse($plain->equals($first, $second));
        $this->assertFalse($plain->equals($first, $target));

        $targets = new SplObjectStorage;
        $targets[$first] = $target;
        $targets[$second] = $this->scalar('different', $schema);
        $contextual = new KeyComparator($targets);

        $this->assertTrue($contextual->equals($first, $target));
        $this->assertFalse($contextual->equals($first, $second));
        $this->assertTrue($contextual->equals(
            new Sequence($schema, [$first]),
            new Sequence($schema, [$target]),
        ));
    }

    public function testRecursiveKeysUseIdentityOnARecursiveRevisit(): void
    {
        $schema = Schema::core();
        $left = new Sequence($schema);
        $right = new Sequence($schema);
        $left->push($left);
        $right->push($right);
        $comparator = new KeyComparator;

        $this->assertTrue($comparator->equals($left, $left));
        $this->assertFalse($comparator->equals($left, $right));
        $this->assertTrue($comparator->equals(
            new Sequence($schema, [$left]),
            new Sequence($schema, [$left]),
        ));
    }

    public function testComparisonDepthCountsYamlNodesRatherThanPairWrappers(): void
    {
        $schema = Schema::core();
        $left = new Mapping($schema, [new Pair($this->scalar('key', $schema), $this->scalar(1, $schema))]);
        $right = $left->copy();

        $this->assertTrue((new KeyComparator(maxDepth: 2))->equals($left, $right));
        $this->expectException(DepthLimitException::class);

        (new KeyComparator(maxDepth: 1))->equals($left, $right);
    }

    public function testSharedSubgraphsAreNotComparedExponentially(): void
    {
        $schema = Schema::core();
        $tag = new ComparisonCountingTag;
        $left = new Scalar('value', $tag, $schema);
        $right = new Scalar('value', $tag, $schema);
        $depth = 18;

        for ($index = 0; $index < $depth; ++$index) {
            $left = new Sequence($schema, [$left, $left]);
            $right = new Sequence($schema, [$right, $right]);
        }

        $this->assertTrue((new KeyComparator)->equals($left, $right));
        $this->assertLessThanOrEqual($depth * 4, $tag->comparisons);
    }

    public function testUnorderedMappingsReuseSuccessfulValuesAfterFailedKeyCandidates(): void
    {
        $schema = Schema::core();
        $tag = new ComparisonCountingTag;
        $left = new Scalar('value', $tag, $schema);
        $right = new Scalar('value', $tag, $schema);

        for ($index = 0; $index < 12; ++$index) {
            $left = new Sequence($schema, [$left, $left]);
            $right = new Sequence($schema, [$right, $right]);
        }

        $first = new Mapping($schema, [
            new Pair($this->scalar('a', $schema), $left),
            new Pair($this->scalar('b', $schema), $left),
        ]);
        $second = new Mapping($schema, [
            new Pair($this->scalar('b', $schema), $right),
            new Pair($this->scalar('a', $schema), $right),
        ]);

        $this->assertTrue((new KeyComparator)->equals($first, $second));
        $this->assertLessThanOrEqual(12 * 4, $tag->comparisons);
    }

    public function testACompletedComparisonDoesNotBypassTheLimitAtADeeperOccurrence(): void
    {
        $schema = Schema::core();
        $left = new Sequence($schema, [$this->scalar('value', $schema)]);
        $right = $left->copy();
        $first = new Sequence($schema, [$left, new Sequence($schema, [$left])]);
        $second = new Sequence($schema, [$right, new Sequence($schema, [$right])]);

        $this->expectException(DepthLimitException::class);

        (new KeyComparator(maxDepth: 3))->equals($first, $second);
    }

    public function testComparisonResultsDoNotSurviveEditsBetweenCalls(): void
    {
        $schema = Schema::core();
        $left = new Sequence($schema, [$this->scalar('value', $schema)]);
        $right = $left->copy();
        $comparator = new KeyComparator;

        $this->assertTrue($comparator->equals($left, $right));
        $right->set(0, 'changed');
        $this->assertFalse($comparator->equals($left, $right));
        $right->set(0, 'value');
        $this->assertTrue($comparator->equals($left, $right));
    }

    public function testAliasExpansionHasItsOwnComparisonDepthBound(): void
    {
        $schema = Schema::core();
        $left = $this->scalar('value', $schema);
        $right = $this->scalar('value', $schema);
        $aliases = new SplObjectStorage;

        for ($index = 0; $index < 600; ++$index) {
            $leftAlias = new Alias('left' . $index);
            $rightAlias = new Alias('right' . $index);
            $aliases[$leftAlias] = $left;
            $aliases[$rightAlias] = $right;
            $left = new Sequence($schema, [$leftAlias]);
            $right = new Sequence($schema, [$rightAlias]);
        }

        $this->assertTrue((new KeyComparator($aliases, maxDepth: 601))->equals($left, $right));
        $this->expectException(DepthLimitException::class);

        (new KeyComparator($aliases))->equals($left, $right);
    }

    /**
     * Build low-level scalar nodes using a shared schema's native definitions.
     */
    private function scalar(mixed $value, Schema $schema): Scalar
    {
        return new Scalar($value, $schema->identify($value), $schema);
    }
}

class ComparisonCountingTag extends StringTag
{
    public int $comparisons = 0;

    /**
     * Count canonical comparisons without depending on wall-clock timings.
     */
    public function canonicalKey(mixed $value): string
    {
        ++$this->comparisons;

        return parent::canonicalKey($value);
    }
}
