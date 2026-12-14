<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaComparator;
use Hypervel\SdkGenerator\Generation\SchemaNameResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Support\Collection;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_contains;

class SchemaComparatorTest extends TestCase
{
    public function testIdenticalRecursiveInputAndOutputGraphsCanShareAClass(): void
    {
        [$comparator, $input, $output] = $this->prepare([
            'Node' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'string'],
                'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']],
            ], 'required' => ['id', 'children'], 'additionalProperties' => false],
        ]);

        $this->assertTrue($comparator->equivalent($input, $output));
        $this->assertTrue($comparator->equivalent($output, $input));
        $this->assertTrue($comparator->equivalent($input, $output));
    }

    public function testDeclarationsIgnoreOuterKindsButValuesRetainThem(): void
    {
        [$comparator, $input, $output] = $this->prepare([
            'Left' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'Right' => [
                'type' => ['object', 'array', 'null'], 'properties' => ['id' => ['type' => 'integer']],
                'required' => ['id'], 'items' => ['type' => 'string'],
            ],
        ], 'Left', 'Right', static fn (Naming $naming) => $naming->schema('Right', 'Left'));

        $this->assertTrue($comparator->declarationsEquivalent($input, $output));
        $this->assertFalse($comparator->equivalent($input, $output));
    }

    #[DataProvider('directionalDifferences')]
    public function testNestedPresenceAndDirectionDifferencesPreventSharing(array $child): void
    {
        [$comparator, $input, $output] = $this->prepare([
            'Node' => ['type' => 'object', 'properties' => [
                'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Child']],
            ], 'required' => ['children']],
            'Child' => $child,
        ]);

        $this->assertFalse($comparator->equivalent($input, $output));
        $this->assertFalse($comparator->equivalent($output, $input));
    }

    /**
     * Propagate constructor and field-set differences through collection edges.
     */
    public static function directionalDifferences(): iterable
    {
        yield 'optional non-nullable' => [['type' => 'object', 'properties' => ['id' => ['type' => 'string']]]];
        yield 'optional nullable' => [['type' => 'object', 'properties' => ['id' => ['type' => ['string', 'null']]]]];
        yield 'read-only' => [['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'readOnly' => true]], 'required' => ['id']]];
        yield 'write-only' => [['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'writeOnly' => true]], 'required' => ['id']]];
    }

    #[DataProvider('equivalentRepresentations')]
    public function testComparisonUsesEffectiveConversionRatherThanSourceSpelling(array $left, array $right): void
    {
        [$comparator, $input, $output] = $this->prepare(
            ['Left' => $left, 'Right' => $right],
            'Left',
            'Right',
            static fn (Naming $naming) => $naming->schema('Right', 'Left')
        );

        $this->assertTrue($comparator->equivalent($input, $output));
    }

    /**
     * Ignore source defaults, enum ordering and implicit versus explicit unconstrained bags.
     */
    public static function equivalentRepresentations(): iterable
    {
        yield 'receiver defaults' => [
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'default' => 'a']], 'required' => ['id']],
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'default' => 'b']], 'required' => ['id']],
        ];
        yield 'enum order' => [['enum' => ['a', 'b']], ['enum' => ['b', 'a']]];
        yield 'bag' => [['type' => 'object'], ['type' => 'object', 'additionalProperties' => true]];
        yield 'unconstrained value' => [['description' => 'Value'], ['additionalProperties' => true]];
        yield 'plain numeric union' => [['anyOf' => [['type' => 'integer'], ['type' => 'number']]], ['type' => 'number']];
    }

    #[DataProvider('contractDifferences')]
    public function testActualPhpAndWireContractDifferencesPreventSharing(array $left, array $right): void
    {
        [$comparator, $input, $output] = $this->prepare(
            ['Left' => $left, 'Right' => $right],
            'Left',
            'Right',
            static fn (Naming $naming) => $naming->schema('Right', 'Left')
        );

        $this->assertFalse($comparator->equivalent($input, $output));
    }

    /**
     * Keep emitted metadata, bag presence, tuple contracts and scalar conversions significant.
     */
    public static function contractDifferences(): iterable
    {
        yield 'property documentation' => [
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'Left identifier.']], 'required' => ['id']],
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'Right identifier.']], 'required' => ['id']],
        ];
        yield 'declaration deprecation' => [
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']],
            ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id'], 'deprecated' => true],
        ];
        yield 'required bag keys' => [['type' => 'object', 'required' => ['id']], ['type' => 'object']];
        yield 'list alternative items' => [
            ['anyOf' => [['type' => 'integer'], ['type' => 'array', 'items' => ['type' => 'string']]]],
            ['anyOf' => [['type' => 'integer'], ['type' => 'array', 'items' => ['type' => 'integer']]]],
        ];
        yield 'closed tuple tail' => [
            ['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => false],
            ['type' => 'array', 'prefixItems' => [['type' => 'string']]],
        ];
        yield 'date conversion' => [['type' => 'string', 'format' => 'date'], ['type' => 'string']];
        yield 'mixed-kind date conversion' => [
            ['type' => ['object', 'string'], 'format' => 'date-time'],
            ['type' => ['object', 'string']],
        ];
        yield 'sensitive property' => [
            ['type' => 'object', 'properties' => ['value' => ['type' => 'string', 'format' => 'password']], 'required' => ['value']],
            ['type' => 'object', 'properties' => ['value' => ['type' => 'string']], 'required' => ['value']],
        ];
        yield 'enum membership' => [['enum' => ['a']], ['enum' => ['b']]];
    }

    public function testPropertyNamingPoliciesArePartOfTheEmittedContract(): void
    {
        $schema = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']];
        [$comparator, $input, $output] = $this->prepare(
            ['Left' => $schema, 'Right' => $schema],
            'Left',
            'Right',
            static fn (Naming $naming) => $naming->schema('Right', 'Left')->property('Right', 'id', 'identifier')
        );

        $this->assertFalse($comparator->equivalent($input, $output));
    }

    public function testEnumCaseNamingPoliciesArePartOfTheEmittedContract(): void
    {
        [$comparator, $input, $output] = $this->prepare([
            'Left' => ['enum' => ['ready']], 'Right' => ['enum' => ['ready']],
        ], 'Left', 'Right', static function (Naming $naming): void {
            $naming->schema('Right', 'Left')->resolveUsing(static function (string $name, NameKind $kind, SourceNode $source): ?string {
                return $kind === NameKind::EnumCase && str_contains($source->location->pointer, '/Right/') ? 'Available' : null;
            });
        });

        $this->assertFalse($comparator->equivalent($input, $output));
    }

    public function testEnumUsePoliciesDoNotRequireDuplicateBackedDeclarations(): void
    {
        foreach ([['type' => ['string', 'null'], 'enum' => ['ready']], ['x-extensible-enum' => ['ready']]] as $right) {
            [$comparator, $input, $output] = $this->prepare([
                'Left' => ['enum' => ['ready']], 'Right' => $right,
            ], 'Left', 'Right', static fn (Naming $naming) => $naming->schema('Right', 'Left'));

            $this->assertFalse($comparator->equivalent($input, $output));
            $this->assertTrue($comparator->declarationsEquivalent($input, $output));
        }
    }

    public function testExternalConversionsWithDifferentEnclosingTagsAreNotEquivalent(): void
    {
        [$comparator, $input, $output] = $this->prepare([
            'Mapped' => ['type' => 'object'],
            'First' => ['oneOf' => [['$ref' => '#/components/schemas/Mapped']], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['first' => 'Mapped']]],
            'Second' => ['oneOf' => [['$ref' => '#/components/schemas/Mapped']], 'discriminator' => ['propertyName' => 'kind', 'mapping' => ['second' => 'Mapped']]],
            'Left' => ['allOf' => [['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Mapped']]],
            'Right' => ['allOf' => [['$ref' => '#/components/schemas/Second'], ['$ref' => '#/components/schemas/Mapped']]],
        ], 'Left', 'Right', types: static fn (TypeMapping $types) => $types->schema('Mapped', ExternalType::make(Collection::class)
            ->providedBy('hypervel/collections')->hydrateUsing(Collection::class, 'make')->serializeUsing('all')));

        $this->assertFalse($comparator->equivalent($input, $output));
    }

    /**
     * Compile actual input and response graphs before comparing their generated contracts.
     */
    private function prepare(array $schemas, string $input = 'Node', string $output = 'Node', ?Closure $configure = null, ?Closure $types = null): array
    {
        $layout = $this->packageLayout(requirements: ['hypervel/collections' => '*']);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Comparison', 'version' => '1'],
            'paths' => ['/value' => ['post' => [
                'operationId' => 'value',
                'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $input]]]],
                'responses' => ['200' => ['description' => 'Value', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $output]]]]],
            ]]],
            'components' => ['schemas' => $schemas],
        ]);
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($configure !== null) {
            $definition->naming($configure);
        }

        if ($types !== null) {
            $definition->types($types);
        }

        $configuration = $definition->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, new TypeSelector($configuration->types));
        $naming = new NameResolver($configuration->naming);
        $names = new SchemaNameResolver($naming);
        $operation = $model->sources['default']->operations[0];

        return [
            new SchemaComparator($model, $naming, $names, new ScalarConversionResolver, $names->resolve($model)),
            $operation->body->schema,
            $operation->responses->branches[0]->value->path->schema,
        ];
    }
}
