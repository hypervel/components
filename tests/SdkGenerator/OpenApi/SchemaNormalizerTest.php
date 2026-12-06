<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class SchemaNormalizerTest extends TestCase
{
    public function testLargeNumericLimitsAndDefaultsRemainExactMetadata(): void
    {
        $large = BigInteger::fromString('18446744073709552000');
        $source = $this->source([
            'type' => 'integer', 'minimum' => BigInteger::fromString('-18446744073709552000'),
            'maximum' => $large, 'multipleOf' => $large, 'maxItems' => $large, 'default' => $large,
        ]);
        $schema = (new SchemaNormalizer)->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertSame(['integer'], $schema->types);
        $this->assertSame($large, $schema->default->value);
        $this->assertSame($source, $schema->rawSource);
    }

    public function testObjectFactsRetainTheirSourceTargetsWithoutExpandingRecursiveChildren(): void
    {
        $source = $this->source([
            'type' => 'object',
            'title' => 'Node',
            'description' => 'A tree node.',
            'properties' => ['name' => ['type' => 'string'], 'parent' => ['$ref' => '#']],
            'required' => ['name'],
            'additionalProperties' => ['type' => 'integer'],
            'readOnly' => true,
            'deprecated' => true,
            'default' => (object) ['name' => 'root'],
            'x-provider' => ['example' => ['$ref' => 'not-a-schema.json']],
        ]);
        $schema = (new SchemaNormalizer)->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertSame(['object'], $schema->types);
        $this->assertSame(['name'], $schema->required);
        $this->assertSame('/properties/parent', $schema->properties['parent']->address->pointer);
        $this->assertSame('#', $schema->properties['parent']->node->get('$ref')->value);
        $this->assertSame('/additionalProperties', $schema->additionalProperties->address->pointer);
        $this->assertSame('Node', $schema->title);
        $this->assertSame('A tree node.', $schema->description);
        $this->assertTrue($schema->readOnly);
        $this->assertTrue($schema->deprecated);
        $this->assertSame($source, $schema->rawSource);
        $this->assertSame($source->node->get('default'), $schema->default);
    }

    #[DataProvider('scalarSchemas')]
    public function testScalarAndUnconstrainedSchemasKeepTheirActualTypeContract(mixed $value, OpenApiVersion $version, ?array $types, bool $never): void
    {
        $schema = (new SchemaNormalizer)->normalize($this->source($value), $version);

        $this->assertSame($types, $schema->types);
        $this->assertSame($never, $schema->never);
    }

    /**
     * Provide absent types, nullable forms and boolean schemas across feature lines.
     */
    public static function scalarSchemas(): iterable
    {
        yield [(object) [], OpenApiVersion::Swagger20, null, false];
        yield [true, OpenApiVersion::OpenApi31, null, false];
        yield [false, OpenApiVersion::OpenApi32, null, true];
        yield [['properties' => ['id' => ['type' => 'integer']]], OpenApiVersion::OpenApi31, null, false];
        yield [['type' => 'integer', 'x-nullable' => true], OpenApiVersion::Swagger20, ['integer', 'null'], false];
        yield [['type' => 'string', 'nullable' => true], OpenApiVersion::OpenApi30, ['string', 'null'], false];
        yield [['type' => ['string', 'null']], OpenApiVersion::OpenApi31, ['string', 'null'], false];
        yield [['type' => 'string', 'nullable' => true], OpenApiVersion::OpenApi31, ['string'], false];
    }

    public function testSwaggerInlineValuesDoNotTreatParameterRequiredAsObjectRequirements(): void
    {
        $source = $this->source([
            'name' => 'ids', 'in' => 'query', 'required' => true,
            'description' => 'Selected item IDs.', 'collectionFormat' => 'multi',
            'type' => 'array', 'items' => ['type' => 'integer', 'format' => 'int64'],
        ], '/parameters/ids');
        $normalizer = new SchemaNormalizer;
        $schema = $normalizer->normalizeInline($source);
        $item = $normalizer->normalizeInline($schema->items);

        $this->assertSame(['array'], $schema->types);
        $this->assertSame([], $schema->required);
        $this->assertNull($schema->description);
        $this->assertSame('/parameters/ids', $schema->rawSource->address->pointer);
        $this->assertSame('/parameters/ids/items', $item->rawSource->address->pointer);
        $this->assertSame(['integer'], $item->types);
        $this->assertSame('int64', $item->format);
        $this->assertTrue($source->node->get('required')->value);
    }

    public function testExtensibleEnumHintsRemainConversionFactsWithoutPrematureValidation(): void
    {
        $normalizer = new SchemaNormalizer;
        $source = $this->source(['$ref' => '#/components/schemas/Value', 'x-extensible-enum' => false]);
        $schema = $normalizer->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertSame($source->node->get('x-extensible-enum'), $schema->extensibleEnum);
        $this->assertTrue($schema->hasLocalConstraints(static fn ($constraint): bool => $constraint === true));
        $this->assertNull($normalizer->normalize($source, OpenApiVersion::OpenApi30)->extensibleEnum);
        $this->assertNull($normalizer->normalizeOuter($source, OpenApiVersion::OpenApi31)->extensibleEnum);

        $inline = $this->source(['type' => 'string', 'x-extensible-enum' => ['ready']]);

        $this->assertSame($inline->node->get('x-extensible-enum'), $normalizer->normalizeInline($inline)->extensibleEnum);
    }

    public function testMappedOuterShapesLeaveNestedValuesAndConversionMetadataToTheAdapter(): void
    {
        $source = $this->source([
            'type' => ['object', 'null'],
            'properties' => ['payload' => ['$ref' => 'unused.json']],
            'additionalProperties' => ['$ref' => 'also-unused.json'],
            'allOf' => [['$ref' => '#/Envelope']],
            'format' => 'provider-envelope',
            'readOnly' => true,
            'required' => ['payload'],
            'enum' => [(object) ['payload' => true]],
            'if' => ['required' => ['kind']],
        ]);
        $schema = (new SchemaNormalizer)->normalizeOuter($source, OpenApiVersion::OpenApi31);

        $this->assertSame($source, $schema->rawSource);
        $this->assertSame(['object', 'null'], $schema->types);
        $this->assertSame('/allOf/0', $schema->composition['allOf'][0]->address->pointer);
        $this->assertSame([], $schema->properties);
        $this->assertSame([], $schema->required);
        $this->assertTrue($schema->additionalProperties);
        $this->assertTrue($schema->readOnly);
        $this->assertNull($schema->enum);
        $this->assertNull($schema->format);
        $this->assertSame('/if', $schema->structuralKeywords['if']->address->pointer);
    }

    #[DataProvider('scalarSchemas')]
    public function testMappedOuterShapesRetainTypesNullabilityAndBooleanMeaning(mixed $value, OpenApiVersion $version, ?array $types, bool $never): void
    {
        $schema = (new SchemaNormalizer)->normalizeOuter($this->source($value), $version);

        $this->assertSame($types, $schema->types);
        $this->assertSame($never, $schema->never);
    }

    public function testMappedSwaggerInlineShapesDoNotInterpretParameterPresence(): void
    {
        $source = $this->source(['name' => 'values', 'in' => 'query', 'required' => true, 'type' => 'array', 'items' => ['type' => 'integer']]);
        $schema = (new SchemaNormalizer)->normalizeOuter($source, OpenApiVersion::Swagger20, inline: true);

        $this->assertSame(['array'], $schema->types);
        $this->assertSame([], $schema->required);
        $this->assertTrue($schema->items);
    }

    public function testOlderSchemaReferencesIgnoreSiblingsWhileModernReferencesKeepThem(): void
    {
        $normalizer = new SchemaNormalizer;
        $ignored = $normalizer->normalize($this->source(['$ref' => '#/Model', 'type' => false, 'required' => false]), OpenApiVersion::OpenApi30);
        $modern = $normalizer->normalize($this->source(['$ref' => '#/Model', 'type' => 'object', 'required' => ['id']]), OpenApiVersion::OpenApi31);

        $this->assertSame('#/Model', $ignored->reference->node->value);
        $this->assertNull($ignored->types);
        $this->assertSame([], $ignored->required);
        $this->assertSame(['object'], $modern->types);
        $this->assertSame(['id'], $modern->required);
    }

    public function testTupleCompositionAndStructuralKeywordsRemainDistinct(): void
    {
        $source = $this->source([
            'type' => 'array',
            'prefixItems' => [['type' => 'string'], true],
            'items' => false,
            'allOf' => [['maxItems' => 3]],
            'contains' => ['const' => 'ready'],
            'unevaluatedItems' => false,
        ]);
        $schema = (new SchemaNormalizer)->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertCount(2, $schema->prefixItems);
        $this->assertFalse($schema->items->node->value);
        $this->assertSame('/items', $schema->items->address->pointer);
        $this->assertSame('/allOf/0', $schema->composition['allOf'][0]->address->pointer);
        $this->assertSame(['contains', 'unevaluatedItems'], array_keys($schema->structuralKeywords));
        $this->assertSame('/contains', $schema->structuralKeywords['contains']->address->pointer);
    }

    public function testEnumNullDefaultAndConstantRetainSourceKinds(): void
    {
        $source = $this->source(['type' => ['string', 'null'], 'enum' => ['ready', null], 'default' => null, 'const' => 'ready']);
        $schema = (new SchemaNormalizer)->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertCount(2, $schema->enum);
        $this->assertSame($source->node->get('default'), $schema->default);
        $this->assertNull($schema->default->value);
        $this->assertSame('ready', $schema->constant->value);
    }

    public function testBooleanChildrenRetainAddressesWhileLegacyAdditionalFlagsRemainLiteral(): void
    {
        $source = $this->source(['items' => true, 'additionalProperties' => false]);
        $normalizer = new SchemaNormalizer;
        $modern = $normalizer->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertSame('/items', $modern->items->address->pointer);
        $this->assertTrue($modern->items->node->value);
        $this->assertSame('/additionalProperties', $modern->additionalProperties->address->pointer);
        $this->assertFalse($modern->additionalProperties->node->value);

        foreach ([OpenApiVersion::Swagger20, OpenApiVersion::OpenApi30] as $version) {
            $legacy = $normalizer->normalize($this->source(['additionalProperties' => false]), $version);
            $this->assertFalse($legacy->additionalProperties);
        }
    }

    public function testConstraintsRemainMetadataRatherThanRuntimeValueValidation(): void
    {
        $source = $this->source(['type' => 'string', 'minLength' => 1.0, 'maxLength' => 3, 'pattern' => '^a', 'default' => 'longer']);
        $schema = (new SchemaNormalizer)->normalize($source, OpenApiVersion::OpenApi31);

        $this->assertSame(1.0, $schema->rawSource->node->get('minLength')->value);
        $this->assertSame('longer', $schema->default->value);
    }

    #[DataProvider('invalidSchemas')]
    public function testInvalidConsumedSchemaFieldsAreSourceLocated(mixed $value, OpenApiVersion $version, string $pointer, bool $inline = false): void
    {
        $normalizer = new SchemaNormalizer;

        try {
            if ($inline) {
                $normalizer->normalizeInline($this->source($value));
            } else {
                $normalizer->normalize($this->source($value), $version);
            }
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);

            return;
        }

        $this->fail('An invalid consumed schema field was accepted.');
    }

    /**
     * Provide grammar and metadata failures at the local normalization boundary.
     */
    public static function invalidSchemas(): iterable
    {
        yield [false, OpenApiVersion::OpenApi30, ''];
        yield [[], OpenApiVersion::OpenApi31, ''];
        yield [['type' => []], OpenApiVersion::OpenApi31, '/type'];
        yield [['type' => ['string', 'string']], OpenApiVersion::OpenApi31, '/type/1'];
        yield [['type' => ['string', 'null']], OpenApiVersion::OpenApi30, '/type'];
        yield [['type' => 'null'], OpenApiVersion::OpenApi30, '/type'];
        yield [['type' => 'file'], OpenApiVersion::Swagger20, '/type'];
        yield [['type' => 'object'], OpenApiVersion::Swagger20, '/type', true];
        yield [['type' => 'string', 'required' => true], OpenApiVersion::OpenApi31, '/required'];
        yield [['required' => ['id', 'id']], OpenApiVersion::OpenApi31, '/required/1'];
        yield [['$ref' => 1], OpenApiVersion::OpenApi31, '/$ref'];
        yield [['$ref' => '#'], OpenApiVersion::Swagger20, '/$ref', true];
        yield [['schema' => ['type' => 'string']], OpenApiVersion::Swagger20, '/type', true];
        yield [['type' => 'string', 'properties' => (object) []], OpenApiVersion::Swagger20, '/properties', true];
        yield [['type' => 'array'], OpenApiVersion::OpenApi30, '/items'];
        yield [['type' => 'array', 'items' => []], OpenApiVersion::OpenApi31, '/items'];
        yield [['type' => 'array', 'items' => false], OpenApiVersion::Swagger20, '/items', true];
        yield [['properties' => []], OpenApiVersion::OpenApi31, '/properties'];
        yield [['properties' => ['id' => false]], OpenApiVersion::OpenApi30, '/properties/id'];
        yield [['additionalProperties' => null], OpenApiVersion::OpenApi31, '/additionalProperties'];
        yield [['allOf' => []], OpenApiVersion::OpenApi31, '/allOf'];
        yield [['oneOf' => [false]], OpenApiVersion::OpenApi30, '/oneOf/0'];
        yield [['oneOf' => [(object) []]], OpenApiVersion::Swagger20, '/oneOf'];
        yield [['prefixItems' => [(object) []]], OpenApiVersion::OpenApi30, '/prefixItems'];
        yield [['enum' => []], OpenApiVersion::OpenApi31, '/enum'];
        yield [['nullable' => 'true'], OpenApiVersion::OpenApi30, '/nullable'];
        yield [['format' => false], OpenApiVersion::OpenApi31, '/format'];
        yield [['title' => false], OpenApiVersion::OpenApi31, '/title'];
        yield [['writeOnly' => 'yes'], OpenApiVersion::OpenApi31, '/writeOnly'];
        yield [['minLength' => 1.5], OpenApiVersion::OpenApi31, '/minLength'];
        yield [['maxItems' => -1], OpenApiVersion::OpenApi31, '/maxItems'];
        yield [['maxItems' => BigInteger::fromString('-9223372036854775809')], OpenApiVersion::OpenApi31, '/maxItems'];
        yield [['multipleOf' => BigInteger::fromString('-9223372036854775809')], OpenApiVersion::OpenApi31, '/multipleOf'];
        yield [['multipleOf' => 0], OpenApiVersion::OpenApi31, '/multipleOf'];
        yield [['minimum' => '1'], OpenApiVersion::OpenApi31, '/minimum'];
        yield [['exclusiveMinimum' => true], OpenApiVersion::OpenApi31, '/exclusiveMinimum'];
        yield [['exclusiveMinimum' => 1], OpenApiVersion::OpenApi30, '/exclusiveMinimum'];
        yield [['pattern' => []], OpenApiVersion::OpenApi31, '/pattern'];
    }

    /**
     * Build an immutable source subtree without requiring filesystem access.
     */
    private function source(mixed $value, string $pointer = ''): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', $pointer);

        return new SourceTarget(SourceNode::from($value, $location), new SourceAddress('/api.json', $pointer));
    }
}
