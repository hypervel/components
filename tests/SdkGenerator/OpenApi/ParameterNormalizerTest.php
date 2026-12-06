<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_exists;
use function array_replace;

class ParameterNormalizerTest extends TestCase
{
    public function testOperationParametersReplaceOnlyTheSameNameAndLocation(): void
    {
        $parameters = $this->normalize([
            'paths' => ['/items/{id}' => [
                'parameters' => [
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => 'unused invalid schema'],
                    ['name' => 'id', 'in' => 'query', 'schema' => ['type' => 'string']],
                ],
                'get' => ['parameters' => [
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ]],
            ]],
        ]);

        $this->assertCount(2, $parameters);
        $this->assertSame('path', $parameters[0]->location);
        $this->assertSame('integer', $parameters[0]->schema->node->get('type')->value);
        $this->assertSame('simple', $parameters[0]->style);
        $this->assertFalse($parameters[0]->explode);
        $this->assertSame('query', $parameters[1]->location);
        $this->assertSame('form', $parameters[1]->style);
        $this->assertTrue($parameters[1]->explode);
    }

    public function testReservedHeadersAreIgnoredBeforeTheirSchemasAreConsumed(): void
    {
        $parameters = $this->normalize([], [
            ['name' => 'Accept', 'in' => 'header'],
            ['name' => 'CONTENT-TYPE', 'in' => 'header', 'schema' => false],
            ['name' => 'authorization', 'in' => 'header', 'schema' => ['type' => 'invalid']],
            ['name' => 'X-Request-Id', 'in' => 'header', 'schema' => ['type' => 'string']],
        ]);

        $this->assertCount(1, $parameters);
        $this->assertSame('X-Request-Id', $parameters[0]->name);
    }

    public function testReferencesRetainDescriptionOverridesAndDeferSchemaReferences(): void
    {
        $this->files->put($this->tempDir . '/parameter.yaml', "name: filter\nin: query\ndescription: Shared\nschema:\n  \$ref: missing-schema.yaml\n");
        $parameters = $this->normalize([], [['$ref' => 'parameter.yaml', 'description' => 'Local']]);

        $this->assertSame('Local', $parameters[0]->description);
        $this->assertSame($this->tempDir . '/parameter.yaml', $parameters[0]->declaration->address->file);
        $this->assertSame($this->tempDir . '/api.json', $parameters[0]->rawSource->address->file);
        $this->assertSame('missing-schema.yaml', $parameters[0]->schema->node->get('$ref')->value);

        $older = $this->normalize(['openapi' => '3.0.4'], [['$ref' => 'parameter.yaml', 'description' => false]]);
        $this->assertSame('Shared', $older[0]->description);
    }

    public function testContentParametersKeepTheirMediaAndSchemaWithoutStyleExpansion(): void
    {
        $parameters = $this->normalize([], [[
            'name' => 'filter', 'in' => 'query', 'required' => true,
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
            'allowReserved' => true, 'deprecated' => true,
        ]]);

        $this->assertSame('application/json', $parameters[0]->contentType->value);
        $this->assertSame('object', $parameters[0]->schema->node->get('type')->value);
        $this->assertNull($parameters[0]->style);
        $this->assertTrue($parameters[0]->allowReserved);
        $this->assertTrue($parameters[0]->deprecated);
    }

    public function testSwaggerInlineValuesKeepPresenceSeparateFromSchemaRequirements(): void
    {
        $parameters = $this->normalize(['swagger' => '2.0'], [[
            'name' => 'ids', 'in' => 'query', 'required' => true, 'allowEmptyValue' => true,
            'type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'multi',
        ]]);

        $this->assertTrue($parameters[0]->required);
        $this->assertTrue($parameters[0]->allowEmptyValue);
        $this->assertSame('multi', $parameters[0]->collectionFormat);
        $this->assertSame($parameters[0]->declaration, $parameters[0]->schema);
        $this->assertSame('/paths/~1items/get/parameters/0/items', $parameters[0]->schema->get('items')->address->pointer);
    }

    public function testSwaggerFilePositionsAndBodySchemaChildrenRetainTheirOriginalSources(): void
    {
        $file = $this->normalize(['swagger' => '2.0', 'consumes' => ['multipart/form-data']], [[
            'name' => 'upload', 'in' => 'formData', 'type' => 'file', 'x-nullable' => true,
        ]])[0];
        $body = $this->normalize(['swagger' => '2.0'], [[
            'name' => 'body', 'in' => 'body', 'required' => true, 'schema' => ['type' => 'object'],
        ]])[0];

        $this->assertSame('file', $file->schema->node->get('type')->value);
        $this->assertTrue($file->schema->node->get('x-nullable')->value);
        $this->assertSame($file->declaration, $file->schema);
        $this->assertSame('/paths/~1items/get/parameters/0/schema', $body->schema->address->pointer);
    }

    public function testSchemaInterpretationIsDeferredUntilTheGraphAppliesExactMappings(): void
    {
        $schema = [
            '$schema' => 'https://provider.example/custom-schema',
            'type' => ['provider' => 'filter'],
            'properties' => ['payload' => 'provider-owned vocabulary'],
        ];
        $parameter = $this->normalize([], [[
            'name' => 'filter', 'in' => 'query', 'required' => true,
            'content' => ['application/json' => ['schema' => $schema]],
        ]])[0];

        $this->assertTrue($parameter->required);
        $this->assertSame('application/json', $parameter->contentType->value);
        $this->assertSame('filter', $parameter->schema->node->get('type')->get('provider')->value);
        $this->assertSame('/paths/~1items/get/parameters/0/content/application~1json/schema', $parameter->schema->address->pointer);
    }

    public function testCookieAndQueryStyleDefaultsRemainIndependent(): void
    {
        $parameters = $this->normalize([], [
            ['name' => 'session', 'in' => 'cookie', 'schema' => ['type' => 'string']],
            ['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']], 'style' => 'pipeDelimited', 'explode' => false],
        ]);

        $this->assertSame('form', $parameters[0]->style);
        $this->assertTrue($parameters[0]->explode);
        $this->assertSame('pipeDelimited', $parameters[1]->style);
        $this->assertFalse($parameters[1]->explode);
    }

    #[DataProvider('invalidParameters')]
    public function testInvalidEffectiveParametersFailWithTheirSourceLocation(array $document, mixed $parameters, string $message): void
    {
        try {
            $this->normalize($document, $parameters);
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertSame($this->tempDir . '/api.json', $exception->location->file);
            $this->assertStringStartsWith('/paths/', $exception->location->pointer);

            return;
        }

        $this->fail('Invalid effective parameter metadata was accepted.');
    }

    /**
     * Provide meaningful merge, location, content and serialization failures.
     */
    public static function invalidParameters(): iterable
    {
        $query = ['name' => 'value', 'in' => 'query', 'schema' => ['type' => 'string']];
        yield [[], false, 'Parameters must be an array'];
        yield [[], [null], 'parameter must be an object'];
        yield [[], [$query, $query], 'Duplicate parameter'];
        yield [[], [['in' => 'query']], '[name] must be a string'];
        yield [[], [['name' => 'value', 'in' => 'querystring']], 'Unsupported parameter location'];
        yield [[], [['name' => 'Bad Header', 'in' => 'header', 'schema' => ['type' => 'string']]], 'token syntax'];
        yield [[], [['name' => 'X-Value', 'in' => 'header', 'schema' => ['type' => 'string']], ['name' => 'x-value', 'in' => 'header', 'schema' => ['type' => 'string']]], 'collides'];
        yield [[], [['name' => 'id', 'in' => 'path', 'schema' => ['type' => 'string']]], 'must be required'];
        yield [[], [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'not present'];
        yield [[], [array_replace($query, ['required' => 1])], '[required] must be a boolean'];
        yield [[], [['name' => 'value', 'in' => 'query']], 'exactly one schema or content'];
        yield [[], [$query + ['content' => ['application/json' => (object) []]]], 'exactly one schema or content'];
        yield [[], [['name' => 'value', 'in' => 'query', 'content' => (object) []]], 'exactly one media type'];
        yield [[], [['name' => 'value', 'in' => 'query', 'content' => ['application/json' => []]]], 'media content must be an object'];
        yield [[], [['name' => 'value', 'in' => 'query', 'content' => ['invalid' => (object) []]]], 'media type'];
        yield [['openapi' => '3.2.0'], [['name' => 'value', 'in' => 'query', 'content' => ['application/json' => ['$ref' => '#/components/mediaTypes/Filter']]]], 'reusable Media Type Objects'];
        yield [[], [$query + ['style' => 'matrix']], 'style is not supported'];
        yield [[], [$query + ['explode' => 'true']], '[explode] must be a boolean'];
        yield [[], [$query + ['description' => 1]], '[description] must be a string'];
        yield [['swagger' => '2.0'], [['name' => 'file', 'in' => 'query', 'type' => 'file']], 'must be in formData'];
        yield [['swagger' => '2.0'], [['name' => 'value', 'in' => 'query', 'type' => 'object']], 'type is not supported'];
        yield [['swagger' => '2.0'], [['name' => 'values', 'in' => 'header', 'type' => 'array', 'items' => ['type' => 'string'], 'collectionFormat' => 'multi']], 'collectionFormat'];
        yield [['swagger' => '2.0'], [['name' => 'one', 'in' => 'body', 'schema' => ['type' => 'string']], ['name' => 'two', 'in' => 'body', 'schema' => ['type' => 'string']]], 'only one body'];
        yield [['swagger' => '2.0'], [['name' => 'body', 'in' => 'body', 'schema' => ['type' => 'string']], ['name' => 'form', 'in' => 'formData', 'type' => 'string']], 'cannot be combined'];
    }

    public function testMissingPathDeclarationsFailForTheSelectedOperation(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Missing path parameters: id');
        $this->normalize(['paths' => ['/items/{id}' => ['get' => (object) []]]]);
    }

    #[DataProvider('invalidPathTemplates')]
    public function testInvalidPathTemplatesAreNotTreatedAsLiteralPaths(string $path): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('invalid template expression');
        $this->normalize(['paths' => [$path => ['get' => (object) []]]]);
    }

    /**
     * Provide empty and unmatched path expressions.
     */
    public static function invalidPathTemplates(): iterable
    {
        yield ['/items/{}'];
        yield ['/items/{{id}}'];
        yield ['/items/{id'];
    }

    public function testParameterReferenceCyclesFailWithoutRecursion(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Cyclic parameter reference');
        $this->normalize([], [['$ref' => '#/paths/~1items/get/parameters/0']]);
    }

    /**
     * Normalize an operation through real source loading and reference discovery.
     */
    private function normalize(array $document, mixed $parameters = []): array
    {
        if (! array_key_exists('swagger', $document)) {
            $document += ['openapi' => '3.1.2'];
        }

        $document += ['paths' => ['/items' => ['get' => ['parameters' => $parameters]]]];
        [$references] = $this->loadReferences($document);
        $operation = (new OperationDiscovery)->discover($references)[0];

        return (new ParameterNormalizer(new MediaNormalizer))->forOperation($operation, $references);
    }
}
