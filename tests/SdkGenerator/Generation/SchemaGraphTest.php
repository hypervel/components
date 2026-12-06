<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\DiscriminatorCaseResolver;
use Hypervel\SdkGenerator\Generation\DiscriminatorResolver;
use Hypervel\SdkGenerator\Generation\EnumResolver;
use Hypervel\SdkGenerator\Generation\ExternalCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaGraph;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Support\Collection;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_column;
use function array_fill;
use function array_map;
use function count;
use function iterator_to_array;

class SchemaGraphTest extends TestCase
{
    public function testInputObjectAlternativesRetainEnclosingFieldsAndBranchMembership(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Choice' => ['type' => 'object', 'properties' => ['trace' => ['type' => 'string']], 'required' => ['trace'], 'oneOf' => [
                ['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Second'],
            ]],
            'First' => ['type' => 'object', 'properties' => ['trace' => new stdClass, 'name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false],
            'Second' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']], 'required' => ['count']],
        ]);
        $input = new SchemaUse($schemas->get('Choice'), SchemaDirection::Input);
        $nodes = $graph->build([$input]);
        $arms = $nodes[$input->key()]->alternatives;

        $this->assertCount(2, $arms);
        $first = $nodes[$arms[0]->key()]->object;
        $second = $nodes[$arms[1]->key()]->object;
        $this->assertSame(['name', 'trace'], \array_keys($first->properties));
        $this->assertSame(['name', 'trace'], $first->required);
        $this->assertFalse($first->additionalProperties);
        $this->assertSame(['count', 'trace'], \array_keys($second->properties));
        $this->assertSame(['count', 'trace'], $second->required);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('unambiguous discriminator');
        $graph->build([new SchemaUse($schemas->get('Choice'), SchemaDirection::Output)]);
    }

    #[DataProvider('containerAlternatives')]
    public function testAdmitsOnlyUnambiguousContainerAlternatives(array $arms, SchemaDirection $direction, ?array $types): void
    {
        [$graph, $schemas] = $this->prepare([
            'Choice' => ['oneOf' => $arms],
            'First' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            'Second' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']], 'required' => ['count']],
        ]);
        $root = new SchemaUse($schemas->get('Choice'), $direction);

        if ($types === null) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('unambiguous discriminator');
        }

        $nodes = $graph->build([$root]);
        $this->assertCount(count($arms), $nodes[$root->key()]->alternatives);
        $this->assertSame($types, $nodes[$root->key()]->types);
    }

    /**
     * Cover disjoint wire kinds and the collection ambiguities that remain unsupported.
     */
    public static function containerAlternatives(): iterable
    {
        $object = ['$ref' => '#/components/schemas/First'];
        $scalar = ['type' => 'string'];
        $list = ['type' => 'array', 'items' => ['type' => 'string']];
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];

        yield 'object input' => [[$scalar, $object], SchemaDirection::Input, ['object', 'string']];
        yield 'object output' => [[$scalar, $object], SchemaDirection::Output, ['object', 'string']];
        yield 'list input' => [[$list, $scalar], SchemaDirection::Input, ['array', 'string']];
        yield 'list output' => [[$list, $scalar], SchemaDirection::Output, ['array', 'string']];
        yield 'list and object input' => [[$list, $object], SchemaDirection::Input, ['array', 'object']];
        yield 'list and object output' => [[$list, $object], SchemaDirection::Output, ['array', 'object']];
        yield 'map input' => [[$scalar, $map], SchemaDirection::Input, ['object', 'string']];
        yield 'map output' => [[$scalar, $map], SchemaDirection::Output, ['object', 'string']];
        yield 'map and DTO input' => [[$map, $object], SchemaDirection::Input, ['object']];
        yield 'map and DTO output' => [[$map, $object], SchemaDirection::Output, null];
        yield 'map and list input' => [[$map, $list], SchemaDirection::Input, null];
        yield 'map and list output' => [[$map, $list], SchemaDirection::Output, null];
        yield 'different maps input' => [[$map, ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]], SchemaDirection::Input, null];
        yield 'different maps output' => [[$map, ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]], SchemaDirection::Output, null];
        yield 'ambiguous output' => [[$scalar, $object, ['$ref' => '#/components/schemas/Second']], SchemaDirection::Output, null];
        yield 'different lists' => [[$list, ['type' => 'array', 'items' => ['type' => 'integer']]], SchemaDirection::Input, null];
        yield 'untyped map' => [[$scalar, ['type' => 'object']], SchemaDirection::Output, ['object', 'string']];
        yield 'unknown-kind output' => [[['format' => 'custom'], $object], SchemaDirection::Output, null];
    }

    #[DataProvider('directContainerKinds')]
    public function testDirectKindUnionsUseTheSameCollectionAdmissionRule(array $schema, SchemaDirection $direction, bool $supported, ?TypeMapping $mapping = null, ?string $type = null): void
    {
        [$graph, $schemas] = $this->prepare(['Value' => $schema, 'Mapped' => ['type' => ['object', 'array']]], $mapping);
        $root = new SchemaUse($schemas->get('Value'), $direction, type: $type);

        if (! $supported) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('unambiguous discriminator or an exact type mapping');
        }

        $this->assertArrayHasKey($root->key(), $graph->build([$root]));
    }

    /**
     * Distinguish ambiguous PHP collections from DTOs and opaque JSON values.
     */
    public static function directContainerKinds(): iterable
    {
        foreach ([SchemaDirection::Input, SchemaDirection::Output] as $direction) {
            yield $direction->name . ' map and list' => [
                ['type' => ['number', 'integer', 'string', 'boolean', 'null', 'array', 'object']], $direction, false,
            ];
            yield $direction->name . ' DTO and list' => [[
                'type' => ['object', 'array'],
                'properties' => ['name' => ['type' => 'string']],
                'items' => ['type' => 'string'],
            ], $direction, true];
            yield $direction->name . ' opaque JSON' => [['description' => 'An arbitrary JSON value.'], $direction, true];
        }

        yield 'explicit output array through reference' => [
            ['$ref' => '#/components/schemas/Mapped'], SchemaDirection::Output, true, (new TypeMapping)->schema('Mapped', 'array'),
        ];
        yield 'response-local array' => [
            ['type' => ['object', 'array']], SchemaDirection::Output, true, null, 'array',
        ];
        yield 'input array remains ambiguous' => [
            ['$ref' => '#/components/schemas/Mapped'], SchemaDirection::Input, false, (new TypeMapping)->schema('Mapped', 'array'),
        ];
        yield 'mixed member does not own retained container kinds' => [
            ['allOf' => [['$ref' => '#/components/schemas/Mapped'], ['type' => ['object', 'array']]]],
            SchemaDirection::Output, false, (new TypeMapping)->schema('Mapped', 'mixed'),
        ];
    }

    public function testSingletonUnionsRetainOuterFieldsAndRecursiveListItems(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Row' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'oneOf' => [
                ['properties' => ['children' => ['anyOf' => [[
                    'type' => 'array', 'items' => ['$ref' => '#/components/schemas/Row'],
                ]]]], 'required' => ['id']],
            ]],
        ]);
        $root = new SchemaUse($schemas->get('Row'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $node = $nodes[$root->key()];

        $this->assertSame([], $node->alternatives);
        $this->assertSame(['children', 'id'], \array_keys($node->object->properties));
        $this->assertSame(['id'], $node->object->required);
        $this->assertCount(1, $node->composition->consumedGroups);
        $children = SchemaUse::fromConstraints($node->object->properties['children'], SchemaDirection::Output);
        $this->assertSame('/components/schemas/Row/oneOf/0/properties/children', $children->source->address->pointer);
        $child = SchemaUse::fromConstraints($nodes[$children->key()]->array->items, SchemaDirection::Output);
        $this->assertSame(['children', 'id'], \array_keys($nodes[$child->key()]->object->properties));
        $this->assertCount(4, $nodes);
    }

    public function testExternalArrayConvertersCountTowardTheOneListAlternativeLimit(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas] = $this->prepare([
            'Choice' => ['oneOf' => [
                ['$ref' => '#/components/schemas/Mapped'],
                ['type' => 'array', 'items' => ['type' => 'integer']],
            ]],
            'Mapped' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], (new TypeMapping)->schema('Mapped', $mapping));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('unambiguous discriminator');
        $graph->build([new SchemaUse($schemas->get('Choice'), SchemaDirection::Input)]);
    }

    public function testRecursiveChildrenAreSharedWithinTheirDirection(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Node' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'name' => ['type' => 'string'],
                'parent' => ['$ref' => '#/components/schemas/Node'],
            ], 'required' => ['id', 'name']],
            'Unused' => ['properties' => ['broken' => ['$ref' => 'missing.json']]],
        ]);
        $input = new SchemaUse($schemas->get('Node'), SchemaDirection::Input);
        $output = new SchemaUse($schemas->get('Node'), SchemaDirection::Output);
        $nodes = $graph->build([$input, $output, $input]);

        $this->assertSame(['name', 'parent'], \array_keys($nodes[$input->key()]->object->properties));
        $this->assertSame(['id', 'name', 'parent'], \array_keys($nodes[$output->key()]->object->properties));

        foreach ([$input, $output] as $root) {
            $parent = SchemaUse::fromConstraints($nodes[$root->key()]->object->properties['parent'], $root->direction);
            $again = SchemaUse::fromConstraints($nodes[$parent->key()]->object->properties['parent'], $root->direction);
            $this->assertSame($parent->key(), $again->key());
        }

        $this->assertCount(7, $nodes);
        $this->assertSame(\array_keys($nodes), \array_keys($graph->build([$output, $input])));
    }

    public function testTupleAndBagChildrenKeepTheirPoliciesAndOriginalPositions(): void
    {
        [$graph, $schemas, $policies] = $this->prepare([
            'Record' => ['type' => 'object', 'properties' => ['value' => true], 'additionalProperties' => true],
            'Rows' => ['type' => 'array', 'prefixItems' => [true], 'items' => ['$ref' => '#/components/schemas/Record']],
        ], (new TypeMapping)
            ->pointer('/components/schemas/Record/properties/value', 'int')
            ->pointer('/components/schemas/Record/additionalProperties', 'string')
            ->pointer('/components/schemas/Rows/prefixItems/0', 'bool'));
        $root = new SchemaUse($schemas->get('Rows'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $array = $nodes[$root->key()]->array;
        $prefix = SchemaUse::fromConstraints($array->prefixItems[0], SchemaDirection::Output);
        $item = SchemaUse::fromConstraints($array->items, SchemaDirection::Output);
        $object = $nodes[$item->key()]->object;
        $property = SchemaUse::fromConstraints($object->properties['value'], SchemaDirection::Output);
        $bag = SchemaUse::fromConstraints($object->additionalProperties, SchemaDirection::Output);

        $this->assertSame(['boolean'], $nodes[$prefix->key()]->composition->types);
        $this->assertSame(['integer'], $nodes[$property->key()]->composition->types);
        $this->assertSame(['string'], $nodes[$bag->key()]->composition->types);
        $this->assertCount(5, $nodes);
        $policies->validate();
    }

    public function testPresenceAlternativesKeepTheObjectShapeAndDirectionalRequirements(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Rules' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'secret' => ['type' => 'string', 'writeOnly' => true],
                'inbound' => ['type' => 'array', 'items' => ['type' => 'string']],
                'outbound' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]],
            'Value' => ['allOf' => [
                ['$ref' => '#/components/schemas/Rules'],
                ['anyOf' => [
                    ['title' => 'Inbound rules', 'properties' => ['inbound' => (object) []], 'required' => ['id', 'secret', 'inbound']],
                    ['title' => 'Outbound rules', 'properties' => ['outbound' => true], 'required' => ['id', 'secret', 'outbound']],
                ]],
            ]],
        ]);
        $input = new SchemaUse($schemas->get('Value'), SchemaDirection::Input);
        $output = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$input, $output]);

        $this->assertSame(['inbound', 'outbound', 'secret'], \array_keys($nodes[$input->key()]->object->properties));
        $this->assertSame(['secret'], $nodes[$input->key()]->object->required);
        $this->assertSame(['id', 'inbound', 'outbound'], \array_keys($nodes[$output->key()]->object->properties));
        $this->assertSame(['id'], $nodes[$output->key()]->object->required);

        foreach ([$input, $output] as $root) {
            $node = $nodes[$root->key()];
            $this->assertSame([], $node->alternatives);
            $this->assertSame([], $node->composition->groups);
            $this->assertCount(1, $node->composition->presenceGroups);
            $group = $node->composition->presenceGroups[0];
            $this->assertSame([['id', 'inbound', 'secret'], ['id', 'outbound', 'secret']], array_map(array_keys(...), $group->alternatives));
            $this->assertSame('/components/schemas/Value/allOf/1/anyOf/0/required/0', $group->required()['id']->pointer);
        }
    }

    public function testPresenceRequirementsRetainBagMembershipAndForbiddenSourceLocations(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Open' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'oneOf' => [
                ['required' => ['common', 'first']], ['required' => ['common', 'second']],
            ]],
            'Closed' => ['type' => 'object', 'additionalProperties' => false, 'anyOf' => [
                ['required' => ['missing']], ['required' => ['missing', 'other']],
            ]],
        ]);
        $open = new SchemaUse($schemas->get('Open'), SchemaDirection::Output);
        $node = $graph->build([$open])[$open->key()];
        $this->assertSame([], $node->object->properties);
        $this->assertSame(['common'], $node->object->required);
        $this->assertCount(1, $node->object->additionalProperties);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Closed/anyOf/0/required/0');
        $graph->build([new SchemaUse($schemas->get('Closed'), SchemaDirection::Output)]);
    }

    #[DataProvider('nullableCollections')]
    public function testNullableSingleArmCollectionsKeepTheirValueShapeAndNullMultiplicity(string $kind, array $memberTypes, int $nulls, ?array $outer, array $expected): void
    {
        $schema = [$kind => [
            ['type' => $memberTypes, 'items' => ['type' => 'integer']],
            ...array_fill(0, $nulls, ['type' => 'null']),
        ]];

        if ($outer !== null) {
            $schema['type'] = $outer;
        }

        [$graph, $schemas, $policies] = $this->prepare(['Value' => $schema], (new TypeMapping)->pointer('/components/schemas/Value/' . $kind . '/0/items', 'string'));
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Input);
        $nodes = $graph->build([$root]);
        $node = $nodes[$root->key()];
        $this->assertSame($expected, $node->types);
        $this->assertSame([], $node->alternatives);
        $item = SchemaUse::fromConstraints($node->array->items, SchemaDirection::Input);
        $this->assertSame(['string'], $nodes[$item->key()]->types);
        $policies->validate();
    }

    /**
     * Distinguish union null from repeated oneOf matches and enclosing restrictions.
     */
    public static function nullableCollections(): iterable
    {
        yield 'nullable' => ['oneOf', ['array'], 1, null, ['array', 'null']];
        yield 'duplicate null' => ['oneOf', ['array'], 2, null, ['array']];
        yield 'nullable value arm' => ['oneOf', ['array', 'null'], 1, null, ['array']];
        yield 'anyOf repeats' => ['anyOf', ['array', 'null'], 2, null, ['array', 'null']];
        yield 'outer excludes null' => ['oneOf', ['array'], 1, ['array'], ['array']];
    }

    public function testNestedPrimitiveAlternativesRetainTheOuterNullArm(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['oneOf' => [
                ['type' => 'string', 'oneOf' => [
                    ['type' => 'string', 'format' => 'ipv4'],
                    ['type' => 'string', 'format' => 'ipv6'],
                ]],
                ['type' => 'null'],
            ]],
        ]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Input);
        $node = $graph->build([$root])[$root->key()];

        $this->assertSame(['null', 'string'], $node->types);
        $this->assertNotEmpty($node->alternatives);
    }

    public function testFoldedNullEnumsKeepTheirPolicyEligible(): void
    {
        [$graph, $schemas, $policies] = $this->prepare([
            'Value' => ['oneOf' => [
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                ['type' => ['string', 'null'], 'enum' => [null]],
            ]],
        ], (new TypeMapping)->enumAt('/components/schemas/Value/oneOf/1', EnumMode::Scalar));
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $node = $graph->build([$root])[$root->key()];

        $this->assertSame(['null', 'object'], $node->types);
        $this->assertSame([], $node->alternatives);
        $policies->validate();
    }

    public function testNullableObjectMemberRetainsItsExternalConversion(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas, $policies] = $this->prepare([
            'Value' => ['oneOf' => [['$ref' => '#/components/schemas/Mapped'], ['$ref' => '#/components/schemas/NullValue']]],
            'Mapped' => ['type' => 'object'],
            'NullValue' => ['type' => 'null'],
        ], (new TypeMapping)->schema('Mapped', $mapping));
        foreach (SchemaDirection::cases() as $direction) {
            $root = new SchemaUse($schemas->get('Value'), $direction);
            $node = $graph->build([$root])[$root->key()];
            $this->assertSame(['null', 'object'], $node->types);
            $this->assertSame(Collection::class, $node->external->class);
            $this->assertSame([], $node->discriminators);
            $this->assertCount(1, $node->composition->consumedGroups);
            $this->assertSame(
                '/components/schemas/Value/oneOf/0',
                $node->composition->consumedGroups[0]->implied[0]->address->pointer,
            );
        }

        $policies->validate();
    }

    public function testNullableExternalMembersKeepResolvedSiblingGroupsWithoutDuplicates(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas] = $this->prepare([
            'Value' => [
                'oneOf' => [['$ref' => '#/components/schemas/Mapped'], ['type' => 'null']],
                'anyOf' => [['required' => ['first']], ['required' => ['second']]],
                'allOf' => [['anyOf' => [true, ['type' => 'string']]]],
            ],
            'Mapped' => ['type' => 'object'],
        ], (new TypeMapping)->schema('Mapped', $mapping));
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $node = $graph->build([$root])[$root->key()];

        $this->assertSame(Collection::class, $node->external->class);
        $this->assertSame([], $node->discriminators);
        $this->assertSame([], $node->composition->groups);
        $this->assertCount(2, $node->composition->consumedGroups);
        $this->assertCount(1, $node->composition->presenceGroups);
        $this->assertSame([], $node->composition->presenceRequired());
    }

    public function testAnArmPolicyPreventsPresenceOnlyReduction(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['type' => 'object', 'anyOf' => [['required' => ['first']], ['required' => ['second']]]],
        ], (new TypeMapping)->pointer('/components/schemas/Value/anyOf/0', 'mixed'));

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('discriminator');
        $graph->build([new SchemaUse($schemas->get('Value'), SchemaDirection::Output)]);
    }

    public function testPresenceAnnotationsDoNotAddConversionToAnExternalMember(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas] = $this->prepare([
            'Mapped' => ['type' => 'object'],
            'Value' => ['allOf' => [['$ref' => '#/components/schemas/Mapped']], 'anyOf' => [
                ['required' => ['first']], ['required' => ['second']],
            ]],
        ], (new TypeMapping)->schema('Mapped', $mapping));
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $node = $graph->build([$root])[$root->key()];

        $this->assertSame(Collection::class, $node->external->class);
        $this->assertNull($node->object);
        $this->assertCount(1, $node->composition->presenceGroups);
    }

    public function testCommonPresenceRequirementsCannotBeAbsorbedByAnExternalMember(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas] = $this->prepare([
            'Mapped' => ['type' => 'object'],
            'Value' => ['allOf' => [['$ref' => '#/components/schemas/Mapped']], 'anyOf' => [
                ['required' => ['common', 'first']], ['required' => ['common', 'second']],
            ]],
        ], (new TypeMapping)->schema('Mapped', $mapping));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('/components/schemas/Value/anyOf/0/required/0');
        $graph->build([new SchemaUse($schemas->get('Value'), SchemaDirection::Output)]);
    }

    public function testDecoderKindsPruneContainersWithoutChangingJsonUses(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['type' => ['string', 'object', 'null'], 'format' => 'date-time', 'properties' => [
                'nested' => ['type' => 'integer'],
            ]],
        ]);
        $text = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, kinds: ['string']);
        $json = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $object = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, kinds: ['object']);
        $nodes = $graph->build([$text, $json, $object]);

        $this->assertSame(['string'], $nodes[$text->key()]->composition->types);
        $this->assertSame('date-time', $nodes[$text->key()]->composition->branches[0]->format);
        $this->assertNull($nodes[$text->key()]->object);
        $this->assertSame(['null', 'object', 'string'], $nodes[$json->key()]->composition->types);
        $child = SchemaUse::fromConstraints($nodes[$json->key()]->object->properties['nested'], SchemaDirection::Output);
        $this->assertNull($child->kinds);
        $this->assertSame(['integer'], $nodes[$child->key()]->composition->types);
        $objectChild = SchemaUse::fromConstraints($nodes[$object->key()]->object->properties['nested'], SchemaDirection::Output);
        $this->assertSame($child->key(), $objectChild->key());
        $this->assertCount(4, $nodes);
        $this->assertSame(['null', 'object', 'string'], $graph->build([$json])[$json->key()]->composition->types);
    }

    #[DataProvider('textRoots')]
    public function testKnownTextKindsDoNotVisitImpossibleValuesOrDiscriminators(array $schema, ?array $enum = null): void
    {
        [$graph, $schemas, , $sources] = $this->prepare(['Value' => $schema]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, kinds: ['string']);
        $nodes = $graph->build([$root]);

        $this->assertSame(['string'], $nodes[$root->key()]->composition->types);
        $this->assertNull($nodes[$root->key()]->object);
        $this->assertSame([], $nodes[$root->key()]->discriminators);
        $this->assertCount(1, $sources->documents());
        $this->assertSame([], $nodes[$root->key()]->alternatives);
        $this->assertSame($enum, $nodes[$root->key()]->enum === null ? null : array_column($nodes[$root->key()]->enum->values, 'value'));
    }

    /**
     * Restrict real source schemas without replacing their metadata or creating new sources.
     */
    public static function textRoots(): iterable
    {
        yield 'unknown root kinds' => [['properties' => ['unused' => ['$ref' => 'missing.json']]]];
        yield 'nullable string' => [['type' => ['string', 'null'], 'enum' => ['ok', null]], ['ok']];
        yield 'object alternative and discriminator' => [[
            'oneOf' => [
                ['type' => 'string', 'enum' => ['ok']],
                ['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]],
            ],
            'discriminator' => ['propertyName' => 'kind', 'mapping' => ['unused' => 'missing-mapping.json']],
        ], ['ok']];
    }

    public function testDecoderRestrictionIsAppliedAfterLocalAndGlobalMappings(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['type' => ['integer', 'null']],
        ], (new TypeMapping)->schema('Value', 'string'));
        $global = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, kinds: ['string']);
        $local = new SchemaUse($schemas->get('Value'), SchemaDirection::Output, type: 'string', kinds: ['string']);
        $json = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$global, $local, $json]);

        $this->assertSame(['string'], $nodes[$global->key()]->composition->types);
        $this->assertSame(['string'], $nodes[$local->key()]->composition->types);
        $this->assertSame(['null', 'string'], $nodes[$json->key()]->composition->types);
    }

    #[DataProvider('primitiveUnions')]
    public function testPrimitiveUnionDropsOnlyArmsWithNoEffectiveKind(array $schema, ?TypeMapping $types): void
    {
        [$graph, $schemas, $policies] = $this->prepare(['Value' => $schema], $types);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $node = $nodes[$root->key()];

        $this->assertSame(['string'], $node->composition->types);
        $this->assertCount(1, $node->alternatives);
        $this->assertCount(2, $nodes);
        $this->assertSame(['string'], $nodes[$node->alternatives[0]->key()]->composition->types);
        $this->assertSame([], $nodes[$node->alternatives[0]->key()]->alternatives);
        $policies->validate();
    }

    /**
     * Omit false, disjoint and policy-remapped arms without rejecting the usable union.
     */
    public static function primitiveUnions(): iterable
    {
        yield 'false arm' => [['anyOf' => [false, ['type' => 'string']]], null];
        yield 'enclosing kind' => [['type' => 'string', 'oneOf' => [['type' => 'integer'], ['type' => 'string']]], null];
        yield 'mapped dead arm' => [
            ['type' => 'string', 'oneOf' => [['type' => 'string'], ['type' => 'string']]],
            (new TypeMapping)->pointer('/components/schemas/Value/oneOf/0', 'int'),
        ];
    }

    #[DataProvider('sharedUnionShapes')]
    public function testSharedUnionGraphsGrowWithTheSourceRatherThanEveryPath(bool $allOf, bool $constrained): void
    {
        $definitions = ['Leaf' => ['type' => 'string']];
        $previous = 'Leaf';
        $depth = 16;

        for ($index = 0; $index < $depth; ++$index) {
            $reference = ['$ref' => '#/components/schemas/' . $previous];
            $member = $allOf ? ['allOf' => [$reference]] : $reference;
            $previous = 'Layer' . $index;
            $definitions[$previous] = ['anyOf' => [$member, $member]];
        }

        if ($constrained) {
            $definitions[$previous]['type'] = 'string';
        }

        [$graph, $schemas] = $this->prepare($definitions);
        $root = new SchemaUse($schemas->get($previous), SchemaDirection::Output);
        $nodes = $graph->build([$root]);

        $this->assertCount(2 * $depth + 1, $nodes);

        foreach ($nodes as $key => $node) {
            $this->assertSame(['string'], $node->composition->types);

            if ($key !== $root->key()) {
                $constraints = $node->composition->use->constraints;
                $this->assertCount($constrained ? 1 : 0, $constraints);

                if ($constrained) {
                    $this->assertSame($root->source->address->key(), $constraints[0]->address->key());
                    $this->assertContains($root->source->address->key(), array_map(static fn ($group) => $group->schema->rawSource->address->key(), $node->composition->consumedGroups));
                }
            }
        }
    }

    /**
     * Retain real parent facts while removing neutral reference and conjunction wrappers.
     */
    public static function sharedUnionShapes(): iterable
    {
        yield [false, false];
        yield [true, false];
        yield [false, true];
        yield [true, true];
    }

    public function testDifferentUnionParentsShareTheirCommonDescendants(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Top' => ['anyOf' => [['$ref' => '#/components/schemas/X'], ['$ref' => '#/components/schemas/Y']]],
            'X' => ['anyOf' => [['$ref' => '#/components/schemas/Z'], ['type' => 'boolean']]],
            'Y' => ['anyOf' => [['$ref' => '#/components/schemas/Z'], ['type' => 'integer']]],
            'Z' => ['anyOf' => [['type' => 'string'], ['type' => 'number']]],
        ]);
        $root = new SchemaUse($schemas->get('Top'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $this->assertCount(9, $nodes);

        foreach ($schemas->get('Z')->get('anyOf')->node->value as $index => $_) {
            $use = new SchemaUse($schemas->get('Z')->get('anyOf')->get($index), SchemaDirection::Output);
            $this->assertArrayHasKey($use->key(), $nodes);
        }
    }

    public function testEnumReductionSharesGraphWorkWithoutChangingIndependentlyReachedArms(): void
    {
        $definitions = ['Leaf' => ['type' => 'string', 'enum' => ['ready', 'pending']]];
        $previous = 'Leaf';

        for ($index = 0; $index < 12; ++$index) {
            $reference = ['$ref' => '#/components/schemas/' . $previous];
            $previous = 'Layer' . $index;
            $definitions[$previous] = ['anyOf' => [$reference, $reference]];
        }

        [$graph, $schemas] = $this->prepare($definitions);
        $root = new SchemaUse($schemas->get($previous), SchemaDirection::Output);
        $leaf = new SchemaUse($schemas->get('Leaf'), SchemaDirection::Output);
        $nodes = $graph->build([$root, $leaf]);

        $this->assertCount(2, $nodes);
        $this->assertSame([], $nodes[$root->key()]->alternatives);
        $this->assertSame([], iterator_to_array($nodes[$root->key()]->children()));
        $this->assertSame(['pending', 'ready'], array_column($nodes[$root->key()]->enum->values, 'value'));
        $this->assertSame(['ready', 'pending'], array_column($nodes[$leaf->key()]->enum->values, 'value'));
        $this->assertSame('/components/schemas/Leaf', $nodes[$leaf->key()]->composition->primary->address->pointer);
    }

    public function testEmptyEnumArmsAreDiscardedButAnIndependentRootStillFails(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Empty' => ['type' => 'string', 'allOf' => [['enum' => ['a']], ['enum' => ['b']]]],
            'Value' => ['anyOf' => [['$ref' => '#/components/schemas/Empty'], ['type' => 'integer']]],
        ]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $empty = new SchemaUse($schemas->get('Empty'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);

        $this->assertCount(2, $nodes);
        $this->assertCount(1, $nodes[$root->key()]->alternatives);
        $arm = $nodes[$root->key()]->alternatives[0];
        $this->assertSame(['integer'], $nodes[$arm->key()]->composition->types);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Empty');
        $graph->build([$root, $empty]);
    }

    #[DataProvider('emptyEnumChildren')]
    public function testReachableEmptyEnumsStillFailAtPropertyAndItemUses(array $schema, string $pointer): void
    {
        [$graph, $schemas] = $this->prepare([
            'Empty' => ['allOf' => [['enum' => ['a']], ['enum' => ['b']]]],
            'Value' => $schema,
        ]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($pointer);
        $graph->build([new SchemaUse($schemas->get('Value'), SchemaDirection::Output)]);
    }

    /**
     * Keep ordinary object and collection edges distinct from discardable union alternatives.
     */
    public static function emptyEnumChildren(): iterable
    {
        $reference = ['$ref' => '#/components/schemas/Empty'];

        yield [['type' => 'object', 'properties' => ['value' => $reference]], '/components/schemas/Value/properties/value'];
        yield [['type' => 'array', 'items' => $reference], '/components/schemas/Value/items'];
    }

    public function testUnmergedUntypedScalarAlternativesRemainAvailableForConversion(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['anyOf' => [['enum' => ['a']], ['type' => 'integer']]],
        ]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);

        $this->assertNull($nodes[$root->key()]->composition->types);
        $this->assertNull($nodes[$root->key()]->enum);
        $this->assertCount(2, $nodes[$root->key()]->alternatives);
        $this->assertNull($nodes[$root->key()]->object);
        $this->assertNull($nodes[$root->key()]->array);
    }

    public function testAliasPoliciesRemainOnSharedArmUsesWithoutRewritingTheirPrimaries(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Alias' => ['$ref' => '#/components/schemas/Choice'],
            'Plain' => ['$ref' => '#/components/schemas/Choice'],
            'Choice' => ['anyOf' => [['type' => 'string', 'enum' => ['red']], ['type' => 'integer', 'enum' => [1]]]],
        ], (new TypeMapping)->enum('Alias', EnumMode::Open));
        $alias = new SchemaUse($schemas->get('Alias'), SchemaDirection::Output);
        $plain = new SchemaUse($schemas->get('Plain'), SchemaDirection::Output);
        $nodes = $graph->build([$alias, $plain]);

        foreach ($nodes[$alias->key()]->alternatives as $index => $arm) {
            $ordinary = $nodes[$plain->key()]->alternatives[$index];
            $this->assertSame($ordinary->source->address->key(), $arm->source->address->key());
            $this->assertSame([$alias->source], $arm->constraints);
            $this->assertSame([], $ordinary->constraints);
            $this->assertNotSame($ordinary->key(), $arm->key());
            $this->assertArrayHasKey($arm->key(), $nodes);
        }
    }

    public function testRecursivePrimitiveUnionTerminatesAtItsProvedMember(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Value' => ['type' => 'string', 'anyOf' => [['$ref' => '#/components/schemas/Value'], ['type' => 'integer']]],
        ]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);

        $this->assertCount(1, $nodes);
        $this->assertSame(['string'], $nodes[$root->key()]->composition->types);
        $this->assertCount(1, $nodes[$root->key()]->composition->consumedGroups);
    }

    public function testExternalMappingOwnsNestedValuesButNotEnclosingUnionTags(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$graph, $schemas, $policies, $sources] = $this->prepare([
            'Choice' => ['oneOf' => [['$ref' => '#/components/schemas/Value']], 'discriminator' => ['propertyName' => 'kind']],
            'Value' => ['type' => 'object', 'properties' => ['child' => ['$ref' => 'missing.json']]],
        ], (new TypeMapping)->schema('Value', $mapping));
        $root = new SchemaUse($schemas->get('Choice'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $mapped = $nodes[$root->key()];

        $this->assertSame(Collection::class, $mapped->external->class);
        $this->assertNull($mapped->object);
        $this->assertSame('kind', $mapped->discriminators[0]->requirement->property);
        $this->assertSame(['Value'], $mapped->discriminators[0]->requirement->tags);
        $this->assertCount(1, $nodes);
        $this->assertCount(1, $sources->documents());
        $policies->validate();
    }

    public function testDifferentDiscriminatorOwnersShareTheSameDescendantUse(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Pet' => ['type' => 'object', 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['dog' => 'Dog']]],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']], 'discriminator' => ['propertyName' => 'breed', 'mapping' => ['lab' => 'Labrador']]],
            'Labrador' => ['allOf' => [['$ref' => '#/components/schemas/Dog']]],
        ]);
        $root = new SchemaUse($schemas->get('Pet'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $pet = $nodes[$root->key()]->discriminators[0];
        $dog = $nodes[$pet->cases['dog']->key()]->discriminators[0];

        $this->assertSame('kind', $pet->discriminator->property);
        $this->assertSame('breed', $dog->discriminator->property);
        $this->assertSame($pet->cases['Labrador']->key(), $dog->cases['lab']->key());
        $this->assertSame('/components/schemas/Dog', $dog->owner->address->pointer);
        $this->assertCount(3, $nodes);
    }

    public function testConfiguredDiscriminatorsKeepUntypedRootsAndTheirCasesAsObjects(): void
    {
        $source = [
            'Choice' => ['oneOf' => [
                ['properties' => ['kind' => ['const' => 'manual'], 'value' => ['type' => 'string']], 'required' => ['kind', 'value']],
                ['properties' => ['kind' => ['const' => 'dynamic']], 'required' => ['kind']],
            ]],
        ];
        [$graph, $schemas, $policies] = $this->prepare($source, (new TypeMapping)->discriminator('Choice', 'kind', [
            'manual' => '#/components/schemas/Choice/oneOf/0',
            'dynamic' => '#/components/schemas/Choice/oneOf/1',
        ]));
        $root = new SchemaUse($schemas->get('Choice'), SchemaDirection::Input);
        $nodes = $graph->build([$root]);
        $node = $nodes[$root->key()];

        $this->assertSame(['object'], $node->types);
        $this->assertSame([], $node->alternatives);
        $this->assertSame(['dynamic', 'manual'], \array_keys($node->discriminators[0]->cases));

        foreach ($node->discriminators[0]->cases as $tag => $case) {
            $child = $nodes[$case->key()];
            $this->assertSame(['object'], $child->types);
            $this->assertNotNull($child->object);
            $this->assertSame([$tag], $child->discriminators[0]->requirement->tags);
        }

        $policies->validate();

        [$graph, $schemas] = $this->prepare($source, (new TypeMapping)->schema('Choice', 'mixed'));
        $root = new SchemaUse($schemas->get('Choice'), SchemaDirection::Input);
        $nodes = $graph->build([$root]);
        $this->assertNull($nodes[$root->key()]->types);
        $this->assertSame([], $nodes[$root->key()]->discriminators);
        $this->assertCount(1, $nodes);
    }

    public function testClosedCasesPruneParentValuesBeforeThoseValuesAreVisited(): void
    {
        [$graph, $schemas, , $sources] = $this->prepare([
            'Choice' => [
                'type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']],
                'oneOf' => [['$ref' => '#/components/schemas/Value']], 'discriminator' => ['propertyName' => 'kind'],
            ],
            'Value' => ['type' => 'object', 'additionalProperties' => false],
        ]);
        $root = new SchemaUse($schemas->get('Choice'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);
        $this->assertSame(['unused'], $nodes[$root->key()]->object->excluded);
        $this->assertSame(['Value'], $nodes[$root->key()]->discriminators[0]->requirement->tags);
        $this->assertCount(1, $sources->documents());
    }

    public function testDiscriminatorCasesOmitOptionalDisjointProperties(): void
    {
        [$graph, $schemas] = $this->prepare([
            'Choice' => [
                'type' => 'object', 'properties' => ['key_type' => ['type' => 'string']],
                'oneOf' => [['$ref' => '#/components/schemas/Manual']],
                'discriminator' => ['propertyName' => 'type'],
            ],
            'Manual' => ['type' => 'object', 'properties' => ['key_type' => ['type' => 'null']]],
        ]);
        $root = new SchemaUse($schemas->get('Choice'), SchemaDirection::Input);
        $nodes = $graph->build([$root]);
        $shape = $nodes[$root->key()]->object;

        $this->assertSame(['Manual'], $nodes[$root->key()]->discriminators[0]->requirement->tags);
        $this->assertSame(['key_type'], $shape->excluded);
        $this->assertArrayNotHasKey('key_type', $shape->properties);
        $this->assertCount(1, $shape->warnings);
        $this->assertStringContainsString('/components/schemas/Choice/properties/key_type', $shape->warnings[0]);
        $this->assertStringContainsString('/components/schemas/Manual/properties/key_type', $shape->warnings[0]);
    }

    public function testDisjointBagConstraintsForbidAdditionalValues(): void
    {
        [$graph, $schemas] = $this->prepare(['Value' => ['type' => 'object', 'allOf' => [
            ['additionalProperties' => ['type' => 'string']],
            ['additionalProperties' => ['type' => 'null']],
        ]]]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $nodes = $graph->build([$root]);

        $this->assertFalse($nodes[$root->key()]->object->additionalProperties);
        $this->assertCount(1, $nodes);
    }

    #[DataProvider('disjointRequiredProperties')]
    public function testDisjointRequiredValuesReportTheirRequirementAndRestriction(array $schema): void
    {
        [$graph, $schemas] = $this->prepare(['Value' => $schema]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Required property [value]');
        $this->expectExceptionMessage('/components/schemas/Value/required/0');
        $this->expectExceptionMessage('is forbidden');

        $graph->build([new SchemaUse($schemas->get('Value'), SchemaDirection::Input)]);
    }

    /**
     * Keep declared requirements and required bag keys under the same membership rule.
     */
    public static function disjointRequiredProperties(): iterable
    {
        yield 'declared' => [['type' => 'object', 'required' => ['value'], 'allOf' => [
            ['properties' => ['value' => ['type' => 'string']]],
            ['properties' => ['value' => ['type' => 'null']]],
        ]]];
        yield 'bag' => [['type' => 'object', 'required' => ['value'], 'allOf' => [
            ['additionalProperties' => ['type' => 'string']],
            ['additionalProperties' => ['type' => 'null']],
        ]]];
    }

    #[DataProvider('disjointArrayPositions')]
    public function testDisjointArrayPositionsSetThePermittedLength(array $schema, int $prefix): void
    {
        [$graph, $schemas] = $this->prepare(['Value' => $schema]);
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Output);
        $shape = $graph->build([$root])[$root->key()]->array;

        $this->assertCount($prefix, $shape->prefixItems);
        $this->assertFalse($shape->items);
    }

    /**
     * Include a single source whose own conjunction already admits no value.
     */
    public static function disjointArrayPositions(): iterable
    {
        yield 'tail' => [['type' => 'array', 'allOf' => [
            ['items' => ['type' => 'string']], ['items' => ['type' => 'null']],
        ]], 0];
        yield 'tuple' => [['type' => 'array', 'prefixItems' => [true, ['allOf' => [
            ['type' => 'string'], ['type' => 'null'],
        ]], ['$ref' => 'unvisited.json']]], 1];
    }

    public function testEffectiveMappingsCanKeepOtherwiseDisjointProperties(): void
    {
        [$graph, $schemas, $policies] = $this->prepare(['Value' => ['type' => 'object', 'allOf' => [
            ['properties' => ['value' => ['type' => 'string']]],
            ['properties' => ['value' => ['type' => 'null']]],
        ]]], (new TypeMapping)->pointer('/components/schemas/Value/allOf/1/properties/value', 'string'));
        $root = new SchemaUse($schemas->get('Value'), SchemaDirection::Input);
        $shape = $graph->build([$root])[$root->key()]->object;

        $this->assertArrayHasKey('value', $shape->properties);
        $this->assertSame([], $shape->excluded);
        $policies->validate();
    }

    #[DataProvider('unsupportedShapes')]
    public function testUnrepresentableRootsFailAtTheirSource(mixed $schema, string $reason): void
    {
        [$graph, $schemas] = $this->prepare(['Value' => $schema]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($reason);
        $graph->build([new SchemaUse($schemas->get('Value'), SchemaDirection::Output)]);
    }

    /**
     * Keep root impossibility and unresolved structural contracts explicit.
     */
    public static function unsupportedShapes(): iterable
    {
        yield 'false root' => [false, 'accepts no value'];
        yield 'incompatible conjunction' => [['allOf' => [['type' => 'string'], ['type' => 'integer']]], 'accepts no value'];
        yield 'object union without discriminator' => [['oneOf' => [['type' => 'object'], ['type' => 'object']]], 'discriminator'];
        yield 'structural vocabulary' => [['type' => 'object', 'patternProperties' => (object) []], 'exact schema or pointer'];
        yield 'competing groups' => [['oneOf' => [['type' => 'string'], ['type' => 'integer']], 'anyOf' => [['type' => 'string'], ['type' => 'boolean']]], 'Competing unresolved unions'];
    }

    /**
     * Wire the actual source, policy and normalization collaborators.
     */
    private function prepare(array $schemas, ?TypeMapping $types = null): array
    {
        [$references, $sources] = $this->loadReferences(['openapi' => '3.1.2', 'components' => ['schemas' => $schemas]], OpenApiSource::file('api.json'));
        $configuration = $sources->configuration;
        $resolver = new SchemaResolver($references, new SchemaNormalizer);
        $ancestry = new SchemaAncestry($references, $resolver);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(requirements: ['hypervel/collections' => '^0.4']), [$configuration->entry->source => $configuration]));
        $compositions = new SchemaCompositionResolver($references, $resolver, $policies, new TypeResolver, $ancestry);

        return [
            new SchemaGraph(
                $compositions,
                $resolver,
                new DiscriminatorCaseResolver($ancestry, $references->registry(), $policies, $compositions),
                new DiscriminatorResolver($references, new DiscriminatorNormalizer, $policies),
                new ExternalCompositionResolver($ancestry, $policies, $references),
                new ObjectNormalizer,
                new ArrayNormalizer,
                new EnumResolver($policies, $references),
            ),
            $references->entry()->get('components')->get('schemas'),
            $policies,
            $sources,
        ];
    }
}
