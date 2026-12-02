<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\ParameterCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Support\Collection;
use Hypervel\Tests\SdkGenerator\TestCase;
use Hypervel\Yaml\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;

class ParameterCompilerTest extends TestCase
{
    #[DataProvider('encodings')]
    public function testValueEncodingsRetainOnlyConvertedSchemaRoots(array $definition, ValueCodec $codec, bool $schema): void
    {
        [$compiler, $parameter, $sources] = $this->prepare($definition);
        $value = $compiler->compile($parameter);

        $this->assertSame($parameter, $value->source);
        $this->assertSame($codec, $value->codec);
        $this->assertSame($schema, $value->schema !== null);
        $this->assertCount(1, $sources->documents());

        if ($schema) {
            $this->assertSame(SchemaDirection::Input, $value->schema->direction);
        }
    }

    /**
     * Cover style, structured JSON, scalar text and caller-encoded parameter values.
     */
    public static function encodings(): iterable
    {
        yield [['schema' => ['type' => 'string']], ValueCodec::Style, true];
        yield [['content' => ['application/json' => ['schema' => ['type' => 'object']]]], ValueCodec::Json, true];
        yield [['content' => ['application/problem+json' => (object) []]], ValueCodec::Json, false];
        yield [['content' => ['text/plain' => ['schema' => ['type' => ['integer', 'null']]]]], ValueCodec::Text, true];
        yield [['content' => ['application/xml' => ['schema' => ['$ref' => 'unloaded.json']]]], ValueCodec::Raw, false];
        yield [['content' => ['text/csv' => ['schema' => ['$ref' => 'unloaded.json']]]], ValueCodec::Raw, false];
    }

    public function testSwaggerKeepsInlineParameterVocabularyAndCollectionFormat(): void
    {
        [$compiler, $parameter] = $this->prepare(['type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'multi'], version: '2.0');
        $value = $compiler->compile($parameter);

        $this->assertTrue($value->schema->inline);
        $this->assertSame($parameter->declaration, $value->schema->source);
        $this->assertSame('multi', $value->source->collectionFormat);
        $this->assertNull($value->schema->kinds);
    }

    #[DataProvider('styleKinds')]
    public function testRestrictedEncodingsRetainTheirAcceptedKinds(string $style, array $schema, array $expected): void
    {
        [$compiler, $parameter] = $this->prepare(['style' => $style, 'explode' => $style === 'deepObject', 'schema' => $schema]);

        $this->assertSame($expected, $compiler->compile($parameter)->schema->kinds);
    }

    /**
     * Keep object-only and container-only styles distinct from general expansion.
     */
    public static function styleKinds(): iterable
    {
        yield ['deepObject', ['type' => 'object'], ['object']];
        yield ['spaceDelimited', ['type' => 'array', 'items' => ['type' => 'string']], ['array', 'object']];
        yield ['pipeDelimited', ['type' => 'object'], ['array', 'object']];
    }

    #[DataProvider('incompatibleEncodings')]
    public function testUnsupportedStyleKindsAndTextContainersRequireAnExplicitCorrection(array $definition): void
    {
        [$compiler, $parameter] = $this->prepare($definition);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('types incompatible');
        $compiler->compile($parameter);
    }

    /**
     * Reject combinations that cannot retain their declared wire kind.
     */
    public static function incompatibleEncodings(): iterable
    {
        yield [['style' => 'deepObject', 'explode' => true, 'schema' => ['type' => 'string']]];
        yield [['style' => 'deepObject', 'explode' => true, 'schema' => ['type' => ['object', 'null']]]];
        yield [['style' => 'spaceDelimited', 'schema' => ['type' => 'integer']]];
        yield [['content' => ['text/plain' => ['schema' => ['type' => 'object']]]]];
    }

    #[DataProvider('undefinedExplode')]
    public function testStylesRequireTheirDefinedExplodeBehavior(string $style, bool $explode): void
    {
        [$compiler, $parameter] = $this->prepare(['style' => $style, 'explode' => $explode, 'schema' => ['type' => 'object']]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('requires explode:');
        $compiler->compile($parameter);
    }

    /**
     * Cover combinations marked undefined by the OpenAPI serialization table.
     */
    public static function undefinedExplode(): iterable
    {
        yield ['deepObject', false];
        yield ['spaceDelimited', true];
        yield ['pipeDelimited', true];
    }

    #[DataProvider('cookieKinds')]
    public function testExplodedCookiesRequireScalarKinds(array|bool $schema, bool $accepted): void
    {
        [$compiler, $parameter] = $this->prepare(['in' => 'cookie', 'schema' => $schema]);

        if (! $accepted) {
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage('exploded cookie; use explode: false or content');
        }

        $compiled = $compiler->compile($parameter);

        if ($accepted) {
            $this->assertSame(['boolean', 'null', 'number', 'string'], $compiled->schema->kinds);
        }
    }

    /**
     * Reject known containers while bounding values from unconstrained descriptions.
     */
    public static function cookieKinds(): iterable
    {
        yield [['type' => 'array', 'items' => ['type' => 'string']], false];
        yield [['type' => 'object'], false];
        yield [['type' => ['string', 'array']], false];
        yield [['type' => ['string', 'null']], true];
        yield [true, true];
    }

    public function testNonExplodedAndContentCookiesRetainTheirContainerContracts(): void
    {
        foreach ([
            ['explode' => false, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
        ] as $definition) {
            [$compiler, $parameter] = $this->prepare(['in' => 'cookie', ...$definition]);

            $this->assertNull($compiler->compile($parameter)->schema->kinds);
        }
    }

    #[DataProvider('fixedValues')]
    public function testFixedValuesFollowEffectiveRootKindsAndCodec(array $definition, mixed $literal, bool $accepted): void
    {
        [$compiler, $parameter] = $this->prepare($definition);
        $compiled = $compiler->compile($parameter);
        $value = SourceNode::from($literal, new SourcePointer($this->tempDir . '/sdk.php', 'Variant', $this->tempDir . '/sdk.php'));

        if (! $accepted) {
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage('source: Variant');
            $this->expectExceptionMessage('/paths/~1value/get/parameters/0');
        }

        $compiler->validateFixed($compiled, $value);

        if ($accepted) {
            $this->assertEquals($literal, $value->toNative());
        }
    }

    /**
     * Cover numeric boundaries, explicit null, literal containers and media-owned raw values.
     */
    public static function fixedValues(): iterable
    {
        yield 'boolean' => [['schema' => ['type' => 'boolean']], true, true];
        yield 'no scalar coercion' => [['schema' => ['type' => 'boolean']], 'true', false];
        yield 'nullable' => [['schema' => ['type' => ['boolean', 'null']]], null, true];
        yield 'non-nullable' => [['schema' => ['type' => 'boolean']], null, false];
        yield 'integer as number' => [['schema' => ['type' => 'number']], 1, true];
        yield 'integral float' => [['schema' => ['type' => 'integer']], 1.0, true];
        yield 'native large integer' => [['schema' => ['type' => 'integer']], PHP_INT_MAX, true];
        yield 'unsafe integral float' => [['schema' => ['type' => 'integer']], 9_007_199_254_740_992.0, false];
        yield 'fractional float' => [['schema' => ['type' => 'integer']], 1.5, false];
        yield 'unknown object' => [['schema' => (object) []], (object) ['nested' => [1, 2]], true];
        yield 'unknown list' => [['schema' => true], [1, 2], true];
        yield 'list is not object' => [['schema' => ['type' => 'object']], [], false];
        yield 'members remain literal' => [['schema' => ['type' => 'object', 'required' => ['id'], 'additionalProperties' => false]], (object) ['extra' => [1]], true];
        yield 'raw encoded text' => [['content' => ['application/xml' => ['schema' => ['$ref' => 'unloaded.json']]]], '<value/>', true];
        yield 'raw is not a scalar formatter' => [['content' => ['application/xml' => (object) []]], 1, false];
        yield 'text scalar' => [['content' => ['text/plain' => ['schema' => ['type' => 'integer']]]], 1, true];
        yield 'text null' => [['content' => ['text/plain' => ['schema' => ['type' => ['integer', 'null']]]]], null, true];
        yield 'untyped text rejects containers' => [['content' => ['text/plain' => (object) []]], [], false];
    }

    public function testFixedValuesUseNativeMappingKindsRatherThanReplacedSourceKinds(): void
    {
        $mapping = (new TypeMapping)->pointer('/paths/~1value/get/parameters/0/schema', 'string');
        [$compiler, $parameter] = $this->prepare(['schema' => ['type' => 'integer']], types: $mapping);
        $compiled = $compiler->compile($parameter);
        $location = new SourcePointer($this->tempDir . '/sdk.php', 'Variant', $this->tempDir . '/sdk.php');
        $compiler->validateFixed($compiled, SourceNode::from('one', $location));

        $this->expectException(InvalidDefinitionException::class);
        $compiler->validateFixed($compiled, SourceNode::from(1, $location));
    }

    #[DataProvider('unrepresentableLiterals')]
    public function testRejectsUnrepresentableFixedNumbersAtTheirDefinitionPointer(mixed $literal, string $pointer): void
    {
        [$compiler, $parameter] = $this->prepare(['schema' => true]);
        $location = new SourcePointer('sdk.php', 'Variant', 'sdk.php');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('sdk.php#' . $pointer . ' (source: Variant');
        $this->expectExceptionMessage('representable integers and finite numbers');

        $compiler->validateFixed($compiler->compile($parameter), SourceNode::from($literal, $location));
    }

    /**
     * Check numeric representability independently of nested schema membership.
     */
    public static function unrepresentableLiterals(): iterable
    {
        yield 'root nonfinite' => [INF, ''];
        yield 'nested nonfinite' => [(object) ['values' => [NAN]], '/values/0'];
        yield 'nested large integer' => [(object) ['values' => [BigInteger::fromString('18446744073709552000')]], '/values/0'];
    }

    public function testExternalRootsDoNotInterpretOwnedMembersOrOpaqueKinds(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');

        foreach ([['type' => 'object', 'properties' => []], ['$schema' => 'https://example.test/custom', 'type' => 'custom-value']] as $schema) {
            [$compiler, $parameter, $sources] = $this->prepare(['content' => ['application/json' => ['schema' => $schema]]], types: (new TypeMapping)->pointer('/paths/~1value/get/parameters/0/content/application~1json/schema', $mapping));
            $value = SourceNode::from((object) ['literal' => true], new SourcePointer($this->tempDir . '/sdk.php', 'Variant', $this->tempDir . '/sdk.php'));
            $compiler->validateFixed($compiler->compile($parameter), $value);

            $this->assertCount(1, $sources->documents());
        }
    }

    /**
     * Normalize parameters before compiling their media and schema contract.
     */
    private function prepare(array $parameter, string $version = '3.1.2', ?TypeMapping $types = null): array
    {
        $parameter = ['name' => 'value', 'in' => 'query', ...$parameter];
        $document = [$version === '2.0' ? 'swagger' : 'openapi' => $version, 'paths' => ['/value' => ['get' => ['parameters' => [$parameter]]]]];
        [$references, $sources] = $this->loadReferences($document);
        $configuration = $sources->configuration;
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(requirements: ['hypervel/collections' => '*']), ['service' => $configuration]));
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, new TypeResolver, new SchemaAncestry($references, $schemas));
        $operation = (new OperationDiscovery)->discover($references)[0];
        $parameter = (new ParameterNormalizer(new MediaNormalizer))->forOperation($operation, $references)[0];

        return [new ParameterCompiler($references, $compositions), $parameter, $sources];
    }
}
