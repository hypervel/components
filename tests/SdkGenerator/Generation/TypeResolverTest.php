<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TypeResolverTest extends TestCase
{
    #[DataProvider('nativeMappings')]
    public function testNativePoliciesDefineWireTypes(string $mapping, ?array $sourceTypes, ?array $expected): void
    {
        $this->assertSame($expected, (new TypeResolver)->mappedTypes($mapping, $sourceTypes, $this->source()));
    }

    /**
     * Cover primitive overrides, container preservation, and explicit or retained nulls.
     */
    public static function nativeMappings(): iterable
    {
        yield 'Kubernetes integer or string' => ['int|string', ['string'], ['integer', 'string']];
        yield 'primitive narrowing' => ['string', ['integer', 'string'], ['string']];
        yield 'opaque explicit scalar' => ['string', null, ['string']];
        yield 'integer spelling' => ['int', ['number'], ['integer']];
        yield 'number includes integer' => ['float|int', ['integer'], ['number']];
        yield 'boolean spelling' => ['bool', ['boolean'], ['boolean']];
        yield 'retained nullability' => ['int', ['string', 'null'], ['integer', 'null']];
        yield 'explicit nullability' => ['int|null', ['integer'], ['integer', 'null']];
        yield 'nullable only' => ['null', ['string'], ['null']];
        yield 'object map' => ['array', ['object'], ['object']];
        yield 'array list' => ['array', ['array'], ['array']];
        yield 'container union' => ['array', ['array', 'object'], ['array', 'object']];
        yield 'nullable map and scalar' => ['array|string', ['object', 'null'], ['null', 'object', 'string']];
        yield 'mixed object' => ['mixed', ['object'], null];
        yield 'mixed opaque' => ['mixed', null, null];
    }

    #[DataProvider('incompatibleContainers')]
    public function testContainerMappingsRequireAnActualContainerContract(string $mapping, ?array $sourceTypes): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('/components/schemas/Value');

        (new TypeResolver)->mappedTypes($mapping, $sourceTypes, $this->source());
    }

    /**
     * Reject invented container kinds and scalar policies that discard known containers.
     */
    public static function incompatibleContainers(): iterable
    {
        yield 'opaque array' => ['array', null];
        yield 'array over scalar' => ['array|string', ['string']];
        yield 'object to scalar' => ['string', ['object']];
        yield 'list to scalar' => ['int', ['array']];
        yield 'container union to scalar' => ['string', ['object', 'string']];
    }

    public function testMappingCannotMakeAnImpossibleSourceRepresentable(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('correct the source with an asserted patch');

        (new TypeResolver)->mappedTypes('mixed', [], $this->source());
    }

    /**
     * Retain the mapped target's source for definition diagnostics.
     */
    private function source(): SourcePointer
    {
        return new SourcePointer('/sdk.php', 'service', '/api.json', '/components/schemas/Value');
    }
}
