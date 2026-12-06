<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SchemaRegistry;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function iterator_to_array;

class SchemaRegistryTest extends TestCase
{
    #[DataProvider('featureLines')]
    public function testNamesAreLiteralAndConfinedToEntryComponents(OpenApiVersion $version, string $prefix): void
    {
        $schemas = (object) ['a/b~c' => (object) ['properties' => (object) ['nested' => true]], '200' => true];
        $root = $this->source($version === OpenApiVersion::Swagger20
            ? (object) ['definitions' => $schemas]
            : (object) ['components' => (object) ['schemas' => $schemas]]);
        $registry = new SchemaRegistry($root, $version);
        $target = $registry->find('a/b~c');

        $this->assertSame($prefix . 'a~1b~0c', $target->address->pointer);
        $this->assertSame('a/b~c', $registry->name($target));
        $this->assertSame('200', $registry->name($registry->find('200')));
        $this->assertSame(['a/b~c', 200], array_keys(iterator_to_array($registry->all())));
        $this->assertNull($registry->name($target->get('properties')->get('nested')));
        $this->assertNull($registry->name(new SourceTarget($target->node, new SourceAddress('/other.json', $target->address->pointer))));
        $this->assertNull($registry->find('missing'));
    }

    /**
     * Cover both source registries.
     */
    public static function featureLines(): array
    {
        return [[OpenApiVersion::Swagger20, '/definitions/'], [OpenApiVersion::OpenApi31, '/components/schemas/']];
    }

    public function testMalformedUnusedRegistryDoesNotBlockInlineSchemaNaming(): void
    {
        $root = $this->source((object) ['components' => (object) ['schemas' => 42], 'inline' => true]);
        $registry = new SchemaRegistry($root, OpenApiVersion::OpenApi31);
        $this->assertNull($registry->name($root->get('inline')));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas');
        $registry->find('Used');
    }

    /**
     * Create a source view without loading or resolving any schemas.
     */
    private function source(object $value): SourceTarget
    {
        return new SourceTarget(
            SourceNode::from($value, new SourcePointer('/sdk.php', 'test', '/api.json')),
            new SourceAddress('/api.json'),
        );
    }
}
