<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Anchors;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class AnchorsTest extends TestCase
{
    public function testGeneratedNamesReserveTheEntireGraphAndCountDistinctNodesAcrossRoots(): void
    {
        $schema = Schema::core();
        $explicit = new Scalar('explicit', $schema->string(), $schema);
        $explicit->anchor = 'a1';
        $nested = new Sequence($schema, [$explicit]);
        $root = new Sequence($schema, [$nested, $nested]);
        $target = new Scalar('target', $schema->string(), $schema);
        $anchors = new Anchors([$root, $nested, $target]);

        $this->assertSame('a1', $anchors->nameFor($explicit));
        $this->assertSame('a2', $anchors->nameFor($target));
        $this->assertSame('a2', $target->anchor);
        $this->assertSame('a2', $anchors->nameFor($target));
        $this->assertSame('a3', $anchors->next());
    }

    public function testExplicitShadowingIsOnlyRejectedWhenReusingItForAnAutomaticReference(): void
    {
        $schema = Schema::core();
        $first = new Scalar('first', $schema->string(), $schema);
        $second = new Scalar('second', $schema->string(), $schema);
        $first->anchor = $second->anchor = 'shared';
        $anchors = new Anchors([new Sequence($schema, [$first, $second])]);

        $this->assertSame('a1', $anchors->next());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Anchor "shared" belongs to more than one node.');

        $anchors->nameFor($first);
    }

    public function testDirectCyclesAreBoundedWithoutRepeatedExpansion(): void
    {
        $schema = Schema::core();
        $root = new Sequence($schema);
        $root->anchor = 'a1';
        $root->push($root);

        $this->assertSame('a2', (new Anchors([$root], maxDepth: 2))->next());
        $this->expectException(DepthLimitException::class);

        new Anchors([$root], maxDepth: 1);
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRejected(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        Anchors::validateName($name);
    }

    /**
     * Supply token delimiters, forbidden raw characters and malformed UTF-8.
     */
    public static function invalidNames(): array
    {
        return [[''], ['a b'], ["a\tb"], ["a\nb"], ['a,b'], ['a[b'], ['a}b'], ["\0"], ["\u{0080}"], ["a\u{feff}b"], ["\u{ffff}"], ["\xff"]];
    }

    public function testNamesAcceptYamlPunctuationAndNonAsciiNonBreakCharacters(): void
    {
        $name = 'name:#&*!?' . "\u{0085}\u{2028}\u{2029}\u{1f600}";

        $this->assertSame($name . '1', (new Anchors)->next($name));
    }
}
