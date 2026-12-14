<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\SchemaNameResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use LogicException;

use function array_reverse;
use function array_unique;
use function array_values;
use function count;
use function sort;

class SchemaNameResolverTest extends TestCase
{
    public function testRecursiveInlineSchemasShareNamesAcrossUsesAndSourceOrder(): void
    {
        $pointer = '/paths/~1alpha/get/responses/200/content/application~1json/schema';
        $schema = ['type' => 'object', 'properties' => [
            'id' => ['type' => 'integer'],
            'child' => ['$ref' => '#' . $pointer],
        ]];
        $paths = [
            '/alpha' => ['get' => ['operationId' => 'getAlpha', 'responses' => ['200' => $this->response($schema)]]],
            '/zeta' => ['get' => ['operationId' => 'getZeta', 'responses' => ['200' => $this->response(['$ref' => '#' . $pointer])]]],
        ];
        [$model, $names] = $this->resolve($paths);

        foreach ($model->sources['default']->schemas as $key => $node) {
            $this->assertSame($node->object === null ? 'GetAlphaResponseId' : 'GetAlphaResponse', $names[$key]);
        }

        [, $reordered] = $this->resolve(array_reverse($paths, true));

        $this->assertSame($names, $reordered);
    }

    public function testNamedSchemasKeepOriginalNamesUntilArtifactOverridesAreApplied(): void
    {
        $schema = ['$ref' => '#/components/schemas/provider.value'];
        [$model, $names] = $this->resolve([
            '/value' => ['post' => [
                'operationId' => 'createValue',
                'requestBody' => ['content' => ['application/json' => ['schema' => $schema]]],
                'responses' => ['200' => $this->response($schema)],
            ]],
        ], ['provider.value' => ['type' => 'string', 'enum' => ['ready']]], static function (Naming $naming): void {
            $naming->schema('provider.value', 'Renamed');
            $naming->resolveUsing(static function (string $name, NameKind $kind): ?string {
                if ($kind === NameKind::Schema) {
                    throw new LogicException('Schema callbacks belong to artifact selection.');
                }

                return null;
            });
        });

        $this->assertCount(2, $names);
        $this->assertSame(['provider.value'], array_values(array_unique($names)));
        $this->assertCount(count($model->sources['default']->schemas), $names);
    }

    public function testAnonymousConstrainedPropertiesKeepTheirCaseNamesAcrossDirectionsAndSourceOrder(): void
    {
        $schemas = [
            'Choice' => [
                'type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']],
                'oneOf' => [['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Second']],
                'discriminator' => ['propertyName' => 'kind'],
            ],
            'First' => ['type' => 'object', 'properties' => ['kind' => ['enum' => ['First']]]],
            'Second' => ['type' => 'object', 'properties' => ['kind' => ['enum' => ['Second']]]],
        ];
        $paths = ['/choice' => ['post' => [
            'operationId' => 'choice',
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Choice']]]],
            'responses' => ['200' => $this->response(['$ref' => '#/components/schemas/Choice'])],
        ]]];
        $configure = static fn (Naming $names) => $names->schema('FirstKind', 'FirstTag')->schema('SecondKind', 'SecondTag');
        [$model, $names] = $this->resolve($paths, $schemas, $configure);
        $naming = new NameResolver($model->definition->naming);
        $resolver = new SchemaNameResolver($naming);
        $api = $model->sources['default'];
        $bases = [];

        foreach ($api->schemas as $key => $node) {
            if ($node->enum !== null) {
                $bases[] = $resolver->base($names[$key], $resolver->primary($node, $api->registry));
            }
        }

        sort($bases);
        $this->assertSame(['FirstTag', 'FirstTag', 'SecondTag', 'SecondTag'], $bases);
        $naming->validate();
        [, $reordered] = $this->resolve($paths, array_reverse($schemas, true), $configure);
        $this->assertSame($names, $reordered);
    }

    public function testParameterFormAndResponseRolesGiveInlineSchemasDistinctNames(): void
    {
        $object = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]];
        [$model, $names] = $this->resolve([
            '/upload' => ['post' => [
                'operationId' => 'upload',
                'parameters' => [['name' => 'filter', 'in' => 'query', 'content' => ['application/json' => ['schema' => $object]]]],
                'requestBody' => ['content' => ['multipart/form-data' => [
                    'schema' => ['type' => 'object', 'properties' => ['metadata' => $object, 'file' => ['type' => 'string']]],
                    'encoding' => ['file' => ['contentType' => 'application/octet-stream']],
                ]]],
                'responses' => ['200' => $this->response($object), '201' => $this->response($object)],
            ]],
        ]);

        $this->assertContains('UploadQueryFilter', $names);
        $this->assertContains('UploadFormMetadata', $names);
        $this->assertContains('UploadResponse200', $names);
        $this->assertContains('UploadResponse201', $names);
        $this->assertNotContains('UploadFormFile', $names);
        $this->assertCount(count($model->sources['default']->schemas), $names);
    }

    public function testSplitOperationParameterListsAreNotReusableParameterComponents(): void
    {
        $this->writeDocument('operation.json', [
            'operationId' => 'getValues',
            'parameters' => [['name' => 'state', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['ready']]]],
            'responses' => ['204' => ['description' => 'No content']],
        ]);
        [, $names] = $this->resolve(['/values' => ['get' => ['$ref' => 'operation.json']]]);

        $this->assertSame(['GetValuesQueryState'], array_values($names));
    }

    public function testDefinitionNamesAreLiteralEvenWhenTheyMatchSchemaKeywords(): void
    {
        [$model, $names] = $this->resolve([
            '/value' => ['get' => ['responses' => ['200' => $this->response(['$ref' => '#/components/schemas/Value'])]]],
        ], ['Value' => [
            'type' => 'object',
            'properties' => [
                'first' => ['$ref' => '#/components/schemas/Value/$defs/items'],
                'second' => ['$ref' => '#/components/schemas/Value/$defs/properties'],
            ],
            '$defs' => [
                'items' => ['type' => 'object', 'properties' => ['a/b~c' => ['type' => 'string']]],
                'properties' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            ],
        ]]);

        $byPointer = [];

        foreach ($model->sources['default']->schemas as $key => $node) {
            $byPointer[$node->composition->primary->address->pointer] = $names[$key];
        }

        $this->assertSame('ValueItems', $byPointer['/components/schemas/Value/$defs/items']);
        $this->assertSame('ValueProperties', $byPointer['/components/schemas/Value/$defs/properties']);
        $this->assertSame('ValueItemsABC', $byPointer['/components/schemas/Value/$defs/items/properties/a~1b~0c']);
    }

    public function testCollectionElementsUseSingularNamesForComponentAndOperationOwners(): void
    {
        $item = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $schema = ['type' => 'object', 'properties' => [
            'reviewers' => ['type' => 'array', 'items' => $item],
            'positions' => ['type' => 'array', 'prefixItems' => [$item], 'items' => false],
            'collaborators' => ['type' => 'object', 'properties' => ['Item' => $item]],
        ]];
        [, $names] = $this->resolve([
            '/inline' => ['get' => ['operationId' => 'getInline', 'responses' => ['200' => $this->response($schema)]]],
            '/component' => ['get' => ['responses' => ['200' => $this->response(['$ref' => '#/components/schemas/Value'])]]],
        ], ['Value' => $schema]);

        foreach (['GetInlineResponse', 'Value'] as $owner) {
            $this->assertContains($owner . 'ReviewerItem', $names);
            $this->assertContains($owner . 'PositionItem1', $names);
            $this->assertContains($owner . 'CollaboratorsItem', $names);
            $this->assertNotContains($owner . 'ReviewersItem', $names);
        }
    }

    public function testSingleSuccessKeepsItsShortNameBesideNamedOrInlineFallbackErrors(): void
    {
        $value = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]];
        $error = ['type' => 'object', 'properties' => ['message' => ['type' => 'string']]];

        foreach ([false, true] as $named) {
            [, $names] = $this->resolve([
                '/value' => ['get' => ['operationId' => 'getValue', 'responses' => [
                    '200' => $this->response($value),
                    'default' => $this->response($named ? ['$ref' => '#/components/schemas/Error'] : $error),
                ]]],
            ], ['Error' => $error]);

            $this->assertContains('GetValueResponse', $names);
            $this->assertContains($named ? 'Error' : 'GetValueResponseDefault', $names);
            $this->assertNotContains('GetValueResponse200', $names);
        }
    }

    public function testInputAndOutputShareOneBaseNamingDecision(): void
    {
        $calls = [];
        $reference = ['$ref' => '#/components/schemas/Pet'];
        [$model, $names] = $this->resolve([
            '/pets' => ['post' => [
                'operationId' => 'createPet',
                'requestBody' => ['content' => ['application/json' => ['schema' => $reference]]],
                'responses' => ['200' => $this->response($reference)],
            ]],
        ], ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]], static function (Naming $naming) use (&$calls): void {
            $naming->resolveUsing(static function (string $name, NameKind $kind) use (&$calls): ?string {
                if ($kind === NameKind::Schema) {
                    $calls[] = $name;

                    return 'Animal';
                }

                return null;
            });
        });
        $resolver = new SchemaNameResolver(new NameResolver($model->definition->naming));
        $api = $model->sources['default'];
        $bases = [];

        foreach ($api->schemas as $key => $node) {
            if ($node->object !== null) {
                $primary = $resolver->primary($node, $api->registry);
                $this->assertSame('/components/schemas/Pet', $primary->address->pointer);
                $bases[] = $resolver->base($names[$key], $primary);
            }
        }

        $this->assertSame(['Animal', 'Animal'], $bases);
        $this->assertSame(['Pet'], $calls);
    }

    public function testAnonymousInheritedDispatchUsesItsConcreteRootName(): void
    {
        $schema = ['allOf' => [
            ['$ref' => '#/components/schemas/Dog'],
            ['properties' => ['trace' => ['type' => 'string']]],
        ]];
        [$model, $names] = $this->resolve([
            '/value' => ['get' => ['operationId' => 'getValue', 'responses' => ['200' => $this->response($schema)]]],
        ], [
            'Pet' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'discriminator' => ['propertyName' => 'kind']],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
        ]);
        $use = $model->sources['default']->operations[0]->responses->branches[0]->value->path->schema;

        $this->assertSame('Dog', $names[$use->key()]);
    }

    public function testAnnotationOnlyAllOfSiblingsDoNotHideTheNamedSchema(): void
    {
        $schema = ['allOf' => [
            ['description' => 'Use the route policy instead.'],
            ['$ref' => '#/components/schemas/Policy'],
            ['deprecated' => true],
        ]];
        [$model, $names] = $this->resolve([
            '/policy' => ['get' => ['operationId' => 'getPolicy', 'responses' => ['200' => $this->response($schema)]]],
        ], ['Policy' => ['type' => 'object', 'properties' => ['origin' => ['type' => 'string']]]]);
        $api = $model->sources['default'];
        $use = $api->operations[0]->responses->branches[0]->value->path->schema;
        $node = $api->schemas[$use->key()];

        $this->assertSame('Policy', $names[$use->key()]);
        $this->assertSame('/components/schemas/Policy', $node->composition->primary->address->pointer);
        $this->assertCount(5, $node->composition->branches);
    }

    public function testPropertyNamesUseTheirDeclarationsRatherThanAdditionalConstraints(): void
    {
        $locations = [];
        [$model, $semantic] = $this->resolve([
            '/value' => ['get' => ['operationId' => 'getValue', 'responses' => ['200' => $this->response(['$ref' => '#/components/schemas/Value'])]]],
        ], ['Value' => ['allOf' => [
            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            ['properties' => ['display.name' => ['type' => 'string'], 'hidden' => ['type' => 'string', 'writeOnly' => true], '0' => true]],
        ]]], static function (Naming $naming) use (&$locations): void {
            $naming->property('Value', 'display.name', 'label');
            $naming->resolveUsing(static function (string $name, NameKind $kind, SourceNode $source) use (&$locations): ?string {
                if ($kind === NameKind::Property) {
                    $locations[] = $source->location->pointer;
                }

                return null;
            });
        });
        $names = new NameResolver($model->definition->naming);
        $resolver = new SchemaNameResolver($names);
        $api = $model->sources['default'];
        $root = $api->operations[0]->responses->branches[0]->value->path->schema;
        $node = $api->schemas[$root->key()];
        $expected = [0 => 'value0', 'display.name' => 'label'];

        $this->assertSame($expected, $resolver->properties($node, $semantic[$root->key()]));
        $this->assertSame($expected, $resolver->properties($node, $semantic[$root->key()]));
        $this->assertSame(['/components/schemas/Value/allOf/1/properties/0'], $locations);
        $names->validate();
    }

    public function testNormalizedPropertyCollisionsReportBothOriginalNames(): void
    {
        [$model, $semantic] = $this->resolve([
            '/value' => ['get' => ['operationId' => 'getValue', 'responses' => ['200' => $this->response([
                'type' => 'object', 'properties' => ['display-name' => ['type' => 'string'], 'display.name' => ['type' => 'string']],
            ])]]],
        ]);
        $api = $model->sources['default'];
        $root = $api->operations[0]->responses->branches[0]->value->path->schema;

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('displayName');
        $this->expectExceptionMessage('/properties/display-name');
        $this->expectExceptionMessage('/properties/display.name');
        (new SchemaNameResolver(new NameResolver($model->definition->naming)))->properties($api->schemas[$root->key()], $semantic[$root->key()]);
    }

    /**
     * Compile real operation roots before assigning semantic schema names.
     *
     * @return array{SdkModel, array<string, string>}
     */
    private function resolve(array $paths, array $schemas = [], ?Closure $naming = null): array
    {
        $layout = $this->packageLayout();
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Naming', 'version' => '1'],
            'paths' => $paths, 'components' => ['schemas' => (object) $schemas],
        ]);
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($naming !== null) {
            $definition->naming($naming);
        }

        $configuration = $definition->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, new TypeSelector($configuration->types));

        return [$model, (new SchemaNameResolver(new NameResolver($configuration->naming)))->resolve($model)];
    }

    /**
     * Describe an ordinary JSON response with an inline or referenced schema.
     */
    private function response(array $schema): array
    {
        return ['description' => 'Result', 'content' => ['application/json' => ['schema' => $schema]]];
    }
}
