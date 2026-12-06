<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_slice;
use function json_decode;

class ArrayNormalizerTest extends TestCase
{
    public function testTuplePositionsIntersectWithOtherBranchesTrailingRules(): void
    {
        $first = $this->schema('first', '{"type":"array","prefixItems":[{"type":"string"}],"items":{"type":"number"}}');
        $second = $this->schema('second', '{"type":"array","prefixItems":[{"type":"string"},{"type":"integer"}],"items":false}');
        $normalizer = new ArrayNormalizer;
        $shape = $normalizer->normalize([$first, $second]);

        $this->assertSame([
            [$first->prefixItems[0], $second->prefixItems[0]],
            [$first->items, $second->prefixItems[1]],
        ], $shape->prefixItems);
        $this->assertFalse($shape->items);
        $this->assertEquals($shape, $normalizer->normalize([$second, $first]));
    }

    public function testClosedShorterTupleExcludesLaterPositionsWithoutFollowingReferences(): void
    {
        $short = $this->schema('short', '{"type":"array","prefixItems":[true],"items":false}');
        $long = $this->schema('long', '{"type":"array","prefixItems":[true,{"$ref":"missing.json"}],"items":{"$ref":"also-missing.json"}}');
        $shape = (new ArrayNormalizer)->normalize([$short, $long]);

        $this->assertSame([[$long->prefixItems[0], $short->prefixItems[0]]], $shape->prefixItems);
        $this->assertFalse($shape->items);
    }

    #[DataProvider('literalPositions')]
    public function testLiteralRulesRetainUnconstrainedPositionsAndStopAtFalse(string $json, int $length, false|array $items): void
    {
        $schema = $this->schema('value', $json);
        $shape = (new ArrayNormalizer)->normalize([$schema]);
        $prefix = array_map(static fn (SourceTarget $target): array => [$target], array_slice($schema->prefixItems, 0, $length));

        $this->assertSame($prefix, $shape->prefixItems);
        $this->assertSame($items, $shape->items);
    }

    /**
     * Cover open lists, finite tuples and forbidden positions.
     */
    public static function literalPositions(): iterable
    {
        yield 'open list' => ['{"type":"array"}', 0, []];
        yield 'empty-only list' => ['{"type":"array","items":false}', 0, false];
        yield 'open tuple' => ['{"type":"array","prefixItems":[true,true]}', 2, []];
        yield 'finite tuple' => ['{"type":"array","prefixItems":[true,true],"items":false}', 2, false];
        yield 'forbidden first position' => ['{"type":"array","prefixItems":[false,true]}', 0, false];
        yield 'forbidden later position' => ['{"type":"array","prefixItems":[true,false,true]}', 1, false];
    }

    public function testHomogeneousItemConstraintsRetainTheirSourceAndAreDeduplicated(): void
    {
        $first = $this->schema('first', '{"type":"array","items":{"type":"integer"}}');
        $second = $this->schema('second', '{"type":"array","items":{"type":"number"}}');
        $shape = (new ArrayNormalizer)->normalize([$first, $second, $first]);

        $this->assertSame([], $shape->prefixItems);
        $this->assertSame([$first->items, $second->items], $shape->items);
    }

    public function testAllMappedArrayCompositionHasUnconstrainedItems(): void
    {
        $shape = (new ArrayNormalizer)->normalize([]);

        $this->assertSame([], $shape->prefixItems);
        $this->assertSame([], $shape->items);
    }

    public function testExplicitTrueItemsRetainTheirTarget(): void
    {
        $schema = $this->schema('value', '{"type":"array","items":true}');
        $shape = (new ArrayNormalizer)->normalize([$schema]);

        $this->assertSame([$schema->items], $shape->items);
    }

    /**
     * Normalize real schema vocabulary without resolving nested item values.
     */
    private function schema(string $name, string $json): Schema
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/' . $name);
        $target = new SourceTarget(
            SourceNode::from(json_decode($json, flags: JSON_THROW_ON_ERROR), $location),
            new SourceAddress('/api.json', $location->pointer),
        );

        return (new SchemaNormalizer)->normalize($target, OpenApiVersion::OpenApi31);
    }
}
