<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;

class PairTest extends TestCase
{
    public function testKeyReplacementLeavesTheOriginalEntryAndValueUntouched(): void
    {
        $definition = new StringTag;
        $schema = Schema::custom([$definition]);
        $key = new Scalar('old', $definition, $schema);
        $value = new Scalar('value', $definition, $schema);
        $original = new Pair($key, $value);
        $original->sourceToken = new CollectionItem;
        $newKey = new Scalar('new', $definition, $schema);
        $replacement = $original->withKey($newKey);

        $this->assertNotSame($original, $replacement);
        $this->assertSame($key, $original->key);
        $this->assertSame($newKey, $replacement->key);
        $this->assertSame($value, $replacement->value);
        $this->assertSame($original->sourceToken, $replacement->sourceToken);
    }

    public function testCopyPreservesSharedNodeIdentityAndIsolatesRetainedSyntax(): void
    {
        $definition = new StringTag;
        $schema = Schema::custom([$definition]);
        $node = new Scalar('shared', $definition, $schema);
        $pair = new Pair($node, $node);
        $pair->sourceToken = new CollectionItem;
        $pair->sourceToken->key = new FlowScalar(TokenType::Scalar, 0, 0, 'shared');
        $node->sourceToken = $pair->sourceToken->key;
        $copy = $pair->copy(maxDepth: 1);

        $this->assertNotSame($pair, $copy);
        $this->assertNotSame($node, $copy->key);
        $this->assertSame($copy->key, $copy->value);
        $this->assertNotSame($pair->sourceToken, $copy->sourceToken);
        $this->assertSame($copy->key->sourceToken, $copy->sourceToken->key);
        $copy->key->comment = 'changed';
        $this->assertNull($node->comment);
    }
}
