<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_exists;
use function array_map;
use function dirname;
use function json_encode;
use function str_starts_with;
use function symlink;

class ReferenceResolverTest extends TestCase
{
    public function testOperationReferenceStubsDoNotDeclareIdentifiersFromTheirSiblings(): void
    {
        $resolver = $this->resolver(['paths' => ['/pets' => ['get' => [
            '$ref' => 'operation.yaml',
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$id' => 123]]]],
        ]]]], ['operation.yaml' => "operationId: listPets\nresponses: {}\n"]);
        $operation = $resolver->resolve($resolver->entry()->get('paths')->get('/pets')->get('get')->get('$ref'), ReferenceKind::Operation);

        $this->assertSame('listPets', $operation->node->get('operationId')->value);
    }

    public function testAdditionalOperationSchemasParticipateInIdentifierDiscoveryOnlyIn32(): void
    {
        $resolver = $this->resolver([
            'openapi' => '3.2.0',
            'paths' => ['/pets' => ['additionalOperations' => ['COPY' => ['responses' => ['200' => [
                'content' => ['application/json' => ['schema' => ['$anchor' => 'CopyResult', 'type' => 'string']]],
            ]]]]]],
            'components' => ['schemas' => ['Result' => ['$ref' => '#CopyResult']]],
        ]);
        $result = $resolver->resolve($this->schema($resolver, 'Result')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/paths/~1pets/additionalOperations/COPY/responses/200/content/application~1json/schema', $result->address->pointer);
    }

    public function testReferencesUsePatchedPositionsWithoutLosingOriginalDiagnostics(): void
    {
        $source = OpenApiSource::file('api.json')
            ->patch(SpecPatch::remove('/components/schemas/Variants/anyOf/0', ['type' => 'integer'], 'Remove obsolete variant'))
            ->patch(SpecPatch::add('/components/schemas/Variants/anyOf/-', ['type' => 'boolean'], 'Add new variant'));
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Variants' => ['anyOf' => [['type' => 'integer'], ['type' => 'string']]],
            'First' => ['$ref' => '#/components/schemas/Variants/anyOf/0'],
            'Second' => ['$ref' => '#/components/schemas/Variants/anyOf/1'],
        ]]], source: $source);
        $first = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
        $second = $resolver->resolve($this->schema($resolver, 'Second')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('string', $first->node->get('type')->value);
        $this->assertSame('boolean', $second->node->get('type')->value);
        $this->assertSame('/components/schemas/Variants/anyOf/0', $first->address->pointer);
        $this->assertSame('/components/schemas/Variants/anyOf/1', $first->node->location->pointer);
        $this->assertSame($first->node->location->pointer, $second->node->location->pointer);
        $this->assertNotSame($first->address->key(), $second->address->key());
    }

    public function testPointerEscapingAndRecursiveReferencesKeepOneTargetIdentity(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => '#/components/schemas/a~1b~0c%25one'],
            'a/b~c%one' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/components/schemas/a~1b~0c%25one']]],
        ]]]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
        $recursive = $resolver->resolve($target->get('properties')->get('next')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/a~1b~0c%one', $target->address->pointer);
        $this->assertSame($target->address->key(), $recursive->address->key());
        $this->assertSame($target->node, $recursive->node);
    }

    public function testFirstNamedReferenceFindsAnAnchorInAStandaloneYamlSchema(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Pet' => ['$ref' => 'pet.yaml#Pet'],
        ]]], ['pet.yaml' => "type: object\n\$defs:\n  pet:\n    \$anchor: Pet\n    type: string\n"]);
        $target = $resolver->resolve($this->schema($resolver, 'Pet')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame($this->tempDir . '/pet.yaml', $target->address->file);
        $this->assertSame('/$defs/pet', $target->address->pointer);
        $this->assertSame('string', $target->node->get('type')->value);
    }

    public function testLookupDoesNotReadUnknownDocumentsOrCacheMisses(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Model' => ['$ref' => 'model.yaml#Value'],
            'Missing' => ['$ref' => 'missing.yaml'],
            'Invalid' => ['$ref' => 'invalid.yaml'],
        ]]], [
            'model.yaml' => "\$anchor: Value\ntype: string\n",
            'invalid.yaml' => "invalid: [\xff",
        ]);

        foreach (['Model', 'Missing', 'Invalid'] as $name) {
            $this->assertNull($resolver->find($this->schema($resolver, $name)->get('$ref'), ReferenceKind::Schema));
        }

        $reference = $this->schema($resolver, 'Model')->get('$ref');
        $target = $resolver->resolve($reference, ReferenceKind::Schema);
        $found = $resolver->find($reference, ReferenceKind::Schema);

        $this->assertSame($target->address->key(), $found->address->key());
        $this->assertSame($target->node, $found->node);
    }

    public function testLookupSharesPointerAndDeclaredIdentifierResolution(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Pointer' => ['$ref' => '#/components/schemas/Value'],
            'Resource' => ['$ref' => 'https://provider.example/value'],
            'Anchor' => ['$ref' => 'https://provider.example/value#Value'],
            'Value' => ['$id' => 'https://provider.example/value', '$anchor' => 'Value', 'type' => 'string'],
        ]]]);
        $value = $this->schema($resolver, 'Value');

        foreach (['Pointer', 'Resource', 'Anchor'] as $name) {
            $found = $resolver->find($this->schema($resolver, $name)->get('$ref'), ReferenceKind::Schema);
            $this->assertSame($value->address->key(), $found->address->key());
            $this->assertSame($value->node, $found->node);
        }
    }

    public function testConfiguredUrisUseTheSchemaBaseWithoutChangingItsSourceNode(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Model' => ['$id' => 'https://provider.example/models/parent', 'type' => 'object'],
            'Child' => ['$id' => 'https://provider.example/models/child', 'type' => 'string'],
        ]]]);
        $context = $this->schema($resolver, 'Model');
        $target = $resolver->resolveUri('child', $context, ReferenceKind::Schema);

        $this->assertSame($this->schema($resolver, 'Child')->node, $target->node);
        $this->assertSame('object', $context->get('type')->node->value);
        $this->assertNull($context->get('$ref'));
    }

    public function testDeepPointerInheritsTheStandaloneRootIdentifier(): void
    {
        $source = OpenApiSource::file('api.json')->alias('https://provider.example/models/other.json', 'remote/value.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Pet' => ['$ref' => 'models.json#/$defs/Pet'],
        ]]], [
            'models.json' => '{"$id":"https://provider.example/models/root.json","$defs":{"Pet":{"$ref":"other.json"}}}',
            'remote/value.yaml' => "type: string\n",
        ], $source);
        $pet = $resolver->resolve($this->schema($resolver, 'Pet')->get('$ref'), ReferenceKind::Schema);
        $value = $resolver->resolve($pet->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('https://provider.example/models/root.json', (string) $resolver->scope($pet)->base);
        $this->assertSame($this->tempDir . '/remote/value.yaml', $value->address->file);
    }

    public function testAliasesDoNotChangeTheDefaultBaseAndPreserveTargetIdentity(): void
    {
        $source = OpenApiSource::file('api.json')
            ->alias('https://provider.example/models.json', 'local/models.yaml')
            ->alias('https://mirror.example/other-name.json', 'local/models.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => 'https://provider.example/models.json#/Pet'],
            'Second' => ['$ref' => 'https://mirror.example/other-name.json#/Pet'],
        ]]], [
            'local/models.yaml' => "Pet:\n  \$ref: other.yaml\n",
            'local/other.yaml' => "type: integer\n",
        ], $source);
        $first = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
        $second = $resolver->resolve($this->schema($resolver, 'Second')->get('$ref'), ReferenceKind::Schema);
        $value = $resolver->resolve($first->get('$ref'), ReferenceKind::Schema);

        $this->assertSame($first->address->key(), $second->address->key());
        $this->assertSame($this->tempDir . '/local/other.yaml', $value->address->file);
        $this->assertSame('integer', $value->node->get('type')->value);
    }

    public function testDeclaredResourcesAndAnchorsResolveToTheSameCurrentNode(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => 'https://provider.example/model#/$defs/Value'],
            'Second' => ['$ref' => 'https://provider.example/model#Value'],
            'Model' => ['$id' => 'https://provider.example/model#', '$defs' => [
                'Value' => ['$anchor' => 'Value', 'type' => 'string'],
            ]],
        ]]]);
        $first = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
        $second = $resolver->resolve($this->schema($resolver, 'Second')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/Model/$defs/Value', $first->address->pointer);
        $this->assertSame($first->address->key(), $second->address->key());
    }

    public function testAnchorsBelongToTheirNearestDeclaredResource(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Document' => ['$ref' => 'model.yaml'],
            'Wrong' => ['$ref' => 'model.yaml#Pet'],
            'Right' => ['$ref' => 'https://provider.example/pet#Pet'],
        ]]], ['model.yaml' => "\$defs:\n  pet:\n    \$id: https://provider.example/pet\n    \$anchor: Pet\n    type: string\n"]);
        $document = $resolver->resolve($this->schema($resolver, 'Document')->get('$ref'), ReferenceKind::Schema);

        try {
            $resolver->resolve($this->schema($resolver, 'Wrong')->get('$ref'), ReferenceKind::Schema);
            $this->fail('The anchor belongs to the nested resource, not the containing document.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString('Use a JSON pointer', $exception->getMessage());
        }

        $target = $resolver->resolve($this->schema($resolver, 'Right')->get('$ref'), ReferenceKind::Schema);
        $this->assertSame($document->get('$defs')->get('pet')->address->key(), $target->address->key());
    }

    public function testOrdinaryReferencesCanUseDynamicAnchorNamesStatically(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => '#Node'],
            'Node' => ['$dynamicAnchor' => 'Node', 'type' => 'string'],
        ]]]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/Node', $target->address->pointer);
    }

    public function testIndexesInlineResponseSchemasWithoutReadingExtensionOrExampleReferences(): void
    {
        $resolver = $this->resolver([
            'paths' => [
                '/pets' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => [
                    'schema' => ['$anchor' => 'Pet', 'type' => 'object'],
                    'example' => ['$anchor' => 'Pet', '$ref' => 'missing.json'],
                ]]]]]],
                'x-sample' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => [
                    'schema' => ['$anchor' => 'Pet'],
                ]]]]]],
            ],
            'components' => ['schemas' => [
                'First' => ['$ref' => '#Pet'],
                'Unused' => ['type' => ['not a valid type'], 'default' => ['$anchor' => 'Pet'], 'x-sample' => ['$anchor' => 'Pet']],
            ]],
        ]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/paths/~1pets/get/responses/200/content/application~1json/schema', $target->address->pointer);
    }

    public function testMixedNestedBundlesDoNotAssignSchemaKindToSiblings(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => 'bundle.json#/schemas/Pet'],
        ]]], ['bundle.json' => '{"schemas":{"Pet":{"type":"string"}},"sample":{"$id":123}}']);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/schemas/Pet', $target->address->pointer);
        $this->assertSame('string', $target->node->get('type')->value);
    }

    public function testReferencedPathItemsDiscoverInlineSchemasInTheSelectedSubtree(): void
    {
        $resolver = $this->resolver(['paths' => ['/pets' => ['$ref' => 'paths.yaml#/Pets']]], [
            'paths.yaml' => <<<'YAML'
                Pets:
                  get:
                    parameters:
                      - name: filter
                        in: query
                        content:
                          application/json:
                            schema:
                              $ref: '#Filter'
                    responses:
                      '200':
                        content:
                          application/json:
                            schema:
                              $anchor: Filter
                              type: string
                Sample:
                  $id: 123
                YAML,
        ]);
        $path = $resolver->resolve($resolver->entry()->get('paths')->get('/pets')->get('$ref'), ReferenceKind::PathItem);
        $schema = $path->get('get')->get('parameters')->get(0)->get('content')->get('application/json')->get('schema');
        $target = $resolver->resolve($schema->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/Pets/get/responses/200/content/application~1json/schema', $target->address->pointer);
        $this->assertSame('string', $target->node->get('type')->value);
    }

    public function testReferenceObjectSiblingsDoNotContributeSchemaIdentifiers(): void
    {
        $resolver = $this->resolver(['components' => [
            'schemas' => ['Value' => ['$anchor' => 'Value', 'type' => 'string']],
            'responses' => ['Unused' => [
                '$ref' => 'not-consumed.yaml',
                'content' => ['application/json' => ['schema' => ['$anchor' => 'Value']]],
            ]],
        ]]);

        $this->assertSame(OpenApiVersion::OpenApi31, $resolver->version($resolver->entry()));
    }

    #[DataProvider('referenceMethods')]
    public function testConfiguredSourceRootAllowsExplicitAliasesButNotRelativeEscapes(string $method): void
    {
        $this->files->makeDirectory($this->tempDir . '/specs');
        $references = [
            'Relative' => '../model.yaml',
            'Pointer' => '../model.yaml#/$defs/Value',
            'AbsoluteUri' => (string) (new SourceAddress($this->tempDir . '/model.yaml'))->uri(),
            'AbsolutePath' => $this->tempDir . '/model.yaml',
            'Alias' => 'https://provider.example/model',
        ];
        $this->files->put($this->tempDir . '/specs/api.json', json_encode([
            'openapi' => '3.1.0',
            'components' => ['schemas' => array_map(static fn (string $reference): array => ['$ref' => $reference], $references)],
        ], JSON_THROW_ON_ERROR));
        $this->files->put($this->tempDir . '/model.yaml', "type: object\n\$defs:\n  Value:\n    type: string\n");
        $configuration = OpenApiSource::file('specs/api.json')->alias('https://provider.example/model', 'model.yaml')->freeze($this->tempDir . '/sdk.php');
        $resolver = new ReferenceResolver(new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader)), new SourceStructure);
        $schemas = $resolver->entry()->get('components')->get('schemas');

        foreach (['Relative', 'Pointer', 'AbsoluteUri', 'AbsolutePath', 'Alias', 'Relative', 'Pointer', 'AbsoluteUri', 'AbsolutePath'] as $name) {
            if ($name === 'Alias') {
                $target = $resolver->resolve($schemas->get($name)->get('$ref'), ReferenceKind::Schema);
                $this->assertSame($this->tempDir . '/model.yaml', $target->address->file);
                $this->assertSame($target->node, $resolver->{$method}($schemas->get($name)->get('$ref'), ReferenceKind::Schema)->node);

                continue;
            }

            try {
                $resolver->{$method}($schemas->get($name)->get('$ref'), ReferenceKind::Schema);
                $this->fail('The unaliased reference must remain unauthorized after loading the alias.');
            } catch (InvalidOpenApiException $exception) {
                $this->assertSame('/components/schemas/' . $name . '/$ref', $exception->location->pointer);
                $this->assertStringContainsString(str_starts_with($name, 'Absolute') ? 'absolute filesystem retrieval' : 'outside the configured source root', $exception->getMessage());
            }
        }
    }

    public function testAliasedOutOfRootDocumentsCanReferToThemselvesButNotUnaliasedSiblings(): void
    {
        $this->files->makeDirectory($this->tempDir . '/specs');
        $this->files->put($this->tempDir . '/specs/api.json', '{"openapi":"3.1.0","components":{"schemas":{"First":{"$ref":"https://provider.example/model"}}}}');
        $this->files->put($this->tempDir . '/model.yaml', <<<'YAML'
            type: object
            $defs:
              Value:
                type: string
            properties:
              value:
                $ref: '#/$defs/Value'
              sibling:
                $ref: sibling.yaml
            YAML);
        $this->files->put($this->tempDir . '/sibling.yaml', "type: string\n");
        $configuration = OpenApiSource::file('specs/api.json')->alias('https://provider.example/model', 'model.yaml')->freeze($this->tempDir . '/sdk.php');
        $resolver = new ReferenceResolver(new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader)), new SourceStructure);
        $model = $resolver->resolve($resolver->entry()->get('components')->get('schemas')->get('First')->get('$ref'), ReferenceKind::Schema);
        $value = $resolver->resolve($model->get('properties')->get('value')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/$defs/Value', $value->address->pointer);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('outside the configured source root');

        $resolver->resolve($model->get('properties')->get('sibling')->get('$ref'), ReferenceKind::Schema);
    }

    #[DataProvider('referenceMethods')]
    public function testLocalReferencesDoNotFollowSymlinks(string $method): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => ['First' => ['$ref' => 'linked.yaml']]]], ['model.yaml' => "type: string\n"]);
        symlink($this->tempDir . '/model.yaml', $this->tempDir . '/linked.yaml');

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('must not contain symlinks');

        $resolver->{$method}($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
    }

    /**
     * Check identical authorization for lookup and retrieval.
     */
    public static function referenceMethods(): array
    {
        return [['find'], ['resolve']];
    }

    public function testUnsupportedDialectRemainsOpaqueEvenWhenAChildIsSelectedByPointer(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => '#/components/schemas/Custom/$defs/Pet'],
            'Custom' => ['$schema' => 'https://provider.example/custom-dialect', '$defs' => [
                'Pet' => ['$id' => 123, 'type' => 'string'],
            ]],
        ]]]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/Custom/$defs/Pet', $target->address->pointer);
        $this->assertFalse($resolver->scope($target)->isSupported());
        $this->assertSame('/components/schemas/Custom/$schema', $resolver->scope($target)->dialect->location->pointer);
    }

    public function testHttp202012DialectDiscoversAnchorsWithoutNetworkRetrieval(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => '#Value'],
            'Container' => ['$schema' => 'http://json-schema.org/draft/2020-12/schema#', '$defs' => [
                'Value' => ['$anchor' => 'Value', 'type' => 'string'],
            ]],
        ]]]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/Container/$defs/Value', $target->address->pointer);
        $this->assertTrue($resolver->scope($target)->isSupported());
        $this->assertSame('string', $target->node->get('type')->value);
    }

    public function testExplicitSchemaDialectsOverrideAnUnsupportedDocumentDefault(): void
    {
        $resolver = $this->resolver([
            'jsonSchemaDialect' => 'https://provider.example/custom',
            'components' => ['schemas' => [
                'Known' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$anchor' => 'Known', 'type' => 'string'],
                'Reference' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$ref' => '#Known'],
                'HiddenReference' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$ref' => '#Hidden'],
                'Implicit' => ['type' => 'object', '$defs' => [
                    'Child' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$anchor' => 'Hidden'],
                ]],
                'Boolean' => true,
                'Explicit' => ['$schema' => 'https://provider.example/another-custom', '$defs' => [
                    'Child' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$anchor' => 'Hidden'],
                ]],
            ]],
        ]);
        $known = $resolver->resolve($this->schema($resolver, 'Reference')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/components/schemas/Known', $known->address->pointer);
        $this->assertTrue($resolver->scope($known)->isSupported());
        $this->assertFalse($resolver->scope($this->schema($resolver, 'Implicit'))->isSupported());
        $this->assertFalse($resolver->scope($this->schema($resolver, 'Boolean'))->isSupported());

        foreach (['Implicit', 'Explicit'] as $name) {
            $child = $resolver->at(new SourceAddress($this->tempDir . '/api.json', '/components/schemas/' . $name . '/$defs/Child'), ReferenceKind::Schema);
            $this->assertFalse($resolver->scope($child)->isSupported());
            $this->assertSame($name === 'Implicit' ? '/jsonSchemaDialect' : '/components/schemas/Explicit/$schema', $resolver->scope($child)->dialect->location->pointer);
        }

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Anchor [Hidden] was not found');

        $resolver->resolve($this->schema($resolver, 'HiddenReference')->get('$ref'), ReferenceKind::Schema);
    }

    public function testStandaloneSchemasDoNotInheritTheReferringDocumentDefault(): void
    {
        $resolver = $this->resolver([
            'jsonSchemaDialect' => 'https://provider.example/custom',
            'components' => ['schemas' => [
                'Reference' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$ref' => 'model.yaml#Value'],
            ]],
        ], ['model.yaml' => "\$anchor: Value\ntype: string\n"]);
        $target = $resolver->resolve($this->schema($resolver, 'Reference')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame($this->tempDir . '/model.yaml', $target->address->file);
        $this->assertTrue($resolver->scope($target)->isSupported());
        $this->assertNull($resolver->scope($target)->dialect);
    }

    #[DataProvider('invalidDocumentDialects')]
    public function testMalformedDocumentDefaultsFailAtTheirOwnField(string|int|null $dialect): void
    {
        try {
            $this->resolver(['jsonSchemaDialect' => $dialect]);
            $this->fail('The invalid document default must be rejected during registration.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/jsonSchemaDialect', $exception->location->pointer);
        }
    }

    /**
     * Supply malformed global dialect defaults rather than unsupported valid URIs.
     */
    public static function invalidDocumentDialects(): array
    {
        return [[null], [123], ['relative.json'], ['https://provider.example/bad%ZZ'], ['https://provider.example/bad name']];
    }

    #[DataProvider('legacyFeatureLines')]
    public function testLegacyFeatureLinesUsePointersWithoutInterpretingSchemaIdentifiers(array $declaration, string $path, OpenApiVersion $version): void
    {
        $schemas = [
            'First' => ['$ref' => '#/' . $path . '/Value'],
            'Value' => ['$id' => 123, '$anchor' => 'invalid name', 'type' => 'string'],
        ];
        $document = $declaration + ($version === OpenApiVersion::Swagger20 ? ['definitions' => $schemas] : ['components' => ['schemas' => $schemas]]);
        $resolver = $this->resolver($document);
        $reference = $resolver->at(new SourceAddress($this->tempDir . '/api.json', '/' . $path . '/First'), ReferenceKind::Schema);
        $target = $resolver->resolve($reference->get('$ref'), ReferenceKind::Schema);

        $this->assertSame($version, $resolver->version($target));
        $this->assertSame('string', $target->node->get('type')->value);
    }

    /**
     * Supply the feature lines that do not interpret schema identifiers.
     */
    public static function legacyFeatureLines(): array
    {
        return [
            [['swagger' => '2.0'], 'definitions', OpenApiVersion::Swagger20],
            [['openapi' => '3.0.4'], 'components/schemas', OpenApiVersion::OpenApi30],
        ];
    }

    public function testOpenApi32QueryOperationsContributeInlineSchemas(): void
    {
        $resolver = $this->resolver([
            'openapi' => '3.2.0',
            'paths' => ['/pets' => ['query' => ['responses' => ['200' => ['content' => ['application/json' => [
                'schema' => ['$anchor' => 'Pet', 'type' => 'string'],
            ]]]]]]],
            'components' => ['schemas' => ['First' => ['$ref' => '#Pet']]],
        ]);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/paths/~1pets/query/responses/200/content/application~1json/schema', $target->address->pointer);
    }

    #[DataProvider('invalidIdentifiers')]
    public function testRejectsMalformedDocumentAddressingBeforeContentSelection(array $schema, string $pointer): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => ['Unused' => $schema]]]);

        try {
            $resolver->entry();
            $this->fail('Invalid addressing metadata must be rejected.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/components/schemas/Unused/' . $pointer, $exception->location->pointer);
        }
    }

    /**
     * Supply invalid identifiers whose meaning cannot be deferred to a consumer.
     */
    public static function invalidIdentifiers(): array
    {
        return [
            [['$id' => 123], '$id'],
            [['$id' => 'model.json#named'], '$id'],
            [['$id' => 'model with spaces.json'], '$id'],
            [['$id' => 'model%ZZ.json'], '$id'],
            [['$anchor' => 'invalid name'], '$anchor'],
            [['$anchor' => 123], '$anchor'],
            [['$dynamicAnchor' => 'invalid name'], '$dynamicAnchor'],
        ];
    }

    public function testRejectsDuplicateDeclaredIdentities(): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$id' => 'urn:provider:shared'],
            'Second' => ['$id' => 'urn:provider:shared'],
        ]]]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Source identifier [urn:provider:shared] also identifies');

        $resolver->entry();
    }

    public function testDeclarationsCannotOverrideConfiguredAliasesBeforeTheirFilesLoad(): void
    {
        $source = OpenApiSource::file('api.json')->alias('https://provider.example/model', 'model.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Conflicting' => ['$id' => 'https://provider.example/model', 'type' => 'integer'],
        ]]], ['model.yaml' => "type: string\n"], $source);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('conflicts with the configured document alias');

        $resolver->entry();
    }

    public function testAnAliasAndRootIdentifierCanNameTheSameDocument(): void
    {
        $source = OpenApiSource::file('api.json')->alias('https://provider.example/model', 'model.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'First' => ['$ref' => 'https://provider.example/model#/$defs/Value'],
        ]]], ['model.yaml' => "\$id: https://provider.example/model\n\$defs:\n  Value:\n    type: string\n"], $source);
        $target = $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);

        $this->assertSame('/$defs/Value', $target->address->pointer);
        $this->assertSame('string', $target->node->get('type')->value);
    }

    public function testExplicitlyPatchedInputUrisAreReservedBeforeDiscovery(): void
    {
        $source = OpenApiSource::file('api.json')->patch(SpecPatch::add('/description', 'Corrected', 'Supply description'), 'model.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Conflicting' => ['$id' => 'model.yaml', 'type' => 'integer'],
        ]]], ['model.yaml' => "type: string\n"], $source);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('also identifies');

        $resolver->entry();
    }

    public function testLaterDocumentLoadsCannotOverrideAnExistingDeclaration(): void
    {
        $source = OpenApiSource::file('api.json')->alias('https://provider.example/model', 'model.yaml');
        $resolver = $this->resolver(['components' => ['schemas' => [
            'Declared' => ['$id' => 'model.yaml', 'type' => 'integer'],
            'First' => ['$ref' => 'https://provider.example/model'],
        ]]], ['model.yaml' => "type: string\n"], $source);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('also identifies');

        $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
    }

    #[DataProvider('invalidReferences')]
    public function testReferenceFailuresIdentifyTheReferringNode(string|int $reference, string $message): void
    {
        $resolver = $this->resolver(['components' => ['schemas' => ['First' => ['$ref' => $reference]]]]);

        try {
            $resolver->resolve($this->schema($resolver, 'First')->get('$ref'), ReferenceKind::Schema);
            $this->fail('The invalid reference must be rejected.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/components/schemas/First/$ref', $exception->location->pointer);
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * Supply meaningful URI, pointer, confinement and missing-target failures.
     */
    public static function invalidReferences(): array
    {
        return [
            [123, 'A reference must be a URI string.'],
            ['https://provider.example/missing.json', 'explicit local source alias'],
            ['file:///tmp/other.json', 'absolute filesystem retrieval'],
            ['/tmp/other.json', 'absolute filesystem retrieval'],
            ['../other.json', 'outside the SDK component'],
            ['%2e%2e/other.json', 'outside the SDK component'],
            ['missing.json', 'does not exist'],
            ['#/components/schemas/Missing', 'does not identify an existing value'],
            ['#/components/schemas/bad~2escape', 'Invalid JSON pointer'],
            ['#Unknown', 'Use a JSON pointer'],
            ['#/bad%escape', 'valid URI escaping'],
        ];
    }

    /**
     * Write a committed-style provider tree and construct the real source pipeline.
     *
     * @param array<string, mixed> $document
     * @param array<string, string> $documents
     */
    private function resolver(array $document, array $documents = [], ?OpenApiSource $source = null): ReferenceResolver
    {
        if (! array_key_exists('swagger', $document)) {
            $document['openapi'] ??= '3.1.0';
        }

        foreach ($documents as $file => $contents) {
            $this->files->ensureDirectoryExists(dirname($this->tempDir . '/' . $file));
            $this->files->put($this->tempDir . '/' . $file, $contents);
        }

        return $this->loadReferences($document, $source ?? OpenApiSource::file('api.json'))[0];
    }

    /**
     * Select an entry schema through its current document address.
     */
    private function schema(ReferenceResolver $resolver, string $name): SourceTarget
    {
        return $resolver->at((new SourceAddress($this->tempDir . '/api.json'))->child('components')->child('schemas')->child($name), ReferenceKind::Schema);
    }
}
