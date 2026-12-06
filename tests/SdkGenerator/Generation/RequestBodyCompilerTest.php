<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\FormCompiler;
use Hypervel\SdkGenerator\Generation\FormContentTypeResolver;
use Hypervel\SdkGenerator\Generation\FormSchemaCompiler;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\Generation\RawBodyResolver;
use Hypervel\SdkGenerator\Generation\RequestBodyCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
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

use function array_keys;
use function iterator_to_array;

class RequestBodyCompilerTest extends TestCase
{
    public function testSelectionRetainsPresenceWithoutReadingUnusedRepresentations(): void
    {
        [$compiler, $operation, $body, $sources] = $this->prepare(['requestBody' => ['required' => false, 'content' => [
            'application/json' => ['schema' => ['type' => ['object', 'null']]],
            'application/xml' => ['schema' => ['$ref' => 'missing.json']],
            'text/plain' => false,
        ]]]);
        $result = $compiler->compile($operation, $body);

        $this->assertSame(BodyEncoder::Json, $result->encoder);
        $this->assertFalse($result->source->required);
        $this->assertSame('application/json', $result->media->type->value);
        $this->assertNull($result->schema->kinds);
        $this->assertSame([$result->schema], iterator_to_array($result->schemaUses(), false));
        $this->assertCount(1, $sources->documents());
    }

    #[DataProvider('bodyCodecs')]
    public function testCodecsHaveVersionedRawRootsAndNoUnneededSchemaGraph(string $version, string $media, mixed $schema, BodyEncoder $encoder, bool $hasSchema): void
    {
        $content = $schema === null ? (object) [] : ['schema' => $schema];
        $operation = $version === '2.0'
            ? ['consumes' => [$media], 'parameters' => [['name' => 'payload', 'in' => 'body', 'schema' => $schema, 'required' => true]]]
            : ['requestBody' => ['required' => true, 'content' => [$media => $content]]];
        [$compiler, $operation, $body] = $this->prepare($operation, $version);
        $result = $compiler->compile($operation, $body);

        $this->assertTrue($result->source->required);
        $this->assertSame($encoder, $result->encoder);
        $this->assertSame($hasSchema, $result->schema !== null);
        $this->assertSame($encoder === BodyEncoder::Text ? ['string'] : null, $result->schema?->kinds);
    }

    /**
     * Cover encoded strings, legacy raw roots, text conversion and caller-owned XML/bytes.
     */
    public static function bodyCodecs(): iterable
    {
        yield ['2.0', 'application/json', ['type' => 'string', 'format' => 'binary'], BodyEncoder::Stream, false];
        yield ['3.0.4', 'text/plain', ['type' => 'string', 'format' => 'binary'], BodyEncoder::Stream, false];
        yield ['3.0.4', 'application/json', ['type' => 'string', 'format' => 'byte'], BodyEncoder::Json, true];
        yield ['3.1.2', 'application/json', ['type' => 'string', 'format' => 'binary'], BodyEncoder::Json, true];
        yield ['3.1.2', 'application/json', ['type' => 'string', 'contentEncoding' => 'base64'], BodyEncoder::Json, true];
        yield ['3.1.2', 'text/plain', ['type' => ['string', 'null']], BodyEncoder::Text, true];
        yield ['3.1.2', 'application/problem+json', null, BodyEncoder::Json, false];
        yield ['3.1.2', 'application/problem+xml', ['properties' => ['unused' => ['$ref' => 'missing.yaml']]], BodyEncoder::Xml, false];
        yield ['3.1.2', 'image/png', ['properties' => ['unused' => ['$ref' => 'missing.yaml']]], BodyEncoder::Stream, false];
    }

    public function testFormBodiesUseTheFormModelRatherThanAJsonRoot(): void
    {
        foreach (['multipart/form-data' => BodyEncoder::Multipart, 'application/x-www-form-urlencoded' => BodyEncoder::Form] as $media => $encoder) {
            [$compiler, $operation, $body] = $this->prepare(['requestBody' => ['content' => [$media => [
                'schema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'additionalProperties' => false],
            ]]]]);
            $result = $compiler->compile($operation, $body);

            $this->assertSame($encoder, $result->encoder);
            $this->assertNull($result->schema);
            $this->assertSame(['name'], array_keys($result->form->fields));
            $this->assertSame([$result->form->fields['name']->schema], iterator_to_array($result->schemaUses(), false));
        }
    }

    public function testRangesRequireConcreteChoicesEvenForRawSchemas(): void
    {
        [$compiler, $operation, $body] = $this->prepare(['requestBody' => ['content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]]]], '3.0.4');
        $selected = $compiler->compile($operation, $body, [MediaType::parse('image/png')]);
        $this->assertSame('image/png', $selected->media->type->value);
        $this->assertSame(BodyEncoder::Stream, $selected->encoder);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('covering concrete requestMedia()');
        $compiler->compile($operation, $body);
    }

    public function testAbsentSwaggerConsumesDoesNotInventAnEncoder(): void
    {
        [$compiler, $operation, $body] = $this->prepare(['parameters' => [
            ['name' => 'payload', 'in' => 'body', 'schema' => ['type' => 'string']],
        ]], '2.0');

        $result = $compiler->compile($operation, $body, [MediaType::parse('text/plain')]);
        $this->assertSame(BodyEncoder::Text, $result->encoder);
        $this->assertTrue($result->media->content->unspecified);

        $this->expectException(InvalidDefinitionException::class);
        $compiler->compile($operation, $body);
    }

    public function testNoBodyDoesNotAcceptAMediaOverride(): void
    {
        [$compiler, $operation, $body] = $this->prepare([]);
        $this->assertNull($compiler->compile($operation, $body));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('require a declared request body');
        $compiler->compile($operation, $body, [MediaType::parse('application/json')]);
    }

    public function testSwaggerFileSchemaIsNotAWholeBodyFileAllowance(): void
    {
        [$compiler, $operation, $body] = $this->prepare([
            'consumes' => ['application/octet-stream'],
            'parameters' => [['name' => 'payload', 'in' => 'body', 'schema' => ['type' => 'file']]],
        ], '2.0');

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('not request body schemas');
        $compiler->compile($operation, $body);
    }

    public function testTextBodiesRequireStringCompatibleEffectiveKinds(): void
    {
        [$compiler, $operation, $body] = $this->prepare(['requestBody' => ['content' => ['text/plain' => ['schema' => ['type' => 'object']]]]]);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('string-compatible');
        $compiler->compile($operation, $body);
    }

    /**
     * Build the selected body with the real source and generation collaborators.
     */
    private function prepare(array $operation, string $version = '3.1.2'): array
    {
        $document = [$version === '2.0' ? 'swagger' : 'openapi' => $version, 'paths' => ['/upload' => ['post' => (object) $operation]]];
        [$references, $sources] = $this->loadReferences($document);
        $media = new MediaNormalizer;
        $operation = (new OperationDiscovery)->discover($references)[0];
        $parameters = (new ParameterNormalizer($media))->forOperation($operation, $references);
        $body = (new RequestBodyNormalizer($media))->forOperation($operation, $references, $parameters);
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector((new TypeMapping)->freeze($this->packageLayout(), ['service' => $sources->configuration]));
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, new TypeResolver, new SchemaAncestry($references, $schemas));
        $forms = new FormCompiler(
            new FormSchemaCompiler($references, $schemas, new ObjectNormalizer, new EncodingNormalizer($references, new HeaderNormalizer($media))),
            new FormContentTypeResolver($references, $schemas),
            $schemas,
            $compositions,
        );
        $compiler = new RequestBodyCompiler($references, new MediaSelector, $media, new RawBodyResolver($references), $compositions, $forms);

        return [$compiler, $operation, $body, $sources];
    }
}
