<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\DiscriminatorCaseResolver;
use Hypervel\SdkGenerator\Generation\DiscriminatorResolver;
use Hypervel\SdkGenerator\Generation\EnumResolver;
use Hypervel\SdkGenerator\Generation\ExternalCompositionResolver;
use Hypervel\SdkGenerator\Generation\FormCompiler;
use Hypervel\SdkGenerator\Generation\FormContentTypeResolver;
use Hypervel\SdkGenerator\Generation\FormSchemaCompiler;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaGraph;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\RequestBodyNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function iterator_to_array;

class FormCompilerTest extends TestCase
{
    public function testFormFieldsKeepTheirCodecsAndOnlyConvertedValuesEnterTheSchemaGraph(): void
    {
        [$compiler, $body, $media, $sources] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'label' => ['type' => 'string', 'format' => 'date-time'],
                    'records' => ['type' => 'array', 'items' => ['type' => 'object']],
                    'image' => ['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]],
                    'files' => ['type' => ['array', 'null'], 'items' => ['$ref' => 'unloaded-file.json']],
                    'hidden' => ['type' => 'string', 'readOnly' => true],
                ],
                'required' => ['image', 'hidden'],
                'anyOf' => [['required' => ['label']], ['required' => ['records']]],
                'additionalProperties' => ['type' => 'integer'],
            ],
            'encoding' => ['image' => ['contentType' => 'image/png'], 'files' => ['contentType' => 'image/png'], 'hidden' => false],
        ]]]]);
        $form = $compiler->compile($body, $media);

        $this->assertSame(['files', 'image', 'label', 'records'], \array_keys($form->fields));
        $this->assertSame(['image'], $form->required);
        $this->assertSame(['hidden'], $form->excluded);
        $this->assertSame([['label'], ['records']], array_map(array_keys(...), $form->presenceGroups[0]->alternatives));
        $this->assertSame(ValueCodec::Raw, $form->fields['image']->codec);
        $this->assertSame(ValueCodec::Text, $form->fields['label']->codec);
        $this->assertSame(ValueCodec::Json, $form->fields['records']->codec);
        $this->assertSame(['array'], $form->fields['records']->types);
        $this->assertSame(ValueCodec::Raw, $form->fields['files']->codec);
        $this->assertSame(['array', 'null'], $form->fields['files']->types);
        $this->assertSame(ValueCodec::Text, $form->additionalFields->codec);
        $uses = iterator_to_array($form->schemaUses(), false);
        $this->assertSame([
            $form->fields['label']->schema,
            $form->fields['records']->schema,
            $form->additionalFields->schema,
        ], $uses);
        $this->assertCount(1, $sources->documents());
    }

    #[DataProvider('fieldCodecs')]
    public function testExplicitContentTypesAndStylesChooseTheFieldCodec(array $encoding, ValueCodec $expected, array $types): void
    {
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => ['value' => ['type' => 'string']], 'additionalProperties' => false],
            'encoding' => ['value' => $encoding],
        ]]]]);
        $field = $compiler->compile($body, $media)->fields['value'];

        $this->assertSame($expected, $field->codec);
        $this->assertSame($types, array_column($field->contentTypes, 'value'));

        if ($expected === ValueCodec::Style) {
            $this->assertSame('form', $field->style);
            $this->assertTrue($field->explode);
        }
    }

    /**
     * Distinguish text, JSON, raw alternatives and explicit style serialization.
     */
    public static function fieldCodecs(): iterable
    {
        yield [['contentType' => 'text/plain;charset=utf-8'], ValueCodec::Text, ['text/plain;charset=utf-8']];
        yield [['contentType' => 'application/problem+json'], ValueCodec::Json, ['application/problem+json']];
        yield [['contentType' => 'application/xml'], ValueCodec::Raw, ['application/xml']];
        yield [['contentType' => 'image/*'], ValueCodec::Raw, ['image/*']];
        yield [['contentType' => 'image/png,image/jpeg'], ValueCodec::Raw, ['image/png', 'image/jpeg']];
        yield [['explode' => true, 'contentType' => false], ValueCodec::Style, []];
    }

    public function testHeadersBelongToTheirFieldEvenWhenTheValueUsesJson(): void
    {
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => ['metadata' => ['type' => 'object']]],
            'encoding' => ['metadata' => ['headers' => ['X-Checksum' => ['schema' => ['type' => 'string'], 'required' => true]]]],
        ]]]]);
        $field = $compiler->compile($body, $media)->fields['metadata'];

        $this->assertSame(ValueCodec::Json, $field->codec);
        $this->assertTrue($field->headers['x-checksum']->required);
    }

    public function testDefaultsLeaveAdapterOwnedMetadataAloneAndExplicitEncodingBypassesDefaultInspection(): void
    {
        $pointer = '/paths/~1upload/post/requestBody/content/multipart~1form-data/schema/properties/';
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => [
                'metadata' => ['type' => 'object', 'properties' => [], 'format' => []],
                'scalar' => ['type' => 'string', 'enum' => []],
                'custom' => ['$schema' => 'https://example.test/custom', 'type' => 'provider-value'],
                'styled' => ['type' => 'string', 'contentEncoding' => 'base64'],
            ], 'additionalProperties' => false],
            'encoding' => ['custom' => ['contentType' => 'application/json'], 'styled' => ['style' => 'form']],
        ]]]], types: (new TypeMapping)->pointer($pointer . 'metadata', 'array')->pointer($pointer . 'scalar', 'string')->pointer($pointer . 'custom', 'mixed'));
        $fields = $compiler->compile($body, $media)->fields;

        $this->assertSame(ValueCodec::Json, $fields['metadata']->codec);
        $this->assertSame(ValueCodec::Text, $fields['scalar']->codec);
        $this->assertSame(ValueCodec::Json, $fields['custom']->codec);
        $this->assertSame(ValueCodec::Style, $fields['styled']->codec);
    }

    public function testOpenUntypedBagsStayRawAndClosedFormsHaveNoAdditionalField(): void
    {
        foreach ([true, false] as $additional) {
            [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object', 'additionalProperties' => $additional],
            ]]]]);
            $form = $compiler->compile($body, $media);

            $this->assertSame([], $form->fields);
            $this->assertSame([], iterator_to_array($form->schemaUses()));

            if ($additional) {
                $this->assertSame(ValueCodec::Raw, $form->additionalFields->codec);
                $this->assertTrue($form->additionalFields->schema->source->node->value);
            } else {
                $this->assertNull($form->additionalFields);
            }
        }
    }

    #[DataProvider('incompatibleEncodings')]
    public function testCompletedGraphRejectsKnownIncompatibleFieldShapes(array $schema, array $encoding): void
    {
        [$compiler, $body, $media, $sources, $graph] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => ['value' => $schema], 'additionalProperties' => false],
            'encoding' => ['value' => $encoding],
        ]]]]);
        $form = $compiler->compile($body, $media);
        $nodes = $graph->build($form->schemaUses());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('incompatible with');
        $compiler->validate($form, $nodes);
    }

    /**
     * Cover incompatible roots and repeated text values with container items.
     */
    public static function incompatibleEncodings(): iterable
    {
        yield 'text object' => [['type' => 'object'], ['contentType' => 'text/plain']];
        yield 'text object items' => [['type' => 'array', 'items' => ['type' => 'object']], ['contentType' => 'text/plain']];
        yield 'text nested lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]], ['contentType' => 'text/plain']];
        yield 'deep object scalar' => [['type' => 'string'], ['style' => 'deepObject', 'explode' => true]];
        yield 'delimited scalar' => [['type' => 'string'], ['style' => 'pipeDelimited', 'explode' => false]];
    }

    public function testCompletedGraphAcceptsRepeatedTextAndStyleObjects(): void
    {
        [$compiler, $body, $media, $sources, $graph] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => [
                'numbers' => ['type' => 'array', 'items' => ['type' => ['integer', 'null']]],
                'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            ], 'additionalProperties' => false],
            'encoding' => ['numbers' => ['contentType' => 'text/plain'], 'metadata' => ['style' => 'deepObject', 'explode' => true]],
        ]]]]);
        $form = $compiler->compile($body, $media);
        $nodes = $graph->build($form->schemaUses());

        $compiler->validate($form, $nodes);
        $this->assertSame(ValueCodec::Text, $form->fields['numbers']->codec);
        $this->assertSame('deepObject', $form->fields['metadata']->style);
    }

    public function testSwaggerFieldsRetainInlineSchemasAndTheirCollectionFormats(): void
    {
        [$compiler, $body, $media] = $this->prepare([
            'consumes' => ['application/x-www-form-urlencoded'],
            'parameters' => [
                ['name' => 'file', 'in' => 'formData', 'type' => 'file', 'required' => true],
                ['name' => 'tags', 'in' => 'formData', 'type' => 'array', 'items' => ['type' => 'string'], 'collectionFormat' => 'multi'],
                ['name' => 'ids', 'in' => 'formData', 'type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'tsv'],
            ],
        ], '2.0');
        $form = $compiler->compile($body, $media);

        $this->assertSame(['file'], $form->required);
        $this->assertNull($form->additionalFields);
        $this->assertSame(ValueCodec::Raw, $form->fields['file']->codec);
        $this->assertSame(ValueCodec::Style, $form->fields['tags']->codec);
        $this->assertTrue($form->fields['tags']->explode);
        $this->assertSame('tsv', $form->fields['ids']->collectionFormat);
        $this->assertFalse($form->fields['ids']->explode);
        $this->assertTrue($form->fields['ids']->schema->inline);
        $this->assertSame('/paths/~1upload/post/parameters/2', $form->fields['ids']->schema->source->address->pointer);
        $this->assertCount(2, iterator_to_array($form->schemaUses(), false));
    }

    #[DataProvider('convertedFieldEncodings')]
    public function testDisjointOptionalFormFieldsAreOmitted(?array $encoding): void
    {
        $content = ['schema' => ['type' => 'object', 'properties' => ['value' => ['allOf' => [
            ['type' => 'string'], ['type' => 'null'],
        ]]], 'additionalProperties' => false]];

        if ($encoding !== null) {
            $content['encoding'] = ['value' => $encoding];
        }

        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => $content]]]);
        $form = $compiler->compile($body, $media);

        $this->assertSame([], $form->fields);
        $this->assertSame([], $form->declarations);
        $this->assertSame(['value'], $form->excluded);
        $this->assertCount(1, $form->warnings);
    }

    /**
     * Apply absence rules after explicit codecs and before impossible default media selection.
     */
    public static function convertedFieldEncodings(): iterable
    {
        yield 'default' => [null];
        yield 'json' => [['contentType' => 'application/json']];
        yield 'style' => [['style' => 'form']];
    }

    public function testDisjointAdditionalFormValuesCannotRequireAnUndeclaredField(): void
    {
        $schema = ['type' => 'object', 'allOf' => [
            ['additionalProperties' => ['type' => 'string']], ['additionalProperties' => ['type' => 'null']],
        ]];
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => ['schema' => $schema]]]]);
        $this->assertNull($compiler->compile($body, $media)->additionalFields);

        $schema['required'] = ['value'];
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => ['schema' => $schema]]]]);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Required form field [value]');
        $compiler->compile($body, $media);
    }

    public function testDisjointRequiredFormFieldFailsAtItsConstraint(): void
    {
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'required' => ['value'], 'properties' => ['value' => ['allOf' => [
                ['type' => 'string'], ['type' => 'null'],
            ]]]],
        ]]]]);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Required form field [value]');
        $this->expectExceptionMessage('/schema/properties/value');
        $compiler->compile($body, $media);
    }

    public function testMappedDisjointFormFieldsRequireExplicitMedia(): void
    {
        $content = ['schema' => ['type' => 'object', 'properties' => ['value' => ['allOf' => [
            ['type' => 'string'], ['type' => 'null'],
        ]]], 'additionalProperties' => false], 'encoding' => ['value' => ['contentType' => 'text/plain']]];
        $mapping = (new TypeMapping)->pointer('/paths/~1upload/post/requestBody/content/multipart~1form-data/schema/properties/value/allOf/1', 'string');
        [$compiler, $body, $media, , $graph, $policies] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => $content]]], types: $mapping);
        $form = $compiler->compile($body, $media);
        $this->assertSame(ValueCodec::Text, $form->fields['value']->codec);
        $graph->build($form->schemaUses());
        $policies->validate();

        unset($content['encoding']);
        [$compiler, $body, $media] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => $content]]], types: $mapping);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('declare its encoding contentType explicitly');
        $compiler->compile($body, $media);
    }

    public function testRawFormFieldMappingsRemainUnused(): void
    {
        $mapping = (new TypeMapping)->pointer('/paths/~1upload/post/requestBody/content/multipart~1form-data/schema/properties/image', 'string');
        [$compiler, $body, $media, , , $policies] = $this->prepare(['requestBody' => ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => ['image' => ['type' => 'string']], 'additionalProperties' => false],
            'encoding' => ['image' => ['contentType' => 'image/png']],
        ]]]], types: $mapping);
        $this->assertSame(ValueCodec::Raw, $compiler->compile($body, $media)->fields['image']->codec);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible');
        $policies->validate();
    }

    /**
     * Compile form input through the real operation, parameter and body normalizers.
     */
    private function prepare(array $operation, string $version = '3.1.2', ?TypeMapping $types = null): array
    {
        $document = [$version === '2.0' ? 'swagger' : 'openapi' => $version, 'paths' => ['/upload' => ['post' => $operation]]];
        [$references, $sources] = $this->loadReferences($document);
        $media = new MediaNormalizer;
        $operation = (new OperationDiscovery)->discover($references)[0];
        $parameters = (new ParameterNormalizer($media))->forOperation($operation, $references);
        $body = (new RequestBodyNormalizer($media))->forOperation($operation, $references, $parameters);
        $selector = new MediaSelector;
        $selected = $selector->resolve($body->content, $selector->select($body->content));
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(), ['service' => $sources->configuration]));
        $ancestry = new SchemaAncestry($references, $schemas);
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, new TypeResolver, $ancestry);
        $compiler = new FormCompiler(
            new FormSchemaCompiler($references, $schemas, new ObjectNormalizer, new EncodingNormalizer($references, new HeaderNormalizer($media))),
            new FormContentTypeResolver($references, $schemas),
            $schemas,
            $compositions,
        );

        $graph = new SchemaGraph(
            $compositions,
            $schemas,
            new DiscriminatorCaseResolver($ancestry, $references->registry(), $policies, $compositions),
            new DiscriminatorResolver($references, new DiscriminatorNormalizer, $policies),
            new ExternalCompositionResolver($ancestry, $policies, $references),
            new ObjectNormalizer,
            new ArrayNormalizer,
            new EnumResolver($policies, $references),
        );

        return [$compiler, $body, $selected, $sources, $graph, $policies];
    }
}
