<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_keys;
use function array_map;

class SourceNodeTest extends TestCase
{
    public function testSnapshotsContainerKindsValuesAndEscapedPointersWithoutRetainingObjects(): void
    {
        $input = (object) ['a/b' => (object) [0 => 1, 1 => 1.0], 'empty' => new stdClass, 'list' => [], 'null' => null, 'text' => '1', 'enabled' => true];
        $root = SourceNode::from($input, new SourcePointer('/sdk/sdk.php', 'provider', '/sdk/api.json'));
        $input->{'a/b'}->{'0'} = 99;

        $this->assertSame(SourceKind::Object, $root->kind);
        $this->assertSame(SourceKind::Object, $root->get('a/b')->kind);
        $this->assertSame(SourceKind::Integer, $root->get('a/b')->get(0)->kind);
        $this->assertSame(1, $root->get('a/b')->get(0)->value);
        $this->assertSame(SourceKind::Number, $root->get('a/b')->get(1)->kind);
        $this->assertSame(1.0, $root->get('a/b')->get(1)->value);
        $this->assertSame('/a~1b/0', $root->get('a/b')->get(0)->location->pointer);
        $this->assertSame(SourceKind::Object, $root->get('empty')->kind);
        $this->assertSame(SourceKind::Array, $root->get('list')->kind);
        $this->assertSame(SourceKind::Null, $root->get('null')->kind);
        $this->assertSame(SourceKind::String, $root->get('text')->kind);
        $this->assertSame(SourceKind::Boolean, $root->get('enabled')->kind);
        $this->assertNull($root->get('missing'));

        $output = $root->toNative();
        $output->{'a/b'}->{'0'} = 100;
        $this->assertSame(1, $root->toNative()->{'a/b'}->{'0'});
        $this->assertInstanceOf(stdClass::class, $output->empty);
        $this->assertSame([], $output->list);
    }

    public function testTypedAccessorsReturnTheValueOfTheirKind(): void
    {
        $root = SourceNode::from((object) ['name' => 'pods', 'tags' => ['a', 'b'], 'deprecated' => false], new SourcePointer('sdk.php', 'provider', 'api.json'));

        $this->assertSame(['name', 'tags', 'deprecated'], array_keys($root->members()));
        $this->assertSame('pods', $root->get('name')->string());
        $this->assertSame(['a', 'b'], array_map(static fn (SourceNode $tag): string => $tag->string(), $root->get('tags')->items()));
        $this->assertFalse($root->get('deprecated')->boolean());
    }

    #[DataProvider('mismatchedAccessors')]
    public function testTypedAccessorsRejectAnotherKind(mixed $value, string $accessor, string $message): void
    {
        $node = SourceNode::from($value, new SourcePointer('sdk.php', 'provider', 'api.json', '/info'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Source node [api.json#/info (source: provider, definition: sdk.php)] is {$message}.");

        $node->{$accessor}();
    }

    public static function mismatchedAccessors(): iterable
    {
        yield 'items of an object' => [new stdClass, 'items', 'Object, not Array'];
        yield 'members of an array' => [[], 'members', 'Array, not Object'];
        yield 'string of a boolean' => [true, 'string', 'Boolean, not String'];
        yield 'boolean of a string' => ['true', 'boolean', 'String, not Boolean'];
    }

    public function testPatchArraysDistinguishListsFromMaps(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $list = SourceNode::from([false, null], $location);
        $map = SourceNode::from(['key' => []], $location);

        $this->assertSame(SourceKind::Array, $list->kind);
        $this->assertSame([false, null], $list->toNative());
        $this->assertSame(SourceKind::Object, $map->kind);
        $this->assertSame([], $map->toNative()->key);
    }
}
