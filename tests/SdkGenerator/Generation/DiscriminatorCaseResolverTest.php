<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\DiscriminatorCaseResolver;
use Hypervel\SdkGenerator\Generation\DiscriminatorResolver;
use Hypervel\SdkGenerator\Generation\ExternalCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Support\Collection;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class DiscriminatorCaseResolverTest extends TestCase
{
    public function testExplicitExternalMappingsSelectTheRequestedSubtree(): void
    {
        $this->writeDocument('animals.json', [
            'Base' => [
                'type' => 'object', 'properties' => ['kind' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                    'dog' => '#/Dog', 'puppy' => '#/Puppy', 'cat' => '#/Cat',
                ]],
            ],
            'Dog' => ['allOf' => [['$ref' => '#/Base']]],
            'Puppy' => ['allOf' => [['$ref' => '#/Dog']]],
            'Cat' => ['allOf' => [['$ref' => '#/Base']]],
            'Envelope' => ['properties' => ['value' => ['allOf' => [
                ['$ref' => '#/Dog'], ['properties' => ['trace' => ['type' => 'string']], 'required' => ['trace']],
            ]]]],
        ]);
        [$resolver, $declarations, , , $compositions, , , , $references] = $this->prepare();

        foreach (['Base' => [[], ['cat', 'dog', 'puppy']], 'Dog' => [['dog'], ['puppy']], 'Puppy' => [['puppy'], []]] as $name => [$tags, $children]) {
            $target = $references->resolveUri('animals.json#/' . $name, $references->entry(), ReferenceKind::Schema);
            $use = new SchemaUse($target, SchemaDirection::Input);
            $result = $resolver->resolve($compositions->resolve($use), $declarations)[0];

            $this->assertSame('/' . $name, $result->root->address->pointer);
            $this->assertSame($tags, $result->concreteTags);
            $this->assertSame($children, array_keys($result->cases));

            foreach ($result->cases as $case) {
                $this->assertNotSame($use->key(), $case->key());
            }
        }

        $target = $references->resolveUri('animals.json#/Envelope/properties/value', $references->entry(), ReferenceKind::Schema);
        $result = $resolver->resolve($compositions->resolve(new SchemaUse($target, SchemaDirection::Input)), $declarations)[0];
        $this->assertSame('/Dog', $result->root->address->pointer);
        $this->assertSame(['puppy'], array_keys($result->cases));
        $shape = (new ObjectNormalizer)->normalize($compositions->resolve($result->cases['puppy'])->branches, static fn () => false);
        $this->assertArrayHasKey('trace', $shape->properties);
        $this->assertContains('trace', $shape->required);
    }

    #[DataProvider('singletonDiscriminators')]
    public function testSingletonDiscriminatorsRetainTagRequirementsAndRejectUnlistedMappings(bool $configured, bool $invalid): void
    {
        $mapping = ['only' => 'Record'];

        if ($invalid) {
            $mapping['other'] = 'Other';
        }

        $choice = ['oneOf' => [['$ref' => '#/components/schemas/Record']]];

        if (! $configured) {
            $choice['discriminator'] = ['propertyName' => 'kind', 'mapping' => $mapping];
        }

        [$resolver, $declarations, , $targets, $compositions, , $policies] = $this->prepare([
            'Choice' => $choice,
            'Record' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
            'Other' => ['type' => 'object'],
        ], types: $configured ? (new TypeMapping)->discriminator('Choice', 'kind', $mapping) : null);
        $composition = $compositions->resolve(new SchemaUse($targets->get('Choice'), SchemaDirection::Output));

        if ($invalid) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('other');
        }

        $result = $resolver->resolve($composition, $declarations)[0];
        $this->assertSame([], $composition->groups);
        $this->assertSame('oneOf', $result->requirement->group);
        $this->assertSame('kind', $result->requirement->property);
        $this->assertSame(['Record', 'only'], $result->requirement->tags);
        $policies->validate();
    }

    /**
     * Keep source and configured discriminators on the same singleton contract.
     */
    public static function singletonDiscriminators(): iterable
    {
        yield 'source' => [false, false];
        yield 'configured' => [true, false];
        yield 'invalid source mapping' => [false, true];
        yield 'invalid configured mapping' => [true, true];
    }

    #[DataProvider('hierarchyRoots')]
    public function testInheritedDispatchKeepsTheConcreteCaseAndOnlyItsSubtree(string $name, array $expected): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare();
        $root = $targets->get($name);
        $owner = $targets->get('Pet');
        $composition = $compositions->resolve(new SchemaUse($root, SchemaDirection::Output));
        $result = $resolver->resolve($composition, $declarations)[0];

        $this->assertSame([$name], $result->concreteTags);
        $this->assertSame($root->address->key(), $result->root->address->key());
        $this->assertSame([$name], $result->requirement->tags);
        $this->assertSame($owner->address->key(), $result->requirement->owner->address->key());
        $this->assertNull($result->requirement->group);
        $this->assertSame($expected, array_keys($result->cases));

        foreach ($result->cases as $tag => $case) {
            $this->assertSame($targets->get($tag)->address->key(), $case->source->address->key());
            $this->assertSame([], $case->constraints);
            $this->assertSame(SchemaDirection::Output, $case->direction);
        }
    }

    /**
     * Cover each depth without re-entering the same root as another case.
     */
    public static function hierarchyRoots(): array
    {
        return [
            ['Pet', ['Cat', 'Dog', 'Newborn', 'Puppy']],
            ['Dog', ['Newborn', 'Puppy']],
            ['Puppy', ['Newborn']],
            ['Newborn', []],
        ];
    }

    public function testReferenceRootAcceptsTheTargetTagAndKeepsItsOwnFieldsOnDescendants(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'RestrictedDog' => [
                '$ref' => '#/components/schemas/Dog',
                'required' => ['trace'],
                'properties' => ['trace' => ['type' => 'string']],
            ],
        ]);
        $root = $targets->get('RestrictedDog');
        $owner = $targets->get('Pet');
        $declaration = $declarations->resolve($schemas->resolve($owner), 'Pet');
        $result = $resolver->inherited($compositions->resolve(new SchemaUse($root, SchemaDirection::Input)), $root, $owner, $declaration);

        $this->assertSame(['Dog', 'RestrictedDog'], $result->concreteTags);
        $this->assertSame(['Dog', 'RestrictedDog'], $result->requirement->tags);
        $this->assertSame(['Newborn', 'Puppy'], array_keys($result->cases));

        foreach ($result->cases as $case) {
            $composition = $compositions->resolve($case);
            $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn (): bool => false);
            $this->assertArrayHasKey('trace', $shape->properties);
            $this->assertContains('trace', $shape->required);
            $this->assertContains('kind', $shape->required);
        }
    }

    public function testAnonymousEnclosingConstraintsSurviveOnEveryDescendant(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Envelope' => ['allOf' => [
                ['$ref' => '#/components/schemas/Dog'],
                ['required' => ['trace'], 'properties' => ['trace' => ['type' => 'string']]],
            ]],
        ]);
        $root = $targets->get('Dog');
        $owner = $targets->get('Pet');
        $use = new SchemaUse($targets->get('Envelope'), SchemaDirection::Output);
        $declaration = $declarations->resolve($schemas->resolve($owner), 'Pet');
        $result = $resolver->inherited($compositions->resolve($use), $root, $owner, $declaration);

        foreach (['Newborn', 'Puppy'] as $tag) {
            $composition = $compositions->resolve($result->cases[$tag]);
            $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn (): bool => false);
            $this->assertArrayHasKey('trace', $shape->properties);
            $this->assertContains('trace', $shape->required);
        }
    }

    public function testExplicitMappingsOverrideNamesBeforeSubtreeFiltering(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare(mapping: [
            'dog' => 'Dog',
            '200' => 'Puppy',
            'Dog' => 'Cat',
        ]);
        $root = $targets->get('Dog');
        $owner = $targets->get('Pet');
        $declaration = $declarations->resolve($schemas->resolve($owner), 'Pet');
        $result = $resolver->inherited($compositions->resolve(new SchemaUse($root, SchemaDirection::Output)), $root, $owner, $declaration);

        $this->assertSame(['dog'], $result->concreteTags);
        $this->assertSame([200, 'Newborn', 'Puppy'], array_keys($result->cases));
        $this->assertSame($result->cases['Puppy'], $result->cases[200]);
    }

    public function testAnonymousInheritedUseRetainsItsConcreteRootIndependentlyOfTheOwner(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Envelope' => ['properties' => ['value' => ['allOf' => [
                ['$ref' => '#/components/schemas/Dog'],
                ['properties' => ['trace' => ['type' => 'string']]],
            ]]]],
        ]);
        $source = $targets->get('Envelope')->get('properties')->get('value');
        $composition = $compositions->resolve(new SchemaUse($source, SchemaDirection::Output));
        $cases = $resolver->resolve($composition, $declarations)[0];

        $this->assertSame($source->address->key(), $composition->primary->address->key());
        $this->assertSame($targets->get('Dog')->address->key(), $cases->root->address->key());
        $this->assertSame($targets->get('Pet')->address->key(), $cases->owner->address->key());
    }

    public function testMappingAnUnrelatedSchemaReportsTheMappingEntry(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare(
            ['Unrelated' => ['type' => 'object']],
            ['a/b' => 'Unrelated'],
        );
        $root = $targets->get('Pet');
        $declaration = $declarations->resolve($schemas->resolve($root), 'Pet');

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Pet/discriminator/mapping/a~1b');
        $resolver->inherited($compositions->resolve(new SchemaUse($root, SchemaDirection::Output)), $root, $root, $declaration);
    }

    public function testExplicitCasesAcceptAllAliasNamesAndRetainTheOriginalAlternative(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'DogAlias' => ['$ref' => '#/components/schemas/Dog'],
            'Result' => [
                'oneOf' => [['$ref' => '#/components/schemas/DogAlias'], ['$ref' => '#/components/schemas/Cat']],
                'required' => ['trace'],
                'properties' => ['trace' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['dog' => 'Dog']],
            ],
        ]);
        $root = $targets->get('Result');
        $schema = $schemas->resolve($root);
        $result = $resolver->explicit(
            $compositions->resolve(new SchemaUse($root, SchemaDirection::Output)),
            new SchemaGroup($schema, 'oneOf', $schema->composition['oneOf']),
            $declarations->resolve($schema, 'Result'),
        );

        $this->assertSame(['Cat', 'Dog', 'DogAlias', 'dog'], array_keys($result->cases));
        $this->assertNull($result->requirement);
        $this->assertNull($result->root);
        $this->assertSame($result->cases['Dog'], $result->cases['DogAlias']);
        $this->assertSame($result->cases['Dog'], $result->cases['dog']);
        $this->assertSame($root->get('oneOf')->get(0)->address->key(), $result->cases['Dog']->source->address->key());
        $composition = $compositions->resolve($result->cases['Dog']);
        $shape = (new ObjectNormalizer)->normalize($composition->branches, static fn (): bool => false);
        $this->assertContains('trace', $shape->required);
    }

    #[DataProvider('distinctAlternatives')]
    public function testMappingCannotBypassFactsOrPolicies(array $alias, ?TypeMapping $types): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'DogAlias' => $alias,
            'Result' => [
                'oneOf' => [['$ref' => '#/components/schemas/DogAlias']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['dog' => 'Dog']],
            ],
        ], types: $types);
        $root = $targets->get('Result');
        $schema = $schemas->resolve($root);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Result/discriminator/mapping/dog');
        $resolver->explicit(
            $compositions->resolve(new SchemaUse($root, SchemaDirection::Output)),
            new SchemaGroup($schema, 'oneOf', $schema->composition['oneOf']),
            $declarations->resolve($schema, 'Result'),
        );
    }

    /**
     * Keep narrowed references, conjunctions and mapped aliases distinct.
     */
    public static function distinctAlternatives(): array
    {
        return [
            [['$ref' => '#/components/schemas/Dog', 'required' => ['trace']], null],
            [['allOf' => [['$ref' => '#/components/schemas/Dog']]], null],
            [['$ref' => '#/components/schemas/Dog'], (new TypeMapping)->schema('DogAlias', 'mixed')],
        ];
    }

    #[DataProvider('inlineMappings')]
    public function testInlineAlternativesNeedExplicitPointerMappings(bool $mapped): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Result' => [
                'oneOf' => [['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => (object) ($mapped ? ['inline' => '#/components/schemas/Result/oneOf/0'] : [])],
            ],
        ]);
        $root = $targets->get('Result');
        $schema = $schemas->resolve($root);

        if (! $mapped) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('no discriminator value');
        }

        $result = $resolver->explicit(
            $compositions->resolve(new SchemaUse($root, SchemaDirection::Input)),
            new SchemaGroup($schema, 'oneOf', $schema->composition['oneOf']),
            $declarations->resolve($schema, 'Result'),
        );
        $this->assertSame(['inline'], array_keys($result->cases));
    }

    /**
     * Cover the missing-name diagnostic and its explicit resolution.
     */
    public static function inlineMappings(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('inlineMappings')]
    public function testExplicitMappingResolvesASharedImplicitName(bool $mapped): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'DogAlias' => ['$ref' => '#/components/schemas/Dog'],
            'Result' => [
                'anyOf' => [['$ref' => '#/components/schemas/DogAlias'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => (object) ($mapped ? ['Dog' => '#/components/schemas/Result/anyOf/1'] : [])],
            ],
        ]);
        $root = $targets->get('Result');
        $schema = $schemas->resolve($root);

        if (! $mapped) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('Discriminator value [Dog]');
        }

        $result = $resolver->explicit(
            $compositions->resolve(new SchemaUse($root, SchemaDirection::Output)),
            new SchemaGroup($schema, 'anyOf', $schema->composition['anyOf']),
            $declarations->resolve($schema, 'Result'),
        );

        $this->assertSame(['Dog', 'DogAlias'], array_keys($result->cases));
        $this->assertSame($root->get('anyOf')->get(0)->address->key(), $result->cases['DogAlias']->source->address->key());
        $this->assertSame($root->get('anyOf')->get(1)->address->key(), $result->cases['Dog']->source->address->key());
    }

    public function testConsumedGroupsDoNotLoadDiscardedAlternativeReferences(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Pet' => [
                'oneOf' => [['$ref' => '#/components/schemas/Dog'], ['$ref' => 'unused.yaml']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['dog' => 'Dog']],
            ],
        ]);
        $use = new SchemaUse($targets->get('Dog'), SchemaDirection::Output);
        $composition = $compositions->resolve($use);
        $this->assertSame([], $composition->groups);
        $this->assertCount(1, $composition->consumedGroups);
        $result = $resolver->explicit(
            $composition,
            $composition->consumedGroups[0],
            $declarations->resolve($schemas->resolve($targets->get('Pet')), 'Pet'),
        );

        $this->assertSame(['Dog', 'dog'], array_keys($result->cases));
        $this->assertSame(['Dog', 'dog'], $result->requirement->tags);
        $this->assertSame('kind', $result->requirement->property);
        $this->assertSame('oneOf', $result->requirement->group);
        $this->assertSame([], $result->cases['Dog']->constraints);
    }

    #[DataProvider('inlineMappings')]
    public function testExternalValidationRunsAfterTheEnclosingTagRequirement(bool $extraField): void
    {
        $union = [
            'oneOf' => [['$ref' => '#/components/schemas/Dog']],
            'required' => ['kind'],
            'properties' => ['kind' => ['type' => 'string']],
            'discriminator' => ['propertyName' => 'kind'],
        ];

        if ($extraField) {
            $union['properties']['trace'] = ['type' => 'string'];
        }

        [$resolver, $declarations, $schemas, $targets, $compositions, $external] = $this->prepare([
            'Dog' => ['type' => 'object', 'properties' => ['child' => ['$ref' => 'unused.yaml']]],
            'Result' => $union,
        ], types: (new TypeMapping)->schema('Dog', $this->externalType()));
        $root = $targets->get('Result');
        $schema = $schemas->resolve($root);
        $declaration = $declarations->resolve($schema, 'Result');
        $dispatch = $resolver->explicit(
            $compositions->resolve(new SchemaUse($root, SchemaDirection::Output)),
            new SchemaGroup($schema, 'oneOf', $schema->composition['oneOf']),
            $declaration,
        );
        $use = $dispatch->cases['Dog'];
        $composition = $compositions->resolve($use);
        $case = $resolver->resolve($composition, $declarations)[0];
        $this->assertSame(['Dog'], $case->requirement->tags);

        if ($extraField) {
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage('/Result/properties/trace');
        }

        $mapping = $external->resolve($use->source, $composition->branches, $composition->mapped, [$case->requirement]);
        $this->assertSame(Collection::class, $mapping->class);
    }

    public function testAStandaloneMappedRootDoesNotDiscoverAncestorDiscriminatorsOrDescendants(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions, $external, $policies, $sources] = $this->prepare([
            'Dog' => [
                'allOf' => [['$ref' => '#/components/schemas/Pet']],
                'discriminator' => ['propertyName' => 'breed'],
                'properties' => ['child' => ['$ref' => 'unused.yaml']],
            ],
            'Unused' => ['type' => 42],
        ], types: (new TypeMapping)
            ->schema('Dog', $this->externalType())
            ->discriminator('Pet', 'kind'));
        $use = new SchemaUse($targets->get('Dog'), SchemaDirection::Output);
        $composition = $compositions->resolve($use);
        $this->assertSame([], $resolver->resolve($composition, $declarations));
        $mapping = $external->resolve($use->source, $composition->branches, $composition->mapped);

        $this->assertSame(Collection::class, $mapping->class);
        $this->assertSame([], $composition->branches);
        $this->assertSame([], $composition->groups);
        $this->assertSame([], $composition->consumedGroups);
        $this->assertCount(1, $sources->documents());
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('discriminator [Pet]');
        $policies->validate();
    }

    public function testNestedAllOfDispatchSelectsTheNewOwnerAndReusesItsConcreteDescendant(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Dog' => [
                'allOf' => [['$ref' => '#/components/schemas/Pet']],
                'required' => ['breed'],
                'properties' => ['breed' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'breed', 'mapping' => ['lab' => 'Labrador']],
            ],
            'Labrador' => ['allOf' => [['$ref' => '#/components/schemas/Dog']]],
        ], mapping: ['dog' => 'Dog']);
        $pet = $resolver->resolve($compositions->resolve(new SchemaUse($targets->get('Pet'), SchemaDirection::Output)), $declarations)[0];
        $dog = $resolver->resolve($compositions->resolve($pet->cases['dog']), $declarations)[0];
        $labrador = $resolver->resolve($compositions->resolve($dog->cases['lab']), $declarations)[0];

        $this->assertSame($targets->get('Pet')->address->key(), $pet->owner->address->key());
        $this->assertSame($targets->get('Dog')->address->key(), $dog->owner->address->key());
        $this->assertSame($dog->owner->address->key(), $labrador->owner->address->key());
        $this->assertSame('breed', $dog->requirement->property);
        $this->assertSame(['Labrador', 'lab'], $labrador->concreteTags);
        $this->assertSame([], $labrador->cases);
        $this->assertSame($pet->cases['Labrador']->key(), $dog->cases['lab']->key());
    }

    public function testSupersededAllOfMappingTargetsAreNotLoaded(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'Dog' => [
                'allOf' => [['$ref' => '#/components/schemas/Pet']],
                'discriminator' => ['propertyName' => 'breed'],
            ],
        ], mapping: ['unused' => 'unused.yaml']);
        $result = $resolver->resolve($compositions->resolve(new SchemaUse($targets->get('Dog'), SchemaDirection::Output)), $declarations);

        $this->assertCount(1, $result);
        $this->assertSame('breed', $result[0]->discriminator->property);
    }

    public function testCyclicDiscriminatorOwnersFailBeforeDispatch(): void
    {
        [$resolver, $declarations, $schemas, $targets, $compositions] = $this->prepare([
            'First' => ['allOf' => [['$ref' => '#/components/schemas/Second']], 'discriminator' => ['propertyName' => 'kind']],
            'Second' => ['allOf' => [['$ref' => '#/components/schemas/First']], 'discriminator' => ['propertyName' => 'breed']],
        ]);
        $composition = $compositions->resolve(new SchemaUse($targets->get('First'), SchemaDirection::Output));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('No unique most-specific schema');
        $resolver->resolve($composition, $declarations);
    }

    /**
     * Use a real object adapter whose reflection contracts accept JSON object values.
     */
    private function externalType(): ExternalType
    {
        return ExternalType::make(Collection::class)
            ->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')
            ->serializeUsing('all');
    }

    /**
     * Build shared real resolvers and a four-level provider hierarchy.
     */
    private function prepare(array $extra = [], array $mapping = [], ?TypeMapping $types = null): array
    {
        $hierarchy = [
            'Pet' => [
                'type' => 'object',
                'required' => ['kind'],
                'properties' => ['kind' => ['type' => 'string']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => (object) $mapping],
            ],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
            'Puppy' => ['allOf' => [['$ref' => '#/components/schemas/Dog']]],
            'Newborn' => ['allOf' => [['$ref' => '#/components/schemas/Puppy']]],
            'Cat' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
            ...$extra,
        ];
        [$references, $sources] = $this->loadReferences([
            'openapi' => '3.1.2', 'components' => ['schemas' => $hierarchy],
        ], OpenApiSource::file('api.json'));
        $configuration = $sources->configuration;
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $ancestry = new SchemaAncestry($references, $schemas);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(requirements: ['hypervel/collections' => '^0.4']), [$configuration->entry->source => $configuration]));
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, new TypeResolver, $ancestry);

        return [
            new DiscriminatorCaseResolver($ancestry, $references->registry(), $policies, $compositions),
            new DiscriminatorResolver($references, new DiscriminatorNormalizer, $policies),
            $schemas,
            $references->entry()->get('components')->get('schemas'),
            $compositions,
            new ExternalCompositionResolver($ancestry, $policies, $references),
            $policies,
            $sources,
            $references,
        ];
    }
}
