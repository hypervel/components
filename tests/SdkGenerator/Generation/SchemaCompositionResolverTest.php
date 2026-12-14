<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use DateTimeImmutable;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\ExternalCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_filter;
use function array_keys;
use function array_reverse;
use function array_values;

class SchemaCompositionResolverTest extends TestCase
{
    public function testSingletonGroupsRespectRootAndMemberMappings(): void
    {
        foreach (['/components/schemas/Choice', '/components/schemas/Choice/oneOf/0'] as $pointer) {
            [$resolver, $schemas, $policies] = $this->prepare([
                'Choice' => ['oneOf' => [['type' => 'string']]],
            ], (new TypeMapping)->pointer($pointer, 'int'));
            $composition = $resolver->resolve(new SchemaUse($schemas->get('Choice'), SchemaDirection::Output));

            $this->assertSame(['integer'], $composition->types);
            $this->assertSame([], $composition->groups);
            $this->assertCount(1, $composition->mapped);
            $this->assertSame($pointer, $composition->mapped[0]['source']->address->pointer);
            $policies->validate();
        }
    }

    public function testMutuallyRecursiveSingletonGroupsCollectEachBranchOnce(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'First' => ['type' => 'object', 'oneOf' => [['$ref' => '#/components/schemas/Second']]],
            'Second' => ['anyOf' => [['$ref' => '#/components/schemas/First']], 'properties' => ['id' => ['type' => 'integer']]],
        ]);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('First'), SchemaDirection::Output));

        $this->assertSame(['object'], $composition->types);
        $this->assertSame([], $composition->groups);
        $this->assertCount(4, $composition->branches);
        $this->assertCount(2, $composition->consumedGroups);
        $this->assertSame(['id'], array_keys((new ObjectNormalizer)->normalize($composition->branches, static fn () => false)->properties));
    }

    #[DataProvider('primaryWrappers')]
    public function testPrimaryIdentityFollowsOnlyTransparentNamingWrappers(array $wrapper, ?string $name, bool $mapped = false): void
    {
        $pointer = '/components/schemas/Container/properties/value';
        [$resolver, $schemas, , $sources] = $this->prepare([
            'Value' => ['type' => 'string'],
            'Alias' => ['$ref' => '#/components/schemas/Value'],
            'Container' => ['properties' => ['value' => $wrapper]],
        ], $mapped ? (new TypeMapping)->pointer($pointer, 'mixed') : null);
        $source = $schemas->get('Container')->get('properties')->get('value');
        $composition = $resolver->resolve(new SchemaUse($source, SchemaDirection::Output));

        $this->assertSame($name === null ? $pointer : '/components/schemas/' . $name, $composition->primary->address->pointer);
        $this->assertSame($source, $composition->use->source);
        $this->assertCount(1, $sources->documents());
    }

    /**
     * Separate named aliases from local facts, combinations and policy-owned values.
     */
    public static function primaryWrappers(): iterable
    {
        yield 'direct reference' => [['$ref' => '#/components/schemas/Value'], 'Value'];
        yield 'first named alias' => [['$ref' => '#/components/schemas/Alias'], 'Alias'];
        yield 'sole allOf' => [['description' => 'A value.', 'allOf' => [['$ref' => '#/components/schemas/Value']]], 'Value'];
        yield 'narrowing sibling' => [['$ref' => '#/components/schemas/Value', 'enum' => ['ready']], null];
        yield 'conversion hint' => [['$ref' => '#/components/schemas/Value', 'x-extensible-enum' => ['ready']], null];
        yield 'multiple conjuncts' => [['allOf' => [['$ref' => '#/components/schemas/Value'], ['type' => 'string']]], null];
        yield 'mapped occurrence' => [['$ref' => '#/components/schemas/Value'], null, true];
    }

    public function testNamedCaseKeepsPrimaryIdentityUnderEnclosingConstraints(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['type' => 'string'],
            'Restriction' => ['enum' => ['ready']],
        ]);
        $use = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, constraints: [$schemas->get('Restriction')]);
        $composition = $resolver->resolve($use);

        $this->assertSame($schemas->get('Value')->address->key(), $composition->primary->address->key());
        $this->assertSame($use, $composition->use);
        $this->assertCount(2, $composition->branches);
    }

    public function testRecursiveInlineReferencesKeepTheirUnnamedTargetIdentity(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Envelope' => ['properties' => ['value' => [
                'type' => 'object',
                'properties' => ['child' => ['$ref' => '#/components/schemas/Envelope/properties/value']],
            ]]],
        ]);
        $source = $schemas->get('Envelope')->get('properties')->get('value');
        $root = $resolver->resolve(new SchemaUse($source, SchemaDirection::Output));
        $child = $resolver->resolve(new SchemaUse($source->get('properties')->get('child'), SchemaDirection::Output));

        $this->assertSame($source->address->key(), $root->primary->address->key());
        $this->assertSame($root->primary->address->key(), $child->primary->address->key());
    }

    public function testSpecializationRetainsAnEnclosingExtensibleEnum(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['x-extensible-enum' => ['ready'], 'oneOf' => [['type' => 'string']]],
        ]);
        $root = $resolver->resolve(new SchemaUse($schemas->get('Value'), SchemaDirection::Output));
        $case = $resolver->specialize($root, $schemas->get('Value')->get('oneOf')->get(0));
        $composition = $resolver->resolve($case);
        $hints = array_values(array_filter(array_column($composition->branches, 'extensibleEnum')));

        $this->assertCount(1, $case->constraints);
        $this->assertCount(1, $hints);
        $this->assertSame(['ready'], $hints[0]->toNative());
    }

    #[DataProvider('objectFallbacks')]
    public function testNativeMembersDoNotRestoreReplacedFieldsOrClosedObjectRules(string $mapping, bool $closed): void
    {
        [$resolver, $schemas, $policies, $sources] = $this->prepare([
            'Base' => ['type' => 'object', 'properties' => ['id' => ['$ref' => 'unused.json']], 'additionalProperties' => false],
            'Extended' => ['allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                ['type' => 'object', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label'], 'additionalProperties' => ! $closed],
            ]],
        ], (new TypeMapping)->schema('Base', $mapping));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Extended'), SchemaDirection::Output));
        $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn () => false);

        $this->assertSame(['object'], $composition->types);
        $this->assertSame(['label'], array_keys($shape->properties));
        $this->assertSame(['label'], $shape->required);
        if ($closed) {
            $this->assertFalse($shape->additionalProperties);
        } else {
            $this->assertSame('/components/schemas/Extended/allOf/1/additionalProperties', $shape->additionalProperties[0]->address->pointer);
        }
        $this->assertSame([], $shape->excluded);
        $this->assertCount(1, $composition->mapped);
        $this->assertCount(1, $sources->documents());
        $policies->validate();
    }

    /**
     * Combine opaque member values with both open and closed enclosing shapes.
     */
    public static function objectFallbacks(): iterable
    {
        yield 'array with open sibling' => ['array', false];
        yield 'array with closed sibling' => ['array', true];
        yield 'mixed with open sibling' => ['mixed', false];
        yield 'mixed with closed sibling' => ['mixed', true];
    }

    #[DataProvider('mappedIntersections')]
    public function testCompositionUsesMappedKindsBeforeIntersection(array $base, string $mapping, array $sibling, ?array $expected): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Base' => $base,
            'Extended' => ['allOf' => [['$ref' => '#/components/schemas/Base'], $sibling]],
        ], (new TypeMapping)->schema('Base', $mapping));

        $this->assertSame($expected, $resolver->resolve(new SchemaUse($schemas->get('Extended'), SchemaDirection::Output))->types);
        $policies->validate();
    }

    /**
     * Preserve mapped primitive widening and nullable intersection semantics.
     */
    public static function mappedIntersections(): iterable
    {
        yield 'widened string' => [['type' => 'string'], 'int|string', ['type' => 'integer'], ['integer']];
        yield 'impossible primitive' => [['type' => 'string'], 'int|string', ['type' => 'boolean'], []];
        yield 'non-null sibling' => [['type' => ['integer', 'null']], 'string', ['type' => 'string'], ['string']];
        yield 'opaque narrowed by sibling' => [['type' => 'string'], 'mixed', ['type' => 'object'], ['object']];
    }

    public function testAllMappedObjectAliasRetainsItsNativeRepresentation(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Base' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            'Alias' => ['$ref' => '#/components/schemas/Base'],
        ], (new TypeMapping)->schema('Base', 'array'));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Alias'), SchemaDirection::Input));
        $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn () => false);

        $this->assertSame(['object'], $composition->types);
        $this->assertSame([], $shape->properties);
        $this->assertSame([], $shape->additionalProperties);
        $this->assertSame('array', $composition->mapped[0]['rule']->type);
    }

    public function testExternalAliasReusesTheAdapterAndDoesNotReadNestedReferences(): void
    {
        [$resolver, $schemas, $policies, $sources, , $external] = $this->prepare([
            'Base' => ['type' => 'object', 'properties' => ['child' => ['$ref' => 'unused.json']]],
            'Alias' => ['allOf' => [['$ref' => '#/components/schemas/Base'], ['$ref' => '#/components/schemas/Base']], 'title' => 'Alias'],
        ], (new TypeMapping)->schema('Base', $this->externalType()));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Alias'), SchemaDirection::Output));

        $this->assertSame(DateTimeImmutable::class, $external->resolve($composition->use->source, $composition->branches, $composition->mapped)->class);
        $this->assertCount(1, $composition->mapped);
        $this->assertCount(1, $sources->documents());
        $policies->validate();
    }

    public function testExternalMemberCannotAbsorbEnclosingProperties(): void
    {
        [$resolver, $schemas, , , , $external] = $this->prepare([
            'Base' => ['type' => 'object'],
            'Extended' => ['$ref' => '#/components/schemas/Base', 'properties' => ['label' => ['type' => 'string']]],
        ], (new TypeMapping)->schema('Base', $this->externalType()));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Extended'), SchemaDirection::Output));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('/Extended/properties');

        $external->resolve($composition->use->source, $composition->branches, $composition->mapped);
    }

    public function testExternalMemberAlreadyOwnsFieldsFromItsSourceAncestors(): void
    {
        [$resolver, $schemas, $policies, , , $external] = $this->prepare([
            'Pet' => ['type' => 'object', 'properties' => ['trace' => ['type' => 'string']], 'required' => ['trace']],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']], 'properties' => ['child' => ['$ref' => 'unused.json']]],
        ], (new TypeMapping)->schema('Dog', $this->externalType()));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Output, constraints: [$schemas->get('Pet')]));

        $this->assertSame(DateTimeImmutable::class, $external->resolve($composition->use->source, $composition->branches, $composition->mapped)->class);
        $this->assertSame(['object'], $composition->types);
        $policies->validate();
    }

    public function testRootOverrideCountsRootRulesWithoutReachingMemberPolicies(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Base' => ['type' => 'string'],
            'Alias' => ['$ref' => '#/components/schemas/Base'],
        ], (new TypeMapping)->schema('Alias', 'string')->schema('Base', 'string'));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Alias'), SchemaDirection::Output, type: 'mixed'));

        $this->assertNull($composition->types);
        $this->assertSame([], $composition->branches);
        $this->assertSame([], $composition->mapped);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('schema [Base]');
        $policies->validate();
    }

    public function testLegacyReferenceSiblingsDoNotSelectFormatPolicies(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Base' => ['type' => 'string'],
            'Alias' => ['$ref' => '#/components/schemas/Base', 'format' => 'integer-id'],
        ], (new TypeMapping)->format('integer-id', 'int'), '3.0.4');

        $this->assertSame(['string'], $resolver->resolve(new SchemaUse($schemas->get('Alias'), SchemaDirection::Input))->types);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('format [integer-id]');
        $policies->validate();
    }

    public function testBroadMappingCannotHideReferencedStructuralVocabulary(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Base' => ['type' => 'object', 'patternProperties' => ['^x-' => ['type' => 'string']]],
            'Alias' => ['$ref' => '#/components/schemas/Base', 'format' => 'opaque'],
        ], (new TypeMapping)->format('opaque', 'mixed'));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/Base/patternProperties');
        $resolver->resolve(new SchemaUse($schemas->get('Alias'), SchemaDirection::Input));
    }

    public function testExactOpaqueMappingDoesNotInterpretCustomTypes(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Value' => ['$schema' => 'https://example.com/custom', 'type' => 'custom-value'],
        ], (new TypeMapping)->schema('Value', 'string'));

        $this->assertSame(['string'], $resolver->resolve(new SchemaUse($schemas->get('Value'), SchemaDirection::Output))->types);
        $policies->validate();
    }

    public function testRecursiveAlternativesDoNotCacheEntryPointDependentResults(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Object' => ['type' => 'object', '$ref' => '#/components/schemas/Choice'],
            'Choice' => ['anyOf' => [['$ref' => '#/components/schemas/Object'], ['type' => 'string']]],
        ]);

        $this->assertSame(['object'], $resolver->resolve(new SchemaUse($schemas->get('Object'), SchemaDirection::Output))->types);
        $this->assertSame(['object', 'string'], $resolver->resolve(new SchemaUse($schemas->get('Choice'), SchemaDirection::Output))->types);
    }

    #[DataProvider('alternativeOrders')]
    public function testImpliedGroupsPreserveParentFieldsWithoutReadingSiblingFiles(bool $reverse): void
    {
        $members = [['$ref' => 'missing-cat.json'], ['$ref' => '#/components/schemas/Dog', 'description' => 'Dog case']];
        [$resolver, $schemas, , $sources] = $this->prepare([
            'Pet' => [
                'type' => 'object', 'properties' => ['trace' => ['type' => 'string']], 'required' => ['trace'],
                'oneOf' => $reverse ? array_reverse($members) : $members,
                'discriminator' => ['propertyName' => 'kind'],
            ],
            'Dog' => ['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/Pet']], 'properties' => ['name' => ['type' => 'string']]],
        ]);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Output));
        $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn () => false);

        $this->assertSame(['object'], $composition->types);
        $this->assertSame([], $composition->groups);
        $this->assertCount(1, $composition->consumedGroups);
        $this->assertCount(1, $composition->consumedGroups[0]->implied);
        $this->assertSame($schemas->get('Pet')->address->key(), $composition->consumedGroups[0]->schema->rawSource->address->key());
        $this->assertSame(['name', 'trace'], array_keys($shape->properties));
        $this->assertSame(['trace'], $shape->required);
        $this->assertCount(1, $sources->documents());
    }

    /**
     * Keep pruning independent of where the implied member appears.
     */
    public static function alternativeOrders(): array
    {
        return [[false], [true]];
    }

    public function testDiscardedAlternativeMappingsRemainStale(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']]],
            'Dog' => ['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/Pet']]],
            'Cat' => ['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]],
        ], (new TypeMapping)->schema('Cat', 'array'));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Input));

        $this->assertSame([], $composition->groups);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('schema [Cat]');
        $policies->validate();
    }

    public function testAnExactMappedWrapperIsNotImpliedByItsUnmappedReference(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Dog'], ['type' => 'integer']]],
            'Dog' => ['type' => 'object'],
        ], (new TypeMapping)->pointer('/components/schemas/Pet/oneOf/0', 'mixed'));
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Input, constraints: [$schemas->get('Pet')]));

        $this->assertSame(['object'], $composition->types);
        $this->assertCount(1, $composition->groups);
        $this->assertSame([], $composition->consumedGroups);
        $policies->validate();
    }

    public function testAReferenceWrapperWithOwnRequirementsIsNotTransparent(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Dog', 'required' => ['trace']], ['type' => 'integer']]],
            'Dog' => ['type' => 'object'],
        ]);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Input, constraints: [$schemas->get('Pet')]));

        $this->assertCount(1, $composition->groups);
        $this->assertSame([], $composition->consumedGroups);
    }

    #[DataProvider('alternativeOrders')]
    public function testMappedTrueItemsPreventWrapperImplication(bool $mapped): void
    {
        $types = new TypeMapping;

        if ($mapped) {
            $types->pointer('/components/schemas/Choice/oneOf/0/items', 'int');
        }

        [$resolver, $schemas, $policies] = $this->prepare([
            'Choice' => ['oneOf' => [['$ref' => '#/components/schemas/List', 'items' => true], ['type' => 'integer']]],
            'List' => ['type' => 'array'],
        ], $types);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('List'), SchemaDirection::Input, constraints: [$schemas->get('Choice')]));

        $this->assertCount($mapped ? 1 : 0, $composition->groups);
        $this->assertCount($mapped ? 0 : 1, $composition->consumedGroups);

        if ($mapped) {
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage('matches no eligible schema');
        }

        $policies->validate();
    }

    #[DataProvider('alternativeOrders')]
    public function testEnclosingTrueBagIsNeutralOnlyWithoutAChildMapping(bool $mapped): void
    {
        $types = (new TypeMapping)->schema('Base', $this->externalType());

        if ($mapped) {
            $types->pointer('/components/schemas/Extended/additionalProperties', 'int');
        }

        [$resolver, $schemas, $policies, , , $external] = $this->prepare([
            'Base' => ['type' => 'object'],
            'Extended' => ['allOf' => [['$ref' => '#/components/schemas/Base']], 'additionalProperties' => true],
        ], $types);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Extended'), SchemaDirection::Output));

        if ($mapped) {
            // Another selected value can make the rule eligible without changing its enclosing effect.
            $resolver->resolve(new SchemaUse($schemas->get('Extended')->get('additionalProperties'), SchemaDirection::Output));
            $policies->validate();
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage('/Extended/additionalProperties');
        }

        $this->assertSame(DateTimeImmutable::class, $external->resolve($composition->use->source, $composition->branches, $composition->mapped)->class);
    }

    public function testBooleanValuePositionsReachExactPoliciesAfterShapeReduction(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Object' => ['type' => 'object', 'properties' => ['value' => true], 'additionalProperties' => true],
            'List' => ['type' => 'array', 'prefixItems' => [true], 'items' => true],
        ], (new TypeMapping)
            ->pointer('/components/schemas/Object/properties/value', 'int')
            ->pointer('/components/schemas/Object/additionalProperties', 'string')
            ->pointer('/components/schemas/List/prefixItems/0', 'bool')
            ->pointer('/components/schemas/List/items', 'float'));
        $object = (new ObjectNormalizer)->normalize($resolver->resolve(new SchemaUse($schemas->get('Object'), SchemaDirection::Output))->branches, static fn () => false);
        $array = (new ArrayNormalizer)->normalize($resolver->resolve(new SchemaUse($schemas->get('List'), SchemaDirection::Output))->branches);

        foreach ([[$object->properties['value'], 'integer'], [$object->additionalProperties, 'string'], [$array->prefixItems[0], 'boolean'], [$array->items, 'number']] as [$targets, $kind]) {
            $this->assertCount(1, $targets);
            $this->assertSame([$kind], $resolver->resolve(new SchemaUse($targets[0], SchemaDirection::Output))->types);
        }

        $policies->validate();
    }

    #[DataProvider('impossibleMappings')]
    public function testFalseMappingsRequireAnAssertedSourcePatch(string $mapping, bool $local): void
    {
        $type = $mapping === 'external' ? $this->externalType() : $mapping;
        [$resolver, $schemas] = $this->prepare(['Value' => false], $local ? null : (new TypeMapping)->schema('Value', $type));
        $override = $local ? ($mapping === 'external' ? $type->freeze($this->packageLayout('Fixture\Sdk')) : $type) : null;

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('asserted patch');
        $resolver->resolve(new SchemaUse($schemas->get('Value'), SchemaDirection::Output, type: $override));
    }

    /**
     * Cover native and external mappings at global and response-local boundaries.
     */
    public static function impossibleMappings(): iterable
    {
        yield ['int', false];
        yield ['mixed', false];
        yield ['external', false];
        yield ['mixed', true];
        yield ['external', true];
    }

    #[DataProvider('forbiddenPositions')]
    public function testForbiddenChildRulesStayUnreachable(string $pointer): void
    {
        [$resolver, $schemas, $policies, $sources] = $this->prepare([
            'Object' => ['type' => 'object', 'properties' => ['secret' => false], 'additionalProperties' => false],
            'List' => ['type' => 'array', 'prefixItems' => [false, ['$ref' => 'unused.json']], 'items' => false],
        ], (new TypeMapping)->pointer($pointer, 'mixed'));
        $object = (new ObjectNormalizer)->normalize($resolver->resolve(new SchemaUse($schemas->get('Object'), SchemaDirection::Output))->branches, static fn () => false);
        $array = (new ArrayNormalizer)->normalize($resolver->resolve(new SchemaUse($schemas->get('List'), SchemaDirection::Output))->branches);

        $this->assertSame([], $object->properties);
        $this->assertSame(['secret'], $object->excluded);
        $this->assertFalse($object->additionalProperties);
        $this->assertSame([], $array->prefixItems);
        $this->assertFalse($array->items);
        $this->assertCount(1, $sources->documents());
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($pointer);
        $policies->validate();
    }

    /**
     * Keep forbidden positions and values beyond them outside policy reachability.
     */
    public static function forbiddenPositions(): iterable
    {
        yield ['/components/schemas/Object/properties/secret'];
        yield ['/components/schemas/Object/additionalProperties'];
        yield ['/components/schemas/List/prefixItems/0'];
        yield ['/components/schemas/List/prefixItems/1'];
        yield ['/components/schemas/List/items'];
    }

    public function testOpaqueAlternativesDoNotNeedInterpretationForAnImpliedGroup(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Pet' => ['oneOf' => [['$ref' => '#/components/schemas/Custom'], ['$ref' => '#/components/schemas/Dog']]],
            'Dog' => ['type' => 'object'],
            'Custom' => ['$schema' => 'https://example.com/custom', 'type' => 'provider-object'],
        ]);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Dog'), SchemaDirection::Input, constraints: [$schemas->get('Pet')]));

        $this->assertSame(['object'], $composition->types);
        $this->assertSame([], $composition->groups);
    }

    public function testConjunctionImplicationRequiresEveryWrapperMember(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Pet' => ['anyOf' => [['allOf' => [['$ref' => '#/components/schemas/Dog'], ['$ref' => '#/components/schemas/Extra']]], ['type' => 'integer']]],
            'Dog' => ['type' => 'object'],
            'Extra' => ['type' => 'object', 'properties' => ['trace' => ['type' => 'string']]],
        ]);
        $partial = new SchemaUse($schemas->get('Dog'), SchemaDirection::Input, constraints: [$schemas->get('Pet')]);
        $complete = new SchemaUse($schemas->get('Dog'), SchemaDirection::Input, constraints: [$schemas->get('Pet'), $schemas->get('Extra')]);

        $this->assertCount(1, $resolver->resolve($partial)->groups);
        $composition = $resolver->resolve($complete);
        $this->assertSame([], $composition->groups);
        $this->assertCount(1, $composition->consumedGroups);
        $this->assertCount(1, $resolver->resolve($partial)->groups);
    }

    public function testAdditionalValueConstraintsDoNotChangeTheCachedStandaloneUse(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['type' => ['integer', 'string', 'null']],
            'Integer' => ['type' => 'integer'],
            'Boolean' => ['type' => 'boolean'],
        ]);
        $source = $schemas->get('Value');
        $narrowed = new SchemaUse($source, SchemaDirection::Output, constraints: [$schemas->get('Integer')]);
        $impossible = new SchemaUse($source, SchemaDirection::Output, constraints: [$schemas->get('Boolean')]);

        $this->assertSame(['integer'], $resolver->resolve($narrowed)->types);
        $this->assertSame([], $resolver->resolve($impossible)->types);
        $this->assertSame(['integer', 'null', 'string'], $resolver->resolve(new SchemaUse($source, SchemaDirection::Output))->types);
    }

    public function testCachedMemberKindsIncludeTheOtherEnclosingGroups(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => [
                'anyOf' => [['type' => 'integer'], ['type' => 'string'], ['type' => 'boolean']],
                'oneOf' => [['type' => 'string'], ['type' => 'boolean']],
            ],
        ]);
        $composition = $resolver->resolve(new SchemaUse($schemas->get('Value'), SchemaDirection::Output));
        $this->assertSame(['boolean', 'string'], $composition->types);

        foreach ($composition->groups as $group) {
            foreach ($group->members as $member) {
                $expected = SchemaTypes::intersect($composition->types, $resolver->rootTypes($member));
                $this->assertSame($expected, $resolver->resolve($resolver->specialize($composition, $member))->types);
            }
        }
    }

    public function testSharedConjunctiveTargetsAreRetainedOnceAcrossValueConstraints(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Base' => ['type' => 'object'],
            'First' => ['$ref' => '#/components/schemas/Base'],
            'Second' => ['$ref' => '#/components/schemas/Base', 'properties' => ['name' => ['type' => 'string']]],
        ], (new TypeMapping)->schema('Base', 'array'));
        $use = new SchemaUse($schemas->get('First'), SchemaDirection::Input, constraints: [$schemas->get('Second')]);
        $composition = $resolver->resolve($use);
        $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn () => false);

        $this->assertCount(1, $composition->mapped);
        $this->assertSame(['name'], array_keys($shape->properties));
        $this->assertSame([], $shape->additionalProperties);
        $policies->validate();
    }

    public function testLocalOverrideUsesTheWholeValueShapeAndCountsDirectSupersededRules(): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Value' => (object) [],
            'Object' => ['type' => 'object'],
        ], (new TypeMapping)->schema('Value', 'string')->schema('Object', 'mixed'));
        $use = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, type: 'array', constraints: [$schemas->get('Object')]);
        $composition = $resolver->resolve($use);

        $this->assertSame(['object'], $composition->types);
        $this->assertSame([], $composition->branches);
        $this->assertSame([], $composition->mapped);
        $policies->validate();
    }

    #[DataProvider('sharedCompositionKinds')]
    public function testSharedGraphsKeepReferenceVisitsBounded(string $kind): void
    {
        $definitions = ['Leaf' => ['type' => 'string']];
        $previous = 'Leaf';
        $depth = 20;

        for ($index = 0; $index < $depth; ++$index) {
            $reference = ['$ref' => '#/components/schemas/' . $previous];
            $previous = 'Layer' . $index;
            $definitions[$previous] = [$kind => [$reference, $reference]];
        }

        [$resolver, $schemas, , , $references] = $this->prepare($definitions);
        $use = new SchemaUse($schemas->get($previous), SchemaDirection::Output);
        $first = $resolver->resolve($use);

        $this->assertSame(['string'], $first->types);
        $this->assertLessThanOrEqual(4 * $depth, $references->calls);
        $this->assertSame($first->types, $resolver->resolve($use)->types);
    }

    /**
     * Exercise both shared conjunction closure and shared union alternatives.
     */
    public static function sharedCompositionKinds(): iterable
    {
        yield 'allOf' => ['allOf'];
        yield 'anyOf' => ['anyOf'];
    }

    /**
     * Supply native reflection metadata without running the adapter.
     */
    private function externalType(): ExternalType
    {
        return ExternalType::make(DateTimeImmutable::class)
            ->hydrateUsing(DateTimeImmutable::class, 'createFromTimestamp')
            ->serializeUsing('getTimestamp');
    }

    /**
     * Resolve real source files using frozen policies and ordinary local references.
     */
    private function prepare(array $schemas, ?TypeMapping $mapping = null, string $version = '3.1.2'): array
    {
        $document = ['openapi' => $version, 'components' => ['schemas' => $schemas]];
        $this->writeDocument('api.json', $document);
        $definition = $this->tempDir . '/sdk.php';
        $configuration = OpenApiSource::file('api.json')->key('service')->freeze($definition);
        $sources = new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader));
        $references = new CompositionCountingReferences($sources, new SourceStructure);
        $schemaResolver = new SchemaResolver($references, new SchemaNormalizer);
        $ancestry = new SchemaAncestry($references, $schemaResolver);
        $policies = new TypeSelector(($mapping ?? new TypeMapping)->freeze($this->packageLayout('Fixture\Sdk'), ['service' => $configuration]));

        return [
            new SchemaCompositionResolver($references, $schemaResolver, $policies, new TypeResolver, $ancestry),
            $references->entry()->get('components')->get('schemas'),
            $policies,
            $sources,
            $references,
            new ExternalCompositionResolver($ancestry, $policies, $references),
        ];
    }
}

class CompositionCountingReferences extends ReferenceResolver
{
    public int $calls = 0;

    /**
     * Count real reference resolutions without replacing their behavior.
     */
    public function resolve(SourceTarget $reference, ReferenceKind $kind): SourceTarget
    {
        ++$this->calls;

        return parent::resolve($reference, $kind);
    }
}
