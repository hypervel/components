<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Error;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\CopyContext;
use Hypervel\Yaml\Nodes\Node;
use InvalidArgumentException;

use function array_keys;
use function get_object_vars;
use function is_array;
use function iterator_to_array;

class NodeTest extends TestCase
{
    public function testCopiesOwnedNodesAndMetadataWhilePreservingSharedIdentity(): void
    {
        $value = (object) ['name' => 'application value'];
        $shared = new CopyableYamlNode(value: $value);
        $original = new CopyableYamlNode([$shared, $shared]);
        $shared->comment = 'original';
        $shared->commentBefore = 'before';
        $shared->spaceBefore = true;
        $shared->range = [1, 4, 6];
        $copy = $original->copy();

        $this->assertNotSame($original, $copy);
        $this->assertNotSame($shared, $copy->children[0]);
        $this->assertSame($copy->children[0], $copy->children[1]);
        $this->assertSame($value, $copy->children[0]->value);
        $this->assertSame('before', $copy->children[0]->commentBefore);
        $this->assertTrue($copy->children[0]->spaceBefore);
        $this->assertSame([1, 4, 6], $copy->children[0]->range);

        $copy->children[0]->comment = 'changed';
        $copy->children[0]->range[0] = 2;
        $copy->children[] = new CopyableYamlNode;

        $this->assertSame('original', $shared->comment);
        $this->assertSame([1, 4, 6], $shared->range);
        $this->assertCount(2, $original->children);
    }

    public function testPreservesNodeCyclesWithoutRecursivelyCopyingThem(): void
    {
        $original = new CopyableYamlNode;
        $original->children[] = $original;
        $copy = $original->copy(maxDepth: 2);

        $this->assertNotSame($original, $copy);
        $this->assertSame($copy, $copy->children[0]);
        $this->assertSame($original, $original->children[0]);
    }

    public function testDepthFailureDoesNotContaminateTheNextCopy(): void
    {
        $original = new CopyableYamlNode([new CopyableYamlNode([new CopyableYamlNode])]);

        try {
            $original->copy(maxDepth: 2);
            $this->fail('The depth limit was not enforced.');
        } catch (DepthLimitException $exception) {
            $this->assertSame('The maximum YAML node depth was exceeded.', $exception->getMessage());
        }

        $copy = $original->copy(maxDepth: 3);
        $this->assertNotSame($original->children[0]->children[0], $copy->children[0]->children[0]);
    }

    public function testRejectsNonpositiveDepthLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CopyableYamlNode)->copy(maxDepth: 0);
    }

    public function testRejectsDirectNativeCloning(): void
    {
        $original = new CopyableYamlNode;
        $this->expectException(Error::class);

        clone $original;
    }

    public function testCopiesEveryRetainedSyntaxTokenWithoutChangingItsSource(): void
    {
        $source = "%YAML 1.2\n--- # start\nlist: [one, \"two\"] # end\nblock: |-\n  text\n... # tail\n";
        $context = new CopyContext;

        foreach ((new Parser)->parse($source) as $token) {
            $copy = $context->copyToken($token);
            $this->assertSame($token->toSource(), $copy->toSource());
            $this->assertCopiedSyntax($token, $copy);
        }
    }

    public function testNodeAndDocumentMetadataReuseTheSameCopiedSyntax(): void
    {
        $tokens = iterator_to_array((new Parser)->parse("key: [value]\n"));
        $document = $tokens[0];
        $this->assertInstanceOf(Document::class, $document);
        $value = $document->itemAtPath([['value', 0], ['value', 0]])->value;
        $child = new CopyableYamlNode;
        $child->sourceToken = $value;
        $original = new CopyableYamlNode([$child]);
        $original->sourceToken = $document;
        $copy = $original->copy();
        $copiedValue = $copy->sourceToken->itemAtPath([['value', 0], ['value', 0]])->value;

        $this->assertNotSame($value, $copiedValue);
        $this->assertSame($copiedValue, $copy->children[0]->sourceToken);
        $copiedValue->source = 'changed';
        $this->assertSame('value', $value->source);
        $this->assertSame("key: [changed]\n", $copy->sourceToken->toSource());
    }

    public function testSourceMetadataHasItsOwnBoundedTraversal(): void
    {
        $tokens = iterator_to_array((new Parser)->parse("[[value]]\n"));
        $original = new CopyableYamlNode;
        $original->sourceToken = $tokens[0];
        $this->expectException(DepthLimitException::class);

        $original->copy(maxDepth: 2);
    }

    /**
     * Verify that each retained syntax object was copied, including nested trivia.
     */
    private function assertCopiedSyntax(Token|CollectionItem $original, Token|CollectionItem $copy): void
    {
        $this->assertNotSame($original, $copy);
        $this->assertSame($original::class, $copy::class);

        foreach (get_object_vars($original) as $name => $value) {
            if ($value instanceof Token || $value instanceof CollectionItem) {
                $this->assertCopiedSyntax($value, $copy->{$name});
            } elseif (is_array($value)) {
                $this->assertSame(array_keys($value), array_keys($copy->{$name}));

                foreach ($value as $index => $item) {
                    $this->assertCopiedSyntax($item, $copy->{$name}[$index]);
                }
            } else {
                $this->assertSame($value, $copy->{$name});
            }
        }
    }
}

class CopyableYamlNode extends Node
{
    /**
     * Create a custom node with owned children and an application-owned value.
     *
     * @param list<Node> $children
     */
    public function __construct(public array $children = [], public mixed $value = null)
    {
    }

    /**
     * Copy owned children through the same operation context.
     */
    protected function copyState(CopyContext $context, int $depth): void
    {
        parent::copyState($context, $depth);

        foreach ($this->children as $index => $child) {
            $this->children[$index] = $child->copyUsing($context, $depth + 1);
        }
    }
}
