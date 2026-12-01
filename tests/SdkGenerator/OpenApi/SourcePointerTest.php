<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;

class SourcePointerTest extends TestCase
{
    public function testChildPointersEscapeLiteralTokensAndRetainSourceIdentity(): void
    {
        $root = new SourcePointer('/sdk/sdk.php', 'provider', '/sdk/resources/api.yaml');
        $child = $root->child('paths')->child('/items/~name')->child('')->child(0);

        $this->assertSame('', $root->pointer);
        $this->assertSame('/paths/~1items~1~0name//0', $child->pointer);
        $this->assertSame($root->definition, $child->definition);
        $this->assertSame($root->source, $child->source);
        $this->assertSame($root->file, $child->file);
        $this->assertSame(
            '/sdk/resources/api.yaml#/paths/~1items~1~0name//0 (source: provider, definition: /sdk/sdk.php)',
            (string) $child,
        );
    }
}
