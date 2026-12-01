<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaPathCompiler;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaPathCompilerTest extends TestCase
{
    public function testExtractionTraversesSingletonContainersAndRetainsTheLeafPolicy(): void
    {
        $pointer = '/components/schemas/Envelope/oneOf/0/properties/rows/anyOf/0/items/properties/id';
        [$compiler, $schemas, $compositions, $policies] = $this->prepare([
            'Envelope' => ['oneOf' => [['type' => 'object', 'properties' => [
                'rows' => ['anyOf' => [['type' => 'array', 'items' => [
                    'type' => 'object', 'properties' => ['id' => ['type' => 'string']],
                ]]]],
            ]]]],
        ], (new TypeMapping)->pointer($pointer, 'int'));
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['rows', 0, 'id']);

        $this->assertSame(['object', 'array', 'object'], $path->containers);
        $this->assertSame($pointer, $path->schema->source->address->pointer);
        $this->assertSame(['integer'], $compositions->resolve($path->schema)->types);
        $policies->validate();
    }

    public function testExtractionSkipsSiblingReferencesAndAppliesOnlyTheLeafPolicy(): void
    {
        [$compiler, $schemas, $compositions, $policies, $sources] = $this->prepare([
            'Envelope' => ['type' => 'object', 'properties' => [
                'data' => ['type' => 'string'],
                'unused' => ['$ref' => 'missing.json'],
            ]],
        ], (new TypeMapping)->pointer('/components/schemas/Envelope/properties/data', 'int'));
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['data']);

        $this->assertSame(['data'], $path->segments);
        $this->assertSame(['object'], $path->containers);
        $this->assertSame(['integer'], $compositions->resolve($path->schema)->types);
        $this->assertCount(1, $sources->documents());
        $policies->validate();
    }

    public function testIntermediateRulesRemainStaleAndLocalOverridesApplyAtTheLeaf(): void
    {
        [$compiler, $schemas, $compositions, $policies] = $this->prepare([
            'Envelope' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]],
        ], (new TypeMapping)->schema('Envelope', 'mixed')->pointer('/components/schemas/Envelope/properties/value', 'int'));
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output, type: 'bool'), ['value']);

        $this->assertSame(['boolean'], $compositions->resolve($path->schema)->types);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Envelope');
        $policies->validate();
    }

    public function testRootPathKeepsItsOriginalUse(): void
    {
        [$compiler, $schemas] = $this->prepare(['Value' => true]);
        $use = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, type: 'mixed');
        $path = $compiler->compile($use, []);

        $this->assertSame($use, $path->schema);
        $this->assertSame([], $path->containers);
        $this->assertSame([], $path->segments);
    }

    public function testNestedTupleAndMapPathsRetainLiteralKeysAndNullableLeafTypes(): void
    {
        [$compiler, $schemas, $compositions] = $this->prepare([
            'Envelope' => ['type' => 'object', 'properties' => ['' => [
                'type' => ['array', 'null'],
                'prefixItems' => [['type' => 'object', 'additionalProperties' => ['type' => ['integer', 'null']]]],
                'items' => false,
            ]]],
        ]);
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['', '0', 'literal./~']);

        $this->assertSame(['', 0, 'literal./~'], $path->segments);
        $this->assertSame(['object', 'array', 'object'], $path->containers);
        $this->assertSame(['integer', 'null'], $compositions->resolve($path->schema)->types);
        $this->assertStringEndsWith('/additionalProperties', $path->schema->source->address->pointer);
    }

    public function testPropertyLeafRetainsAdditionalConstraintsFromOtherBranches(): void
    {
        [$compiler, $schemas, $compositions] = $this->prepare([
            'Envelope' => ['type' => 'object', 'allOf' => [
                ['properties' => ['count' => ['type' => 'number']]],
                ['additionalProperties' => ['type' => 'integer']],
            ]],
        ]);
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['count']);

        $this->assertCount(1, $path->schema->constraints);
        $this->assertSame(['integer'], $compositions->resolve($path->schema)->types);
    }

    public function testPresenceGroupsDoNotConsumePoliciesOnExtractedContainers(): void
    {
        [$compiler, $schemas, $compositions, $policies, $sources] = $this->prepare([
            'Envelope' => ['type' => 'object', 'properties' => [
                'data' => ['type' => 'string'],
                'unused' => ['$ref' => 'missing.json'],
            ], 'anyOf' => [['required' => ['data']], ['required' => ['unused']]]],
        ], (new TypeMapping)
            ->pointer('/components/schemas/Envelope/anyOf/0', 'mixed')
            ->pointer('/components/schemas/Envelope/properties/data', 'int'));
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['data']);

        $this->assertSame(['object'], $path->containers);
        $this->assertSame(['integer'], $compositions->resolve($path->schema)->types);
        $this->assertCount(1, $sources->documents());
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('/components/schemas/Envelope/anyOf/0');
        $policies->validate();
    }

    public function testCommonPresenceRequirementsRetainTheForbiddenKeyDiagnostic(): void
    {
        [$compiler, $schemas] = $this->prepare([
            'Envelope' => ['type' => 'object', 'additionalProperties' => false, 'anyOf' => [
                ['required' => ['value']], ['required' => ['value', 'other']],
            ]],
        ]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Envelope/anyOf/0/required/0');
        $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['value']);
    }

    public function testExplicitTypeMapsAnImplicitBagLeafWithoutInventingASource(): void
    {
        [$compiler, $schemas] = $this->prepare(['Envelope' => ['type' => 'object']]);
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output, type: 'string'), ['value']);

        $this->assertNull($path->schema);
        $this->assertSame('string', $path->opaqueType);
        $this->assertSame(['object'], $path->containers);
    }

    #[DataProvider('explicitBagSchemas')]
    public function testExplicitUnconstrainedBagSchemasRemainOrdinaryPolicyTargets(mixed $schema): void
    {
        [$compiler, $schemas, $compositions] = $this->prepare([
            'Envelope' => ['type' => 'object', 'additionalProperties' => $schema],
        ]);
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['value']);

        $this->assertNotNull($path->schema);
        $this->assertNull($compositions->resolve($path->schema)->types);
        $this->assertNull($path->opaqueType);

        [$compiler, $schemas, $compositions, $policies] = $this->prepare([
            'Envelope' => ['type' => 'object', 'additionalProperties' => $schema],
        ], (new TypeMapping)->pointer('/components/schemas/Envelope/additionalProperties', 'int'));
        $path = $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['value']);

        $this->assertSame(['integer'], $compositions->resolve($path->schema)->types);
        $policies->validate();
    }

    /**
     * Preserve explicit unconstrained schemas rather than inventing an implicit default.
     */
    public static function explicitBagSchemas(): iterable
    {
        yield 'empty schema' => [(object) []];
        yield 'boolean schema' => [true];
    }

    public function testLegacyTrueFlagDoesNotInventAValueSchema(): void
    {
        [$compiler, $schemas] = $this->prepare([
            'Envelope' => ['type' => 'object', 'additionalProperties' => true],
        ], version: '3.0.4');

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('no declared value schema');
        $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output), ['value']);
    }

    #[DataProvider('invalidPaths')]
    public function testUnsupportedExtractionFailsAtItsBoundary(array $schema, array $segments, ?string $type, string $message): void
    {
        [$compiler, $schemas] = $this->prepare(['Envelope' => $schema]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($message);
        $compiler->compile(new SchemaUse($schemas->get('Envelope'), SchemaDirection::Output, type: $type), $segments);
    }

    /**
     * Cover unsupported containers, forbidden members, and untyped extraction.
     */
    public static function invalidPaths(): iterable
    {
        yield 'unknown root' => [['description' => 'Unspecified shape.'], ['value'], 'string', 'requires a known object or array'];
        yield 'union container' => [['oneOf' => [['type' => 'object'], ['type' => 'object']]], ['value'], null, 'without structural keywords or alternatives'];
        yield 'write-only member' => [['type' => 'object', 'properties' => ['value' => ['type' => 'string', 'writeOnly' => true]]], ['value'], null, 'direction-excluded'];
        yield 'closed object' => [['type' => 'object', 'additionalProperties' => false], ['value'], 'string', 'forbidden'];
        yield 'implicit bag' => [['type' => 'object'], ['value'], null, 'no declared value schema'];
        yield 'invented intermediate' => [['type' => 'object'], ['value', 'nested'], 'string', 'requires a known object or array'];
        yield 'forbidden tuple index' => [['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => false], [1], null, 'forbidden'];
        yield 'noncanonical index' => [['type' => 'array', 'items' => ['type' => 'string']], ['01'], null, 'non-negative array index'];
        yield 'negative index' => [['type' => 'array', 'items' => ['type' => 'string']], [-1], null, 'non-negative array index'];
    }

    /**
     * Wire the real source and type-policy collaborators.
     */
    private function prepare(array $schemas, ?TypeMapping $types = null, string $version = '3.1.2'): array
    {
        [$references, $sources] = $this->loadReferences(['openapi' => $version, 'components' => ['schemas' => $schemas]]);
        $configuration = $sources->configuration;
        $resolver = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(), [$configuration->entry->source => $configuration]));
        $compositions = new SchemaCompositionResolver($references, $resolver, $policies, new TypeResolver, new SchemaAncestry($references, $resolver));

        return [
            new SchemaPathCompiler($resolver, new ObjectNormalizer, new ArrayNormalizer),
            $references->entry()->get('components')->get('schemas'),
            $compositions,
            $policies,
            $sources,
        ];
    }
}
