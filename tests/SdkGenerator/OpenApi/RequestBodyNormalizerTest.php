<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\RequestBody;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\RequestBodyNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;

class RequestBodyNormalizerTest extends TestCase
{
    #[DataProvider('declaredBodyMethods')]
    public function testExplicitBodiesRetainTheirPresenceOnEveryPermittedMethod(string $version, string $method): void
    {
        $definition = ['content' => ['application/json' => ['schema' => ['$ref' => 'unloaded.json']]]];
        $optional = $this->normalize(['requestBody' => $definition], $version, $method);
        $required = $this->normalize(['requestBody' => $definition + ['required' => true]], $version, $method);

        $this->assertFalse($optional->required);
        $this->assertTrue($required->required);
        $this->assertSame('body', $optional->name);
        $this->assertSame([], $optional->fields);
        $this->assertSame('unloaded.json', $optional->content[0]->schema->node->get('$ref')->value);
        $this->assertSame('/paths/~1items/' . $method . '/requestBody', $optional->rawSource->address->pointer);
    }

    /**
     * Cover ordinary methods and the deliberate OpenAPI 3.0 body allowance.
     */
    public static function declaredBodyMethods(): iterable
    {
        foreach (['3.0.4', '3.1.2'] as $version) {
            foreach (['get', 'head', 'delete', 'post', 'put', 'patch', 'options'] as $method) {
                yield [$version, $method];
            }
        }

        yield ['3.2.0', 'query'];
    }

    public function testTraceRejectsTheDeclaredBodyBeforeFollowingItsReference(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('does not permit a TRACE request body');
        $this->normalize(['requestBody' => ['$ref' => 'missing.json']], '3.1.2', 'trace');
    }

    public function testReferencesPreserveOriginalSourcesAndPermittedDescriptions(): void
    {
        $this->files->put($this->tempDir . '/body.yaml', "description: Shared\nrequired: true\ncontent:\n  application/json:\n    schema:\n      \$ref: unloaded.json\n");
        $body = $this->normalize(['requestBody' => ['$ref' => 'body.yaml', 'description' => 'Local']], '3.1.2');

        $this->assertSame('Local', $body->description);
        $this->assertTrue($body->required);
        $this->assertSame($this->tempDir . '/api.json', $body->rawSource->address->file);
        $this->assertSame($this->tempDir . '/body.yaml', $body->declaration->address->file);

        $older = $this->normalize(['requestBody' => ['$ref' => 'body.yaml', 'description' => false]], '3.0.4');
        $this->assertSame('Shared', $older->description);
    }

    public function testSwaggerPayloadsRetainTheirNamesAndUnknownMediaWithoutInventedSchemas(): void
    {
        $body = $this->normalize(['parameters' => [[
            'name' => 'options', 'in' => 'body', 'schema' => ['$ref' => 'unloaded.json'],
            'description' => 'Deletion options.',
        ]]], '2.0', 'delete');

        $this->assertSame('options', $body->name);
        $this->assertFalse($body->required);
        $this->assertSame('Deletion options.', $body->description);
        $this->assertTrue($body->content[0]->unspecified);
        $this->assertSame('*/*', $body->content[0]->type->value);
        $this->assertSame('/paths/~1items/delete/parameters/0/schema', $body->content[0]->schema->address->pointer);
    }

    public function testSwaggerFormFieldsShareOneBodyAndKeepTheirIndividualContracts(): void
    {
        $body = $this->normalize([
            'consumes' => ['application/x-www-form-urlencoded', 'multipart/form-data'],
            'parameters' => [
                ['name' => 'title', 'in' => 'formData', 'type' => 'string'],
                ['name' => 'file', 'in' => 'formData', 'type' => 'file', 'required' => true],
                ['name' => 'ids', 'in' => 'formData', 'type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'multi'],
                ['name' => 'dryRun', 'in' => 'query', 'type' => 'boolean'],
            ],
        ], '2.0');

        $this->assertSame(['title', 'file', 'ids'], array_column($body->fields, 'name'));
        $this->assertTrue($body->required);
        $this->assertFalse($body->fields[0]->required);
        $this->assertSame('file', $body->fields[1]->schema->node->get('type')->value);
        $this->assertSame('multi', $body->fields[2]->collectionFormat);
        $this->assertCount(2, $body->content);
        $this->assertNull($body->content[0]->schema);
    }

    #[DataProvider('invalidFormMedia')]
    public function testSwaggerFormsRequireDeclaredCompatibleMedia(array $operation, array $root): void
    {
        $operation['parameters'] = [['name' => 'value', 'in' => 'formData', 'type' => 'string']];

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Form parameter [value] requires declared form-compatible consumes');
        $this->normalize($operation, '2.0', root: $root);
    }

    /**
     * Provide missing, cleared and incompatible form-media declarations.
     */
    public static function invalidFormMedia(): iterable
    {
        yield [[], []];
        yield [['consumes' => []], ['consumes' => ['multipart/form-data']]];
        yield [['consumes' => ['application/json']], []];
        yield [['consumes' => ['multipart/form-data', 'application/json']], []];
    }

    public function testMissingBodiesDoNotConsumeInvalidUnusedMedia(): void
    {
        $this->assertNull($this->normalize([], '2.0', root: ['consumes' => false]));
        $this->assertNull($this->normalize([], '3.1.2'));
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidBodyMetadataFailsAtItsSource(mixed $body, string $message): void
    {
        try {
            $this->normalize(['requestBody' => $body], '3.1.2');
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertSame($this->tempDir . '/api.json', $exception->location->file);
            $this->assertStringStartsWith('/paths/~1items/post/requestBody', $exception->location->pointer);

            return;
        }

        $this->fail('Invalid request-body metadata was accepted.');
    }

    /**
     * Provide required metadata, representation and reference failures.
     */
    public static function invalidBodies(): iterable
    {
        yield [null, 'request body must be an object'];
        yield [(object) [], 'must declare content'];
        yield [['content' => []], 'map of media types'];
        yield [['content' => (object) []], 'no media representations'];
        yield [['content' => ['text/plain' => (object) []], 'required' => 1], 'required must be a boolean'];
        yield [['content' => ['text/plain' => (object) []], 'description' => false], 'description must be a string'];
        yield [['$ref' => '#/paths/~1items/post/requestBody'], 'Cyclic request body reference'];
    }

    /**
     * Normalize a body after normal parameter merging and source registration.
     */
    private function normalize(array $operation, string $version = '3.1.2', string $method = 'post', array $root = []): ?RequestBody
    {
        $document = $root + [
            $version === '2.0' ? 'swagger' : 'openapi' => $version,
            'paths' => ['/items' => [$method => (object) $operation]],
        ];
        [$references] = $this->loadReferences($document);
        $operation = (new OperationDiscovery)->discover($references)[0];
        $media = new MediaNormalizer;
        $parameters = (new ParameterNormalizer($media))->forOperation($operation, $references);

        return (new RequestBodyNormalizer($media))->forOperation($operation, $references, $parameters);
    }
}
