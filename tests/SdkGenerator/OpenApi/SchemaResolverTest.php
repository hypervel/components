<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaGroup;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_unique;
use function array_values;
use function str_ends_with;

class SchemaResolverTest extends TestCase
{
    #[DataProvider('inferredShapes')]
    public function testSourceProbesShareHintsWithoutChangingDeclaredKinds(array $schema, ?array $expected): void
    {
        [$resolver, $schemas] = $this->prepare(['Value' => $schema]);
        $source = $schemas->get('Value');
        $declared = $resolver->outerTypes($source);

        foreach ([false, true] as $outer) {
            [, $types] = $resolver->probe([$source], outer: $outer);
            $this->assertSame($expected, $types);
            $this->assertSame($declared, $resolver->outerTypes($source));
        }
    }

    /**
     * Distinguish useful container hints from neutral constraints and unresolved alternatives.
     */
    public static function inferredShapes(): iterable
    {
        yield 'properties' => [['properties' => ['id' => ['type' => 'integer']]], ['object']];
        yield 'typed bag' => [['additionalProperties' => ['type' => 'string']], ['object']];
        yield 'closed object' => [['additionalProperties' => false], ['object']];
        yield 'items' => [['items' => ['type' => 'string']], ['array']];
        yield 'tuple' => [['prefixItems' => [['type' => 'integer']]], ['array']];
        yield 'empty array' => [['items' => false], ['array']];
        yield 'both shapes' => [['properties' => ['id' => true], 'items' => ['type' => 'string']], ['array', 'object']];
        yield 'true is neutral' => [['items' => true, 'additionalProperties' => true], null];
        yield 'required is neutral' => [['required' => ['id']], null];
        yield 'enum owns kinds' => [['enum' => ['a'], 'properties' => ['unused' => ['$ref' => 'missing.json']]], null];
        yield 'const suppresses hints' => [['const' => 'a', 'items' => ['$ref' => 'missing.json']], null];
        yield 'unresolved enum alternatives' => [['properties' => ['unused' => ['$ref' => 'missing.json']], 'anyOf' => [['enum' => ['a']], ['enum' => ['b']]]], null];
        yield 'declared nullable conjunction' => [['allOf' => [['type' => ['object', 'null']], ['properties' => ['id' => true]]]], ['null', 'object']];
        yield 'presence group' => [['properties' => ['id' => true], 'anyOf' => [['required' => ['id']], ['required' => ['name']]]], ['object']];
    }

    public function testOuterProbeDoesNotNormalizeMappedChildMetadata(): void
    {
        [$resolver, $schemas, $sources] = $this->prepare(['Value' => [
            'properties' => ['value' => ['$ref' => 'missing.json']],
            'title' => false, 'format' => [], 'minimum' => 'adapter-owned',
        ]]);

        [$branches, $types] = $resolver->probe([$schemas->get('Value')], outer: true);

        $this->assertSame(['object'], $types);
        $this->assertSame([], array_values($branches)[0]->properties);
        $this->assertCount(1, $sources->documents());
    }

    public function testInferredLegacyKindsRetainNullabilityAndIgnoreReferenceSiblings(): void
    {
        foreach (['2.0' => 'x-nullable', '3.0.4' => 'nullable'] as $version => $nullable) {
            $prefix = $version === '2.0' ? '#/definitions/' : '#/components/schemas/';
            [$resolver, $schemas] = $this->prepare([
                'Value' => ['properties' => ['id' => ['type' => 'integer']], $nullable => true],
                'Alias' => ['$ref' => $prefix . 'Value', 'enum' => ['ignored'], 'items' => ['type' => 'string']],
            ], $version);

            [, $types] = $resolver->probe([$schemas->get('Alias')], outer: true);

            $this->assertSame(['null', 'object'], $types);
            $this->assertNull($resolver->outerTypes($schemas->get('Alias')));
        }
    }

    public function testFullProbeReturnsPresenceGroupsWithoutMakingOuterProbesTraverseAlternatives(): void
    {
        [$resolver, $schemas, $sources] = $this->prepare([
            'Full' => ['type' => 'object', 'anyOf' => [
                ['required' => ['id', 'name']], ['required' => ['id', 'label']],
            ]],
            'Outer' => ['type' => 'object', 'anyOf' => [['$ref' => 'missing.json'], ['type' => 'object']]],
        ]);
        [, $types, $groups] = $resolver->probe([$schemas->get('Full')]);
        $group = array_values($groups)[0][0];
        $this->assertSame(['object'], $types);
        $this->assertSame(['id'], \array_keys($group->required()));
        $this->assertCount(2, $group->alternatives);

        [, $types, $groups] = $resolver->probe([$schemas->get('Outer')], outer: true);
        $this->assertSame(['object'], $types);
        $this->assertSame([], $groups);
        $this->assertCount(1, $sources->documents());
    }

    public function testSingletonGroupsPreserveMandatoryShapesAndDirection(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['oneOf' => [['anyOf' => [['$ref' => '#/components/schemas/Row']]]]],
            'Row' => ['type' => 'object', 'readOnly' => true, 'properties' => ['id' => ['type' => 'integer']]],
            'Rows' => ['anyOf' => [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Value']]]],
        ]);

        foreach ([false, true] as $outer) {
            foreach (['Value' => 'object', 'Rows' => 'array'] as $name => $kind) {
                [, $types, $groups] = $resolver->probe([$schemas->get($name)], outer: $outer);
                $this->assertSame([$kind], $types);
                $this->assertNotContains(null, $groups);
            }
        }

        $this->assertTrue($resolver->isExcluded([$schemas->get('Value')], SchemaDirection::Input));
        $this->assertFalse($resolver->isExcluded([$schemas->get('Value')], SchemaDirection::Output));
    }

    public function testPresenceReductionFollowsNestedSingletonGroups(): void
    {
        [$resolver, $schemas] = $this->prepare(['Value' => [
            'type' => 'object',
            'anyOf' => [
                ['oneOf' => [['required' => ['id', 'name']]]],
                ['required' => ['id', 'label']],
            ],
        ]]);
        [, , $groups] = $resolver->probe([$schemas->get('Value')]);

        $this->assertSame(['id'], \array_keys(array_values($groups)[0][0]->required()));
    }

    #[DataProvider('outerShapes')]
    public function testOuterTypesCombineOnlyRootConstraints(mixed $schema, ?array $expected): void
    {
        [$resolver, $schemas] = $this->prepare(['Value' => $schema]);

        $this->assertSame($expected, $resolver->outerTypes($schemas->get('Value')));
    }

    /**
     * Provide root intersections, alternatives and unbounded or impossible shapes.
     */
    public static function outerShapes(): iterable
    {
        yield 'unconstrained' => [(object) [], null];
        yield 'true' => [true, null];
        yield 'false' => [false, []];
        yield 'nullable' => [['type' => ['object', 'null']], ['null', 'object']];
        yield 'numeric intersection' => [['allOf' => [['type' => 'number'], ['type' => 'integer']]], ['integer']];
        yield 'numeric union' => [['anyOf' => [['type' => 'number'], ['type' => 'integer']]], ['number']];
        yield 'union constrained by root' => [['type' => 'string', 'oneOf' => [['type' => 'string'], ['type' => 'object']]], ['string']];
        yield 'unconstrained alternative' => [['anyOf' => [true, ['type' => 'object']]], null];
        yield 'impossible intersection' => [['allOf' => [['type' => 'object'], ['type' => 'array']]], []];
        yield 'false alternative' => [['anyOf' => [false, ['type' => 'string']]], ['string']];
        yield 'nested values not followed' => [['type' => 'object', 'properties' => ['child' => ['$ref' => 'missing.json']]], ['object']];
    }

    public function testReferencedOuterFactsDoNotReplaceTheFullLocalSchema(): void
    {
        $this->files->put($this->tempDir . '/external.json', '{"type":["object","null"],"properties":{"payload":{"$ref":"unloaded.json"}}}');
        [$resolver, $schemas, $sources] = $this->prepare([
            'Envelope' => ['$ref' => 'external.json'],
            'Local' => ['type' => 'object', 'readOnly' => true, 'properties' => ['name' => ['type' => 'string']]],
        ]);

        $this->assertSame(['null', 'object'], $resolver->outerTypes($schemas->get('Envelope')));
        $this->assertCount(2, $sources->documents());
        $this->assertSame(['object'], $resolver->outerTypes($schemas->get('Local')));
        $outer = $resolver->resolveOuter($schemas->get('Local'));
        $this->assertTrue($outer->readOnly);
        $this->assertSame([], $outer->properties);
        $local = $resolver->resolve($schemas->get('Local'));
        $this->assertSame(['name'], \array_keys($local->properties));
        $this->assertSame($local, $resolver->resolve($schemas->get('Local')));
        $this->assertSame($outer, $resolver->resolveOuter($schemas->get('Local')));
    }

    public function testRecursiveRootQueriesDoNotCacheAnIncompleteResultForAnotherEntryPoint(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Object' => ['type' => 'object', '$ref' => '#/components/schemas/Choice'],
            'Choice' => ['anyOf' => [['$ref' => '#/components/schemas/Object'], ['type' => 'string']]],
        ]);

        $this->assertSame(['object'], $resolver->outerTypes($schemas->get('Object')));
        $this->assertSame(['object', 'string'], $resolver->outerTypes($schemas->get('Choice')));
        $this->assertSame(['object'], $resolver->outerTypes($schemas->get('Object')));
    }

    public function testConjunctionVisitsSharedBranchesOnceAndStopsBeforeInterpretingTerminals(): void
    {
        [$resolver, $schemas, $sources] = $this->prepare([
            'Root' => ['allOf' => [
                ['$ref' => '#/components/schemas/Shared'],
                ['$ref' => '#/components/schemas/Shared'],
                ['$ref' => '#/components/schemas/Terminal'],
            ]],
            'Shared' => ['$ref' => '#/components/schemas/Root', 'type' => 'object'],
            'Terminal' => ['$schema' => 'https://example.test/custom', '$ref' => 'missing.json'],
        ]);
        $visited = [];
        $terminal = $schemas->get('Terminal')->address->key();
        $branches = $resolver->conjunction($schemas->get('Root'), isTerminal: function (SourceTarget $source, bool $inline) use (&$visited, $terminal): bool {
            $this->assertFalse($inline);
            $visited[] = $source->address->key();

            return $source->address->key() === $terminal;
        });

        $this->assertCount(6, $visited);
        $this->assertCount(6, array_unique($visited));
        $this->assertCount(5, $branches);
        $this->assertCount(1, $sources->documents());
    }

    public function testOpaqueDialectsRemainUnknownForMappingsAndFailOrdinaryInterpretation(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Custom' => ['$schema' => 'https://example.test/custom', 'type' => 'provider-object'],
        ]);
        $this->assertNull($resolver->outerTypes($schemas->get('Custom')));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('exact schema or pointer type mapping');
        $resolver->resolve($schemas->get('Custom'));
    }

    public function testPresenceGroupsRetainAlternativesAndTheirCommonRequirementsThroughReferences(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['type' => 'object', 'anyOf' => [
                ['$ref' => '#/components/schemas/First'],
                ['allOf' => [['required' => ['id']], ['title' => 'Other fields', 'required' => ['other']]]],
            ]],
            'First' => ['description' => 'First fields.', 'required' => ['id', 'name']],
        ]);
        $schema = $resolver->resolve($schemas->get('Value'));
        $group = $resolver->presenceGroup(new SchemaGroup($schema, 'anyOf', $schema->composition['anyOf']));

        $this->assertSame($schema, $group->schema);
        $this->assertSame('anyOf', $group->kind);
        $this->assertSame([['id', 'name'], ['id', 'other']], array_map(array_keys(...), $group->alternatives));
        $this->assertSame(['id'], \array_keys($group->required()));
        $this->assertSame('/components/schemas/First/required/0', $group->required()['id']->pointer);

        $single = $resolver->presenceGroup(new SchemaGroup($schema, 'oneOf', [$schema->composition['anyOf'][0]]));
        $this->assertSame(['id', 'name'], \array_keys($single->required()));
    }

    public function testPresenceInspectionDoesNotCrossAPolicyBoundaryOrTreatItAsNoRequirements(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['anyOf' => [['$ref' => '#/components/schemas/Required'], ['required' => ['other']]]],
            'Required' => ['required' => ['name']],
        ]);
        $schema = $resolver->resolve($schemas->get('Value'));
        $group = new SchemaGroup($schema, 'anyOf', $schema->composition['anyOf']);
        $policy = static fn (SourceTarget $target): bool => $target->address->pointer === '/components/schemas/Required';

        $this->assertNull($resolver->presenceGroup($group, $policy));
        $this->assertNotNull($resolver->presenceGroup($group));
        $this->assertNull($resolver->presenceGroup($group, static fn (SourceTarget $target): bool => $target->address->pointer === '/components/schemas/Value'));
    }

    public function testPresenceGroupsIgnoreOnlyNeutralPropertiesAlreadyDeclaredByTheEnclosingObject(): void
    {
        [$resolver, $schemas] = $this->prepare(['Value' => [
            'type' => 'object', 'properties' => ['name' => ['type' => 'string']],
            'anyOf' => [
                ['properties' => ['name' => (object) []], 'required' => ['name']],
                ['properties' => ['name' => true], 'additionalProperties' => (object) [], 'required' => ['name']],
            ],
        ]]);
        $source = $schemas->get('Value');
        [, , $groups] = $resolver->probe([$source]);
        $this->assertSame(['name'], \array_keys(array_values($groups)[0][0]->required()));

        $schema = $resolver->resolve($source);
        $group = new SchemaGroup($schema, 'anyOf', $schema->composition['anyOf']);
        $this->assertNull($resolver->presenceGroup($group));
        $this->assertNull($resolver->presenceGroup(
            $group,
            static fn (SourceTarget $target): bool => str_ends_with($target->address->pointer, '/properties/name'),
            ['name' => true],
        ));
        $this->assertTrue($resolver->resolve($schema->composition['anyOf'][0])->hasValueConstraints(static fn (): bool => true));
    }

    #[DataProvider('valueAlternatives')]
    public function testPresenceGroupsDoNotHideValueConversionOrUnknownDialects(array $member): void
    {
        [$resolver, $schemas] = $this->prepare(['Value' => ['anyOf' => [$member, ['required' => ['name']]]]]);
        $schema = $resolver->resolve($schemas->get('Value'));

        $this->assertNull($resolver->presenceGroup(new SchemaGroup($schema, 'anyOf', $schema->composition['anyOf'])));
    }

    /**
     * Keep conversion-changing alternatives on the ordinary union path.
     */
    public static function valueAlternatives(): iterable
    {
        yield 'type' => [['type' => 'object']];
        yield 'property' => [['properties' => ['name' => ['type' => 'string']]]];
        yield 'closed object' => [['additionalProperties' => false]];
        yield 'items' => [['items' => ['type' => 'string']]];
        yield 'enum' => [['enum' => ['value']]];
        yield 'scalar constant' => [['const' => 'value']];
        yield 'enum hint' => [['x-extensible-enum' => ['value']]];
        yield 'format' => [['format' => 'date']];
        yield 'direction' => [['readOnly' => true]];
        yield 'nested alternative' => [['oneOf' => [['required' => ['name']], ['required' => ['id']]]]];
        yield 'structural keyword' => [['patternProperties' => ['x' => ['type' => 'string']]]];
        yield 'opaque' => [['$schema' => 'https://example.test/custom', 'required' => 'opaque syntax']];
    }

    public function testOuterConjunctionLeavesMappedConversionFactsAndChildrenUnconsumed(): void
    {
        [$resolver, $schemas, $sources] = $this->prepare([
            'Value' => ['type' => 'array', 'format' => [], 'items' => ['$ref' => 'missing.json']],
            'Alias' => ['$ref' => '#/components/schemas/Value'],
        ]);
        $target = $schemas->get('Alias');
        $branches = $resolver->conjunction($target, outer: true);

        $this->assertCount(2, $branches);
        $this->assertSame(['array'], $resolver->outerTypes($target));
        $this->assertFalse($resolver->isExcluded([$target], SchemaDirection::Input));
        $this->assertCount(1, $sources->documents());
        $this->assertNull($resolver->resolveOuter($schemas->get('Value'))->format);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Value/format');
        $resolver->conjunction($target);
    }

    public function testLegacyReferenceSiblingsDoNotConstrainTheTarget(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Alias' => ['$ref' => '#/components/schemas/Value', 'type' => 'object'],
            'Value' => ['type' => 'string', 'nullable' => true],
        ], '3.0.4');

        $this->assertSame(['null', 'string'], $resolver->outerTypes($schemas->get('Alias')));
    }

    public function testInlineAndOrdinaryInterpretationHaveSeparateCachedFacts(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Value' => ['type' => 'string', 'description' => 'Parameter-owned text.'],
        ], '2.0');
        $target = $schemas->get('Value');

        $this->assertNull($resolver->resolve($target, inline: true)->description);
        $this->assertSame('Parameter-owned text.', $resolver->resolve($target)->description);
        $this->assertNull($resolver->resolve($target, inline: true)->description);
    }

    public function testPropertyDirectionUsesAnyTrueAcrossDeclarationsReferencesAndAllOf(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'ReadOnlyId' => ['type' => 'string', 'readOnly' => true],
            'Alias' => ['allOf' => [['$ref' => '#/components/schemas/ReadOnlyId']]],
            'First' => ['type' => 'object', 'properties' => ['id' => ['$ref' => '#/components/schemas/Alias']], 'required' => ['id']],
            'Second' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'readOnly' => false]]],
        ]);
        $branches = [$resolver->resolve($schemas->get('First')), $resolver->resolve($schemas->get('Second'))];
        $input = (new ObjectNormalizer)->normalize($branches, fn (array $sources): bool => $resolver->isExcluded($sources, SchemaDirection::Input));
        $output = (new ObjectNormalizer)->normalize($branches, fn (array $sources): bool => $resolver->isExcluded($sources, SchemaDirection::Output));

        $this->assertSame([], $input->properties);
        $this->assertSame([], $input->required);
        $this->assertSame(['id'], $input->excluded);
        $this->assertSame(['id'], \array_keys($output->properties));
        $this->assertSame(['id'], $output->required);
    }

    #[DataProvider('excludedDirections')]
    public function testRequiredExcludedReferencesAreFilteredBeforeClosedObjectContradictions(string $flag, SchemaDirection $direction): void
    {
        [$resolver, $schemas] = $this->prepare([
            'Id' => ['type' => 'integer', $flag => true],
            'Closed' => ['type' => 'object', 'additionalProperties' => false],
            'Extended' => ['type' => 'object', 'properties' => ['id' => ['$ref' => '#/components/schemas/Id']], 'required' => ['id']],
        ]);
        $branches = [$resolver->resolve($schemas->get('Closed')), $resolver->resolve($schemas->get('Extended'))];
        $shape = (new ObjectNormalizer)->normalize($branches, fn (array $sources): bool => $resolver->isExcluded($sources, $direction));

        $this->assertSame([], $shape->required);
        $this->assertSame(['id'], $shape->excluded);
    }

    /**
     * Apply read and write annotations to their opposite wire directions.
     */
    public static function excludedDirections(): iterable
    {
        yield 'read-only input' => ['readOnly', SchemaDirection::Input];
        yield 'write-only output' => ['writeOnly', SchemaDirection::Output];
    }

    public function testForbiddenOptionalReferencesAndUndispatchedAlternativesRemainUnloaded(): void
    {
        [$resolver, $schemas, $sources] = $this->prepare([
            'Closed' => ['type' => 'object', 'additionalProperties' => false],
            'Extended' => ['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]],
            'Choice' => ['oneOf' => [['$ref' => 'missing-choice.json'], ['type' => 'string']]],
            'Container' => ['type' => 'object', 'properties' => ['nested' => ['$ref' => 'missing-child.json']]],
        ]);
        $shape = (new ObjectNormalizer)->normalize(
            [$resolver->resolve($schemas->get('Closed')), $resolver->resolve($schemas->get('Extended'))],
            fn (array $properties): bool => $resolver->isExcluded($properties, SchemaDirection::Input),
        );

        $this->assertSame(['unused'], $shape->excluded);
        $this->assertFalse($resolver->isExcluded([$schemas->get('Choice'), $schemas->get('Container')], SchemaDirection::Input));
        $this->assertCount(1, $sources->documents());
    }

    public function testAnnotationCyclesTerminateAndLegacyReferenceSiblingsStayIgnored(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'First' => ['$ref' => '#/components/schemas/Second', 'readOnly' => true],
            'Second' => ['$ref' => '#/components/schemas/First'],
        ], '3.0.4');

        $this->assertFalse($resolver->isExcluded([$schemas->get('First')], SchemaDirection::Input));
    }

    /**
     * Load real source nodes and their version-aware resolver.
     */
    private function prepare(array $schemas, string $version = '3.1.2'): array
    {
        $document = $version === '2.0'
            ? ['swagger' => $version, 'definitions' => $schemas]
            : ['openapi' => $version, 'components' => ['schemas' => $schemas]];
        [$references, $sources] = $this->loadReferences($document);
        $entry = $references->entry();

        return [
            new SchemaResolver($references, new SchemaNormalizer),
            $version === '2.0' ? $entry->get('definitions') : $entry->get('components')->get('schemas'),
            $sources,
        ];
    }
}
