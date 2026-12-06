<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClass;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\SchemaNameResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_values;
use function count;
use function in_array;

class SchemaClassRegistryTest extends TestCase
{
    public function testInlineComponentNamesDoNotDependOnTheirFirstOperation(): void
    {
        $layout = $this->packageLayout();
        $schemas = ['Access' => ['type' => 'object', 'properties' => [
            'permissions' => ['type' => 'object', 'properties' => ['read' => ['type' => 'boolean']], 'required' => ['read']],
            'repositories' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]],
        ]]];

        foreach (['alpha', 'zebra'] as $operation) {
            $document = $this->document($schemas, ['/value' => ['get' => [
                'operationId' => $operation,
                'parameters' => [['$ref' => '#/components/parameters/direction']],
                'responses' => ['200' => $this->response('Access/properties/permissions')],
            ]], '/repositories' => ['get' => [
                'operationId' => $operation . 'Repositories',
                'responses' => ['200' => $this->response('Access/properties/repositories')],
            ]]]);
            $document['components']['parameters']['direction'] = [
                'name' => 'direction', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc']],
            ];
            $this->writeDocument('api.json', $document);
            [$registry] = $this->build(SdkDefinition::make('api.json', 'Test\Sdk')->naming(
                static fn (Naming $names) => $names->schema('AccessPermissions', 'PermissionSet'),
            ), $layout->definition);

            $this->assertSame([
                'Test\Sdk\Data\AccessRepositoryItemData',
                'Test\Sdk\Data\PermissionSetData',
                'Test\Sdk\Enums\Direction',
            ], array_column($registry->all(), 'className'));
        }
    }

    public function testNullableAliasesShareTheirMemberWithoutRenamingNamedOrConstrainedWrappers(): void
    {
        $nullable = ['anyOf' => [['$ref' => '#/components/schemas/Droplet'], ['type' => 'null']]];
        [$registry, $model] = $this->compile([
            'Node' => ['type' => 'object', 'properties' => [
                'plain' => ['$ref' => '#/components/schemas/Droplet'],
                'nullable' => $nullable,
                'named' => ['$ref' => '#/components/schemas/NamedNullable'],
                'extended' => $nullable + ['properties' => ['label' => ['type' => 'string']], 'required' => ['label']],
            ], 'required' => ['plain', 'nullable', 'named', 'extended']],
            'Droplet' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'NamedNullable' => $nullable,
        ], naming: static fn (Naming $names) => $names->schema('NamedNullable', 'RenamedNullable'));
        $api = $model->sources['default'];
        $root = $api->operations[0]->responses->branches[0]->value->path->schema;
        $properties = $api->schemas[$root->key()]->object->properties;
        $uses = array_map(static fn (array $sources): SchemaUse => SchemaUse::fromConstraints($sources, $root->direction), $properties);

        $this->assertSame($registry->get($uses['plain']), $registry->get($uses['nullable']));
        $this->assertSame('Test\Sdk\Data\DropletData', $registry->get($uses['nullable'])->className);
        $this->assertSame('Test\Sdk\Data\RenamedNullableData', $registry->get($uses['named'])->className);
        $this->assertNotSame($registry->get($uses['plain']), $registry->get($uses['extended']));
        $this->assertSame('Test\Sdk\Data\NodeExtendedData', $registry->get($uses['extended'])->className);
        $this->assertSame(['id', 'label'], array_keys($registry->get($uses['extended'])->properties));
        $types = new PhpTypeResolver($model, $registry, new ScalarConversionResolver);
        $this->assertSame('Test\Sdk\Data\DropletData|null', $types->resolve($uses['nullable'])->native);
    }

    public function testComposedPropertyNamesReceiveConstraintsWithoutSplittingEquivalentDirections(): void
    {
        $calls = [];
        [$registry, $model] = $this->compile([
            'Node' => ['type' => 'object', 'properties' => [
                'worker' => ['$ref' => '#/components/schemas/Base'],
                'service' => ['$ref' => '#/components/schemas/Service'],
            ], 'required' => ['worker', 'service']],
            'Base' => ['type' => 'object', 'properties' => [
                'metrics' => ['type' => 'object', 'properties' => ['cpu' => ['type' => 'integer']], 'required' => ['cpu']],
            ], 'required' => ['metrics']],
            'Service' => ['allOf' => [
                ['$ref' => '#/components/schemas/Base'],
                ['type' => 'object', 'properties' => [
                    'metrics' => ['type' => 'object', 'properties' => ['requests' => ['type' => 'integer']], 'required' => ['requests']],
                ]],
            ]],
        ], naming: static function (Naming $names) use (&$calls): void {
            $names->resolveUsing(static function (string $name, NameKind $kind, SourceNode $source, array $constraints = []) use (&$calls): ?string {
                if ($kind !== NameKind::Schema || $source->location->pointer !== '/components/schemas/Base/properties/metrics') {
                    return null;
                }

                $pointers = array_map(static fn (SourceTarget $constraint): string => $constraint->address->pointer, $constraints);
                $calls[] = $pointers;

                return in_array('/components/schemas/Service/allOf/1/properties/metrics', $pointers, true) ? 'ServiceMetrics' : 'CpuMetrics';
            });
        });

        $classes = array_column($registry->all(), null, 'className');

        foreach (['CpuMetrics' => ['cpu'], 'ServiceMetrics' => ['cpu', 'requests']] as $name => $properties) {
            $class = $classes['Test\Sdk\Data\\' . $name . 'Data'];
            $this->assertNotNull($class->input);
            $this->assertNotNull($class->output);
            $this->assertSame($properties, array_keys($class->properties));
            $types = new PhpTypeResolver($model, $registry, new ScalarConversionResolver);
            $this->assertSame($class->className, $types->resolve($class->input)->native);
            $this->assertSame($class->className, $types->resolve($class->output)->native);
        }

        $this->assertSame([[], ['/components/schemas/Service/allOf/1/properties/metrics']], $calls);

        $resolver = new SchemaNameResolver(new NameResolver($model->definition->naming));

        foreach (['CpuMetrics', 'ServiceMetrics'] as $name) {
            $class = $classes['Test\Sdk\Data\\' . $name . 'Data'];
            $this->assertSame($name, $resolver->base('Metrics', $class->primary, $class->node->composition->use->constraints));
        }
    }

    public function testSharedObjectUnionGraphsReuseDeclarationsAndOneConverter(): void
    {
        $shape = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'additionalProperties' => false];
        $schemas = ['First' => $shape, 'Second' => $shape, 'Choice' => ['anyOf' => [
            ['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Second'],
        ]]];
        $previous = 'Choice';

        for ($index = 0; $index < 16; ++$index) {
            $reference = ['$ref' => '#/components/schemas/' . $previous];
            $previous = 'Layer' . $index;
            $schemas[$previous] = ['anyOf' => [$reference, $reference]];
        }

        [$registry, $model] = $this->compile($schemas, $previous, 'First', static fn (Naming $names) => $names->schema('Second', 'First'));
        $types = new PhpTypeResolver($model, $registry, new ScalarConversionResolver);
        $api = $model->sources['default'];
        $use = $api->operations[0]->body->schema;

        $this->assertLessThan(80, count($api->schemas));
        $this->assertCount(1, $registry->all());
        $this->assertCount(1, $types->containerAlternatives($use));
        $this->assertSame('Test\Sdk\Data\FirstData', $types->resolve($use)->native);
    }

    public function testFormsShareIdenticalEncodingsAndQualifyEveryConflictingContract(): void
    {
        $layout = $this->packageLayout();
        $paths = [];

        foreach (['zebra' => 'image/png', 'alpha' => 'image/png', 'beta' => 'image/jpeg'] as $operation => $media) {
            $paths['/' . $operation] = ['post' => [
                'operationId' => $operation,
                'requestBody' => ['required' => $operation === 'zebra', 'content' => ['multipart/form-data' => [
                    'schema' => ['$ref' => '#/components/schemas/Upload'],
                    'encoding' => ['image' => ['contentType' => $media]],
                ]]],
                'responses' => ['204' => ['description' => 'Uploaded']],
            ]];
        }

        foreach ([$paths, array_reverse($paths, true)] as $ordered) {
            $this->writeDocument('api.json', $this->document(['Upload' => [
                'type' => 'object', 'properties' => ['image' => ['type' => 'string']],
                'required' => ['image'], 'additionalProperties' => false,
            ]], $ordered));
            [$registry, $model] = $this->build(SdkDefinition::make('api.json', 'Test\Sdk')->naming(
                static fn (Naming $naming) => $naming->schema('Upload', 'Picture')->property('Upload', 'image', 'file'),
            ), $layout->definition);

            $this->assertSame(['Test\Sdk\Data\AlphaPictureForm', 'Test\Sdk\Data\BetaPictureForm'], array_column($registry->forms(), 'className'));
            $assigned = [];

            foreach ($model->sources['default']->operations as $operation) {
                $assigned[$operation->source->id()] = $registry->form($operation->body);
            }

            $this->assertSame($assigned['alpha'], $assigned['zebra']);
            $this->assertNotSame($assigned['alpha'], $assigned['beta']);
            $this->assertSame(['image' => 'file'], $assigned['alpha']->properties);
        }
    }

    public function testFormFamiliesSplitWithoutRepeatingTheSchemaNamingCallback(): void
    {
        $layout = $this->packageLayout();
        $paths = [];

        foreach (['first' => 'multipart/form-data', 'second' => 'multipart/form-data', 'third' => 'application/x-www-form-urlencoded'] as $operation => $media) {
            $paths['/' . $operation] = ['post' => [
                'operationId' => $operation,
                'requestBody' => ['content' => [$media => ['schema' => ['$ref' => '#/components/schemas/Upload']]]],
                'responses' => ['204' => ['description' => 'Uploaded']],
            ]];
        }

        $this->writeDocument('api.json', $this->document(['Upload' => [
            'type' => 'object', 'description' => 'Upload a label.', 'deprecated' => true,
            'properties' => ['label' => ['type' => 'string']], 'additionalProperties' => false,
        ]], $paths));
        $calls = 0;
        $definition = SdkDefinition::make('api.json', 'Test\Sdk')->naming(static function (Naming $names) use (&$calls): void {
            $names->resolveUsing(static function (string $name, NameKind $kind) use (&$calls): ?string {
                if ($kind === NameKind::Schema && $name === 'Upload') {
                    ++$calls;
                }

                return null;
            });
        });
        [$registry] = $this->build($definition, $layout->definition);

        $this->assertSame(['Test\Sdk\Data\UploadMultipartForm', 'Test\Sdk\Data\UploadUrlEncodedForm'], array_column($registry->forms(), 'className'));
        $this->assertSame(1, $calls);
        $this->assertSame('Upload a label.', $registry->forms()[0]->documentation->description);
        $this->assertTrue($registry->forms()[0]->documentation->deprecated);

        unset($paths['/third']);
        $this->writeDocument('api.json', $this->document(['Upload' => [
            'type' => 'object', 'properties' => ['label' => ['type' => 'string']], 'additionalProperties' => false,
        ]], $paths));
        [$registry] = $this->build(SdkDefinition::make('api.json', 'Test\Sdk'), $layout->definition);
        $this->assertSame(['Test\Sdk\Data\UploadForm'], array_column($registry->forms(), 'className'));
    }

    public function testRequiredRecursiveDtosShareOneDataClassAcrossDirections(): void
    {
        [$registry, $model] = $this->compile(['Node' => [
            'type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'],
                'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Node']],
            ], 'required' => ['id', 'children'],
        ]]);
        $operation = $model->sources['default']->operations[0];
        $input = $registry->get($operation->body->schema);
        $output = $registry->get($operation->responses->branches[0]->value->path->schema);

        $this->assertCount(1, $registry->all());
        $this->assertSame($input, $output);
        $this->assertSame('Test\Sdk\Data\NodeData', $input->className);
        $this->assertSame('Data/NodeData.php', $input->path);
        $this->assertNotNull($input->input);
        $this->assertNotNull($input->output);
    }

    public function testNestedOptionalFieldsSplitBothLevelsAfterBaseRenaming(): void
    {
        [$registry] = $this->compile([
            'Node' => ['type' => 'object', 'properties' => ['child' => ['$ref' => '#/components/schemas/Child']], 'required' => ['child']],
            'Child' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]],
        ], naming: static fn (Naming $naming) => $naming->schema('Node', 'Record')->schema('Child', 'DetailInput'));

        $this->assertSame([
            'Test\Sdk\Data\DetailInputData', 'Test\Sdk\Data\DetailInputInput',
            'Test\Sdk\Data\RecordData', 'Test\Sdk\Data\RecordInput',
        ], array_column($registry->all(), 'className'));
    }

    public function testOuterNullabilityDoesNotCreateAnotherDataDeclaration(): void
    {
        [$registry] = $this->compile([
            'Node' => [
                'type' => 'object', 'properties' => [
                    'left' => ['$ref' => '#/components/schemas/Left'],
                    'right' => ['$ref' => '#/components/schemas/Right'],
                ], 'required' => ['left', 'right'],
            ],
            'Left' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'Right' => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
        ], naming: static fn (Naming $names) => $names->schema('Left', 'Value')->schema('Right', 'Value'));

        $this->assertSame(['Test\Sdk\Data\NodeData', 'Test\Sdk\Data\ValueData'], array_column($registry->all(), 'className'));
    }

    public function testAStandaloneDeclarationResolvesAndRetainsPropertyOverrides(): void
    {
        $layout = $this->packageLayout();
        $this->writeDocument('api.json', $this->document([
            'Node' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ], ['/value' => ['get' => ['operationId' => 'value', 'responses' => ['200' => $this->response('Node')]]]]));
        $definition = SdkDefinition::make('api.json', 'Test\Sdk')->naming(
            static fn (Naming $names) => $names->property('Node', 'id', 'identifier'),
        );
        [$registry] = $this->build($definition, $layout->definition);

        $this->assertSame(['id' => 'identifier'], $registry->all()[0]->properties);
    }

    public function testNestedNullabilityStillSplitsTheParentDeclaration(): void
    {
        [$registry] = $this->compile([
            'Input' => ['type' => 'object', 'properties' => ['child' => ['$ref' => '#/components/schemas/Child']], 'required' => ['child']],
            'Output' => ['type' => 'object', 'properties' => ['child' => ['$ref' => '#/components/schemas/NullableChild']], 'required' => ['child']],
            'Child' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'NullableChild' => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
        ], 'Input', 'Output', static fn (Naming $names) => $names->schema('Input', 'Record')->schema('Output', 'Record')->schema('NullableChild', 'Child'));

        $this->assertSame(['Test\Sdk\Data\ChildData', 'Test\Sdk\Data\RecordData', 'Test\Sdk\Data\RecordInput'], array_column($registry->all(), 'className'));
    }

    public function testEnumUsePoliciesShareOneBackedDeclaration(): void
    {
        [$registry] = $this->compile([
            'Input' => ['type' => 'object', 'properties' => ['status' => ['$ref' => '#/components/schemas/Status']], 'required' => ['status']],
            'Output' => ['type' => 'object', 'properties' => ['status' => ['$ref' => '#/components/schemas/FutureStatus']], 'required' => ['status']],
            'Status' => ['enum' => ['ready']],
            'FutureStatus' => ['type' => ['string', 'null'], 'x-extensible-enum' => ['ready']],
        ], 'Input', 'Output', static fn (Naming $naming) => $naming->schema('FutureStatus', 'Status'));
        $enums = array_values(array_filter($registry->all(), static fn (SchemaClass $class): bool => $class->kind === ArtifactKind::Enum));

        $this->assertCount(1, $enums);
        $this->assertSame('Test\Sdk\Enums\Status', $enums[0]->className);
        $this->assertNotNull($enums[0]->input);
        $this->assertNotNull($enums[0]->output);
    }

    public function testInlineEnumsShareWithoutMovingFieldDocumentationOntoTheirDeclaration(): void
    {
        [$registry] = $this->compile(['Node' => ['type' => 'object', 'properties' => [
            'left' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Left-hand state.', 'deprecated' => true],
            'right' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Right-hand state.'],
        ]]], naming: static fn (Naming $names) => $names->schema('NodeLeft', 'Status')->schema('NodeRight', 'Status'));
        $enums = array_values(array_filter($registry->all(), static fn (SchemaClass $class): bool => $class->kind === ArtifactKind::Enum));

        $this->assertCount(1, $enums);
        $this->assertSame('Test\Sdk\Enums\Status', $enums[0]->className);
        $this->assertNull($enums[0]->documentation->description);
        $this->assertFalse($enums[0]->documentation->deprecated);
    }

    public function testNamedEnumDocumentationRemainsPartOfDeclarationIdentity(): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('different contracts');

        $this->compile([
            'Node' => ['type' => 'object', 'properties' => [
                'left' => ['$ref' => '#/components/schemas/Left'],
                'right' => ['$ref' => '#/components/schemas/Right'],
            ]],
            'Left' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Left-hand state.'],
            'Right' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Right-hand state.'],
        ], naming: static fn (Naming $names) => $names->schema('Left', 'Status')->schema('Right', 'Status'));
    }

    #[DataProvider('unionClasses')]
    public function testUnionCasesAreQualifiedOnlyWhenTheirStandaloneContractDiffers(bool $singleton, array $expected): void
    {
        $schemas = [
            'Dog' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            'Choice' => [
                'type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'trace' => ['type' => 'string']],
                'required' => ['kind', 'trace'], 'oneOf' => [['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind'],
            ],
        ];

        if (! $singleton) {
            $schemas['Cat'] = ['type' => 'object', 'properties' => ['lives' => ['type' => 'integer']]];
            $schemas['Choice']['oneOf'][] = ['$ref' => '#/components/schemas/Cat'];
        }

        $layout = $this->packageLayout();
        $this->writeDocument('api.json', $this->document($schemas, [
            '/dog' => ['get' => ['operationId' => 'dog', 'responses' => ['200' => $this->response('Dog')]]],
            '/choice' => ['get' => ['operationId' => 'choice', 'responses' => ['200' => $this->response('Choice')]]],
        ]));
        $definition = SdkDefinition::make('api.json', 'Test\Sdk')->naming(
            static fn (Naming $naming) => $naming->schema('Choice', 'AnimalSet')->schema('Dog', 'Hound'),
        );
        [$registry] = $this->build($definition, $layout->definition);

        $this->assertSame($expected, array_column($registry->all(), 'className'));
    }

    /**
     * Name a reduced singleton directly and qualify genuinely distinct union cases.
     */
    public static function unionClasses(): iterable
    {
        yield 'singleton' => [true, ['Test\Sdk\Data\AnimalSetData', 'Test\Sdk\Data\HoundData']];
        yield 'alternatives' => [false, ['Test\Sdk\Data\AnimalSetHoundData', 'Test\Sdk\Data\CatData', 'Test\Sdk\Data\HoundData']];
    }

    public function testConflictingOutputClassesNeedAnExplicitName(): void
    {
        $layout = $this->packageLayout();
        $this->writeDocument('api.json', $this->document([
            'Left' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'Right' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']],
        ], [
            '/left' => ['get' => ['operationId' => 'left', 'responses' => ['200' => $this->response('Left')]]],
            '/right' => ['get' => ['operationId' => 'right', 'responses' => ['200' => $this->response('Right')]]],
        ]));
        $definition = SdkDefinition::make('api.json', 'Test\Sdk')->naming(static fn (Naming $naming) => $naming->schema('Right', 'Left'));

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('different contracts');
        $this->expectExceptionMessage('/components/schemas/Left');
        $this->expectExceptionMessage('/components/schemas/Right');
        $this->build($definition, $layout->definition);
    }

    public function testCompatibleSourcesShareTheirClassAndMergeExtensionMetadata(): void
    {
        $layout = $this->packageLayout();
        $definition = SdkDefinition::make(OpenApiSource::file('alpha.json')->key('alpha'), 'Test\Sdk')
            ->source(OpenApiSource::file('beta.json')->key('beta'));

        foreach (['alpha', 'beta'] as $source) {
            $this->writeDocument($source . '.json', $this->document(['Node' => [
                'type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id'],
                'x-kubernetes-group-version-kind' => [['group' => $source, 'version' => 'v1', 'kind' => 'Node']],
            ]], ['/value' => ['get' => ['operationId' => $source, 'responses' => ['200' => $this->response('Node')]]]]));
        }

        [$registry, $model] = $this->build($definition, $layout->definition);
        $this->assertCount(1, $registry->all());
        $class = $registry->all()[0];
        $this->assertCount(2, $class->extensions['x-kubernetes-group-version-kind']->value);

        foreach ($model->sources as $api) {
            $use = $api->operations[0]->responses->branches[0]->value->path->schema;
            $this->assertSame($class, $registry->get($use));
            $this->assertCount(1, $api->registry->find('Node')->node->get('x-kubernetes-group-version-kind')->value);
        }
    }

    /**
     * Compile named input and response schemas before allocating classes.
     */
    private function compile(array $schemas, string $input = 'Node', string $output = 'Node', ?Closure $naming = null): array
    {
        $layout = $this->packageLayout();
        $this->writeDocument('api.json', $this->document($schemas, ['/value' => ['post' => [
            'operationId' => 'value',
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $input]]]],
            'responses' => ['200' => $this->response($output)],
        ]]]));
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($naming !== null) {
            $definition->naming($naming);
        }

        return $this->build($definition, $layout->definition);
    }

    /**
     * Build the real model and registry without rendering or an application container.
     */
    private function build(SdkDefinition $definition, string $path): array
    {
        $configuration = $definition->freeze($path, $this->files);
        $policies = new TypeSelector($configuration->types);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, $policies);
        $policies->validate();
        $names = new NameResolver($configuration->naming);
        $registry = new SchemaClassRegistry($model, $names, new ScalarConversionResolver, new ExtensionMerger);
        $names->validate();

        return [$registry, $model];
    }

    /**
     * Describe one JSON response using a named schema.
     */
    private function response(string $schema): array
    {
        return ['description' => 'Value', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]]];
    }

    /**
     * Keep fixture metadata separate from the contracts under comparison.
     */
    private function document(array $schemas, array $paths): array
    {
        return ['openapi' => '3.1.0', 'info' => ['title' => 'Classes', 'version' => '1'], 'paths' => $paths, 'components' => ['schemas' => $schemas]];
    }
}
