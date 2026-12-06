<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\Data\Optional;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

class PhpTypeResolverTest extends TestCase
{
    #[DataProvider('valueTypes')]
    public function testResolvesCompleteNativeAndDocumentedTypes(array|stdClass $schema, string $native, string $doc): void
    {
        [$resolver, $use] = $this->compile(['Value' => $schema]);
        $type = $resolver->resolve($use);

        $this->assertSame($native, $type->native);
        $this->assertSame($doc, $type->doc);
        $this->assertSame($type, $resolver->resolve($use));
    }

    /**
     * Cover types whose PHPDoc must preserve container and union boundaries.
     */
    public static function valueTypes(): iterable
    {
        yield 'unconstrained' => [(object) [], 'mixed', 'mixed'];
        yield 'integer' => [['type' => 'integer'], 'int', 'int'];
        yield 'number' => [['type' => 'number'], 'float', 'float'];
        yield 'nullable date' => [['type' => ['string', 'null'], 'format' => 'date-time'], CarbonImmutable::class . '|null', '\\' . CarbonImmutable::class . '|null'];
        yield 'scalar union' => [['anyOf' => [['type' => 'integer'], ['type' => 'number'], ['type' => 'string']]], 'float|string', 'float|string'];
        yield 'typed map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], 'array', 'array<array-key, string>'];
        yield 'nullable list' => [['type' => ['array', 'null'], 'items' => ['type' => 'integer']], 'array|null', 'list<int>|null'];
        yield 'tuple' => [['type' => 'array', 'prefixItems' => [['type' => 'string'], ['type' => 'integer']], 'items' => false], 'array', 'list{0?: string, 1?: int}'];
        yield 'tuple tail' => [['type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => ['type' => 'boolean']], 'array', 'list{0?: string, ...<bool>}'];
        yield 'empty list' => [['type' => 'array', 'items' => false], 'array', 'array{}'];
        yield 'empty closed object' => [['type' => 'object', 'additionalProperties' => false], 'Test\Sdk\Data\ValueData', '\Test\Sdk\Data\ValueData'];
        yield 'typeless object' => [['properties' => ['id' => ['type' => 'integer']]], 'Test\Sdk\Data\ValueData', '\Test\Sdk\Data\ValueData'];
        yield 'typeless list' => [['items' => ['type' => 'string']], 'array', 'list<string>'];
        yield 'nullable conjunction' => [['allOf' => [
            ['type' => ['object', 'null']], ['properties' => ['id' => ['type' => 'integer']]],
        ]], 'Test\Sdk\Data\ValueData|null', '\Test\Sdk\Data\ValueData|null'];
    }

    public function testNestedContainersStopAtRecursiveDtoDeclarations(): void
    {
        [$resolver, $use] = $this->compile([
            'Value' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/components/schemas/Node']]],
            'Node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/components/schemas/Node']]],
        ]);

        $this->assertSame('list<array<array-key, \Test\Sdk\Data\NodeData>>', $resolver->resolve($use)->doc);
    }

    public function testOptionalityDoesNotAlterRequiredWireTypes(): void
    {
        foreach ([SchemaDirection::Input, SchemaDirection::Output] as $direction) {
            [$resolver, $use] = $this->compile(['Value' => ['type' => 'string']], direction: $direction);

            $this->assertSame('string', $resolver->property($use, true)->native);
            $this->assertSame($direction === SchemaDirection::Input ? 'string|' . Optional::class : 'string|null', $resolver->property($use, false)->native);
        }
    }

    public function testOpenEnumUsesItsAssignedDeclarationAndScalarAlternative(): void
    {
        [$resolver, $use] = $this->compile(
            ['Value' => ['type' => ['string', 'null'], 'enum' => ['ready']]],
            configure: static fn (TypeMapping $types) => $types->enum('Value', EnumMode::Open),
        );

        $this->assertSame('Test\Sdk\Enums\Value|string|null', $resolver->resolve($use)->native);
        $conversions = $resolver->scalarConversions($use);
        $this->assertSame($conversions, $resolver->scalarConversions($use));
        $this->assertSame('Test\Sdk\Enums\Value|string', $conversions[0]->type->native);
    }

    public function testExactMixedMappingOptsOutOfContainerInference(): void
    {
        [$resolver, $use] = $this->compile(
            ['Value' => ['properties' => ['unused' => ['$ref' => 'missing.json']]]],
            configure: static fn (TypeMapping $types) => $types->schema('Value', 'mixed'),
        );

        $this->assertSame('mixed', $resolver->resolve($use)->native);
    }

    public function testResolvedEnumAlternativesTakePrecedenceOverContainerHints(): void
    {
        [$resolver, $use] = $this->compile(['Value' => [
            'properties' => ['unused' => ['$ref' => 'missing.json']],
            'anyOf' => [['enum' => ['a']], ['enum' => ['b']]],
        ]]);

        $this->assertSame('Test\Sdk\Enums\Value', $resolver->resolve($use)->native);
    }

    public function testDiscriminatorTypeContainsConcreteCasesRatherThanAnArtificialBase(): void
    {
        [$resolver, $use] = $this->compile([
            'Value' => [
                'type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind'],
                'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind'],
            ],
            'Cat' => ['type' => 'object', 'properties' => ['lives' => ['type' => 'integer']]],
            'Dog' => ['type' => 'object', 'properties' => ['breed' => ['type' => 'string']]],
        ]);

        $this->assertSame('Test\Sdk\Data\CatData|Test\Sdk\Data\DogData', $resolver->resolve($use)->native);
    }

    public function testRecursiveContainersWithoutDtoBoundariesRequireAnExactMapping(): void
    {
        [$resolver, $use] = $this->compile(['Value' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Value']]]);

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Recursive collection type');
        $this->expectExceptionMessage('/components/schemas/Value');
        $resolver->resolve($use);
    }

    /**
     * Resolve real compiled schemas through the declaration registry.
     */
    private function compile(array $schemas, SchemaDirection $direction = SchemaDirection::Output, ?Closure $configure = null): array
    {
        $layout = $this->packageLayout();
        $content = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Value']]];
        $operation = ['operationId' => 'value', 'responses' => ['200' => ['description' => 'Value', 'content' => $content]]];

        if ($direction === SchemaDirection::Input) {
            $operation['requestBody'] = ['content' => $content];
            $operation['responses'] = ['204' => ['description' => 'No content']];
        }

        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Types', 'version' => '1'],
            'paths' => ['/value' => ['post' => $operation]], 'components' => ['schemas' => $schemas],
        ]);
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($configure !== null) {
            $definition->types($configure);
        }

        $configuration = $definition->freeze($layout->definition, $this->files);
        $policies = new TypeSelector($configuration->types);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, $policies);
        $policies->validate();
        $names = new NameResolver($configuration->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $names->validate();
        $operation = $model->sources['default']->operations[0];
        $use = $direction === SchemaDirection::Input ? $operation->body->schema : $operation->responses->branches[0]->value->path->schema;

        return [new PhpTypeResolver($model, $classes, $scalars), $use];
    }
}
