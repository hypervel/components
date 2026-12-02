<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;

class SourceTargetTest extends TestCase
{
    public function testCurrentAddressesRemainDistinctWhenPatchedNodesShareProvenance(): void
    {
        $location = new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json');
        $root = SourceNode::from(['removed', 'retained'], $location);
        $root = SpecPatch::remove('/0', 'removed', 'Remove obsolete variant')->freeze($location)->apply($root);
        $root = SpecPatch::add('/-', 'added', 'Add new variant')->freeze($location)->apply($root);
        $target = new SourceTarget($root, new SourceAddress($location->file));
        $retained = $target->get(0);
        $added = $target->get(1);

        $this->assertSame('retained', $retained->node->value);
        $this->assertSame('added', $added->node->value);
        $this->assertSame('/1', $retained->node->location->pointer);
        $this->assertSame('/1', $added->node->location->pointer);
        $this->assertSame('/0', $retained->address->pointer);
        $this->assertSame('/1', $added->address->pointer);
        $this->assertNotSame($retained->address->key(), $added->address->key());
        $this->assertNull($target->get(2));
    }

    public function testTraversalEscapesLiteralKeysAndPreservesNullNodes(): void
    {
        $location = new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json');
        $root = SourceNode::from(['a/b~c' => ['' => null]], $location);
        $target = new SourceTarget($root, new SourceAddress($location->file));
        $child = $target->get('a/b~c')->get('');

        $this->assertSame('/a~1b~0c/', $child->address->pointer);
        $this->assertSame($location->file, $child->address->file);
        $this->assertSame($root->get('a/b~c')->get(''), $child->node);
        $this->assertNull($child->node->value);
        $this->assertNull($child->get('missing'));
    }
}
