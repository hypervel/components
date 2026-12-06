<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\FormSchemaCompiler;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;

class FormSchemaCompilerTest extends TestCase
{
    #[DataProvider('declarationRoots')]
    public function testFormDeclarationIdentityFollowsOnlyTransparentWrappers(array $schema, string $pointer): void
    {
        [$compiler, $content] = $this->prepare($schema, schemas: [
            'Upload' => [
                'type' => 'object',
                'description' => 'Upload an image.',
                'deprecated' => true,
                'properties' => ['image' => ['type' => 'string', 'format' => 'binary']],
            ],
        ]);
        $form = $compiler->compile($content, $content->type);

        $this->assertSame($pointer, $form->primary->rawSource->address->pointer);
        $this->assertSame(['image'], \array_keys($form->shape->properties));

        if ($pointer === '/components/schemas/Upload') {
            $this->assertSame('Upload an image.', $form->primary->description);
            $this->assertTrue($form->primary->deprecated);
        }
    }

    /**
     * Keep named declarations distinct from anonymous compositions with local requirements.
     */
    public static function declarationRoots(): iterable
    {
        yield 'reference' => [['$ref' => '#/components/schemas/Upload'], '/components/schemas/Upload'];
        yield 'single allOf' => [['allOf' => [['$ref' => '#/components/schemas/Upload']]], '/components/schemas/Upload'];
        yield 'local required' => [
            ['$ref' => '#/components/schemas/Upload', 'required' => ['image']],
            '/paths/~1upload/post/requestBody/content/multipart~1form-data/schema',
        ];
    }

    public function testFieldsUseSourceConjunctionsAndPruneReadOnlyEncodingsBeforeReadingThem(): void
    {
        $this->files->put($this->tempDir . '/base.yaml', "type: object\nproperties:\n  id:\n    readOnly: true\n    type: string\n  metadata:\n    type: object\n    properties:\n      child:\n        \$ref: missing.yaml\nrequired: [id, metadata]\n");
        [$compiler, $content, $sources] = $this->prepare([
            'allOf' => [['$ref' => 'base.yaml'], [
                'type' => 'object',
                'properties' => ['file' => ['type' => 'string', 'format' => 'binary']],
                'additionalProperties' => ['type' => ['string', 'object']],
                'required' => ['file', 'extra'],
            ]],
        ], ['id' => false, 'metadata' => ['contentType' => 'application/json']]);
        $form = $compiler->compile($content, $content->type);

        $this->assertSame(['file', 'metadata'], \array_keys($form->shape->properties));
        $this->assertSame(['extra', 'file', 'metadata'], $form->shape->required);
        $this->assertSame(['id'], $form->shape->excluded);
        $this->assertSame(['metadata'], \array_keys($form->encodings));
        $this->assertSame('application/json', $form->encodings['metadata']->contentTypes[0]->value);
        $this->assertCount(2, $form->shape->properties['metadata']);
        $this->assertSame(['string', 'object'], $form->shape->additionalProperties[0]->node->get('type')->toNative());
        $this->assertCount(2, $sources->documents());
    }

    public function testBranchLocalClosedMembershipStillExcludesForeignFields(): void
    {
        [$compiler, $content] = $this->prepare([
            'allOf' => [
                ['type' => 'object', 'properties' => ['shared' => ['type' => 'string']], 'additionalProperties' => false],
                ['type' => 'object', 'properties' => ['shared' => ['type' => 'string'], 'excluded' => ['$ref' => 'missing.yaml']]],
            ],
        ], ['excluded' => false]);
        $form = $compiler->compile($content, $content->type);

        $this->assertSame(['shared'], \array_keys($form->shape->properties));
        $this->assertSame(['excluded'], $form->shape->excluded);
        $this->assertFalse($form->shape->additionalProperties);
        $this->assertSame([], $form->encodings);
        $this->assertCount(1, $form->shape->warnings);
    }

    public function testAdditionalFieldSchemasDoNotInventDeclaredEncodingKeys(): void
    {
        [$compiler, $content] = $this->prepare(['type' => 'object', 'additionalProperties' => ['type' => 'string']], [
            'missing' => ['contentType' => 'text/plain'],
        ]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('must name a declared schema property');
        $compiler->compile($content, $content->type);
    }

    public function testPresenceAlternativesRetainFormFieldsAndCommonRequirements(): void
    {
        [$compiler, $content] = $this->prepare([
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'readOnly' => true],
                'first' => ['type' => 'string'],
                'second' => ['type' => 'string'],
            ],
            'additionalProperties' => ['type' => 'string'],
            'allOf' => [['anyOf' => [
                ['required' => ['id', 'common', 'first']],
                ['allOf' => [['required' => ['id', 'common', 'second']]]],
            ]]],
        ], ['id' => false]);
        $form = $compiler->compile($content, $content->type);

        $this->assertSame(['first', 'second'], \array_keys($form->shape->properties));
        $this->assertSame(['common'], $form->shape->required);
        $this->assertSame(['id'], $form->shape->excluded);
        $this->assertSame([], $form->encodings);
        $this->assertCount(1, $form->presenceGroups);
        $this->assertSame([['common', 'first', 'id'], ['common', 'id', 'second']], array_map(array_keys(...), $form->presenceGroups[0]->alternatives));
    }

    #[DataProvider('unknownStructures')]
    public function testUnknownOrNonObjectContainersCannotBecomeFormFields(mixed $schema, string $reason): void
    {
        [$compiler, $content] = $this->prepare($schema);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($reason);
        $compiler->compile($content, $content->type);
    }

    /**
     * Cover source structures for which a leaf mapping cannot invent a form layout.
     */
    public static function unknownStructures(): iterable
    {
        yield [null, 'declared object schema'];
        yield [(object) [], 'known object shape'];
        yield [['type' => 'array', 'items' => ['type' => 'string']], 'known object shape'];
        yield [['type' => ['object', 'string']], 'known object shape'];
        yield [false, 'known object shape'];
        yield [['$schema' => 'https://example.test/dialect', 'type' => 'object'], 'opaque dialect'];
        yield [['type' => 'object', 'oneOf' => [['properties' => ['a' => ['type' => 'string']]], ['properties' => ['b' => ['type' => 'string']]]]], 'without structural keywords or alternatives'];
        yield [['type' => 'object', 'patternProperties' => ['^a' => ['type' => 'string']]], 'without structural keywords or alternatives'];
    }

    /**
     * Build a form compiler with real source and schema collaborators.
     */
    private function prepare(mixed $schema, array $encodings = [], array $schemas = []): array
    {
        $content = ['encoding' => (object) $encodings];

        if ($schema !== null) {
            $content['schema'] = $schema;
        }

        $document = ['openapi' => '3.1.2', 'paths' => ['/upload' => ['post' => [
            'requestBody' => ['content' => ['multipart/form-data' => $content]],
        ]]], 'components' => ['schemas' => (object) $schemas]];
        [$references, $sources] = $this->loadReferences($document);
        $media = new MediaNormalizer;
        $target = $references->entry()->get('paths')->get('/upload')->get('post')->get('requestBody')->get('content');
        $content = $media->content($target)[0];
        $compiler = new FormSchemaCompiler(
            $references,
            new SchemaResolver($references, new SchemaNormalizer),
            new ObjectNormalizer,
            new EncodingNormalizer($references, new HeaderNormalizer($media)),
        );

        return [$compiler, $content, $sources];
    }
}
