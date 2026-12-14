<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\OperationSelector;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_key_exists;
use function dirname;

class OperationDiscoveryTest extends TestCase
{
    public function testSplitOperationsLoadMetadataWithoutLoadingRequestOrResponseReferences(): void
    {
        [$references, $sources] = $this->source(['paths' => ['/pets' => [
            'get' => ['$ref' => 'operations/list.yaml'],
            'post' => ['$ref' => 'operations/create.yaml'],
        ]]], [
            'operations/list.yaml' => "operationId: listPets\ntags: [Pets, Shared]\ndeprecated: false\nx-version: v1\nparameters:\n  - \$ref: parameters.yaml\nresponses:\n  '200':\n    \$ref: response.yaml\nsecurity:\n  - bearer: []\nx-codeSamples:\n  - \$ref: nonexistent-example.yaml\n",
            'operations/create.yaml' => "operationId: createPet\ntags: [Pets]\nrequestBody:\n  \$ref: missing-body.yaml\nresponses: false\n",
            'operations/parameters.yaml' => "name: limit\nin: query\nschema:\n  type: integer\n",
            'operations/response.yaml' => "description: Pets\ncontent: {}\n",
        ]);
        $operations = (new OperationDiscovery)->discover($references);
        $selected = (new OperationSelector)->select($operations, (new OperationSelection)->includeOperations('listPets')->freeze($this->tempDir . '/sdk.php'));
        $operation = $selected[0];

        $this->assertCount(2, $operations);
        $this->assertCount(3, $sources->documents());
        $this->assertSame('GET', $operation->method);
        $this->assertSame(['Pets', 'Shared'], $operation->tags);
        $this->assertSame('v1', $operation->extensions['x-version']->value);
        $this->assertSame('/paths/~1pets/get', $operation->occurrence->address->pointer);
        $this->assertSame($this->tempDir . '/operations/list.yaml', $operation->rawSource->address->file);
        $parameter = $references->resolve($operation->rawSource->get('parameters')->get(0)->get('$ref'), ReferenceKind::Parameter);
        $response = $references->resolve($operation->rawSource->get('responses')->get('200')->get('$ref'), ReferenceKind::Response);
        $this->assertSame($this->tempDir . '/operations/parameters.yaml', $parameter->address->file);
        $this->assertSame($this->tempDir . '/operations/response.yaml', $response->address->file);
        $this->assertCount(5, $sources->documents());
    }

    public function testPathItemChainsPreserveLocalFieldsAndEachRoutesIdentity(): void
    {
        [$references] = $this->source(['paths' => [
            '/second' => ['$ref' => 'routes/first.yaml'],
            '/first' => ['$ref' => 'routes/first.yaml', 'post' => ['operationId' => 'createPet']],
        ]], [
            'routes/first.yaml' => "\$ref: last.yaml\nparameters:\n  - \$ref: parameter.yaml\n",
            'routes/last.yaml' => "get:\n  operationId: getPets\n  tags: [Pets]\n  responses:\n    '200':\n      \$ref: response.yaml\n",
            'routes/parameter.yaml' => "name: limit\nin: query\nschema:\n  type: integer\n",
            'routes/response.yaml' => "description: Pets\n",
        ]);
        $operations = (new OperationDiscovery)->discover($references);
        [$first, $post, $second] = $operations;

        $this->assertSame(['/first', '/first', '/second'], array_column($operations, 'path'));
        $this->assertSame(['getPets', 'createPet', 'getPets'], array_column($operations, 'operationId'));
        $this->assertNotSame($first->key(), $second->key());
        $this->assertSame($first->rawSource->address->key(), $second->rawSource->address->key());
        $this->assertSame('/paths/~1first', $first->pathItem->rawSource->address->pointer);
        $this->assertSame('/paths/~1second', $second->pathItem->rawSource->address->pointer);
        $this->assertSame($this->tempDir . '/routes/first.yaml', $post->pathItem->fields['parameters']->address->file);
        $parameter = $references->resolve($post->pathItem->fields['parameters']->get(0)->get('$ref'), ReferenceKind::Parameter);
        $response = $references->resolve($first->rawSource->get('responses')->get('200')->get('$ref'), ReferenceKind::Response);
        $this->assertSame($this->tempDir . '/routes/parameter.yaml', $parameter->address->file);
        $this->assertSame($this->tempDir . '/routes/response.yaml', $response->address->file);
    }

    public function testAdditionalOperationMetadataPreservesCustomMethodCaseAndAllowsExclusion(): void
    {
        [$references, $sources] = $this->source(['openapi' => '3.2.0', 'paths' => ['/pets' => [
            'get' => ['operationId' => 'listPets'],
            'query' => ['operationId' => 'queryPets'],
            'additionalOperations' => ['Copy' => ['operationId' => 'copyPets', 'responses' => ['200' => ['$ref' => 'missing.yaml']]]],
        ]]]);
        $operations = (new OperationDiscovery)->discover($references);
        $selected = (new OperationSelector)->select($operations, (new OperationSelection)->excludeMethods('Copy')->freeze($this->tempDir . '/sdk.php'));

        $this->assertSame(['Copy', 'GET', 'QUERY'], array_column($operations, 'method'));
        $this->assertTrue($operations[0]->additional);
        $this->assertSame(['GET', 'QUERY'], array_column($selected, 'method'));
        $this->assertCount(1, $sources->documents());
    }

    #[DataProvider('featureLines')]
    public function testOnlyDeclaredMethodsAreDiscoveredForEachFeatureLine(array $version, array $expected): void
    {
        [$references] = $this->source($version + ['paths' => ['/pets' => [
            'get' => (object) [], 'trace' => (object) [], 'query' => (object) [],
            'additionalOperations' => ['COPY' => (object) []],
        ]]]);
        $operations = (new OperationDiscovery)->discover($references);

        $this->assertSame($expected, array_column($operations, 'method'));
    }

    /**
     * Supply methods defined by each supported OpenAPI feature line.
     */
    public static function featureLines(): iterable
    {
        yield '2.0' => [['swagger' => '2.0'], ['GET']];
        yield '3.0' => [['openapi' => '3.0.4'], ['GET', 'TRACE']];
        yield '3.1' => [['openapi' => '3.1.2'], ['GET', 'TRACE']];
        yield '3.2' => [['openapi' => '3.2.0'], ['COPY', 'GET', 'QUERY', 'TRACE']];
    }

    #[DataProvider('invalidMetadata')]
    public function testInvalidConsumedMetadataFailsAtItsSourcePointer(array $document, string $pointer, string $reason): void
    {
        [$references] = $this->source($document);

        try {
            (new OperationDiscovery)->discover($references);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
            $this->assertStringContainsString($reason, $exception->getMessage());

            return;
        }

        $this->fail('Invalid metadata was accepted.');
    }

    /**
     * Supply reachable metadata failures without validating response schemas.
     */
    public static function invalidMetadata(): iterable
    {
        yield 'paths list' => [['paths' => []], '/paths', 'Paths must be an object'];
        yield 'missing slash' => [['paths' => ['pets' => (object) []]], '/paths/pets', 'begin with a slash'];
        yield 'non-object path' => [['paths' => ['/pets' => null]], '/paths/~1pets', 'Path Item must be an object'];
        yield 'non-object operation' => [['paths' => ['/pets' => ['get' => false]]], '/paths/~1pets/get', 'operation must be an object'];
        yield 'ID' => [['paths' => ['/pets' => ['get' => ['operationId' => 123]]]], '/paths/~1pets/get/operationId', 'ID must be a string'];
        yield 'tags container' => [['paths' => ['/pets' => ['get' => ['tags' => 'Pets']]]], '/paths/~1pets/get/tags', 'tags must be an array'];
        yield 'tag value' => [['paths' => ['/pets' => ['get' => ['tags' => [null]]]]], '/paths/~1pets/get/tags/0', 'tag must be a string'];
        yield 'deprecated' => [['paths' => ['/pets' => ['get' => ['deprecated' => 'false']]]], '/paths/~1pets/get/deprecated', 'deprecation must be a boolean'];
        yield 'operation ref sibling' => [['paths' => ['/pets' => ['get' => ['$ref' => 'missing.yaml', 'tags' => ['Pets']]]]], '/paths/~1pets/get/tags', 'cannot have sibling fields'];
        yield 'invalid custom method' => [['openapi' => '3.2.0', 'paths' => ['/pets' => ['additionalOperations' => ['COPY FILE' => (object) []]]]], '/paths/~1pets/additionalOperations/COPY FILE', 'HTTP token'];
    }

    #[DataProvider('invalidReferences')]
    public function testReferenceChainsRejectCyclesAndOverlaps(array $path, string $referenced, string $reason): void
    {
        [$references] = $this->source(['paths' => ['/pets' => $path]], ['referenced.yaml' => $referenced]);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($reason);

        (new OperationDiscovery)->discover($references);
    }

    /**
     * Supply unsupported reference cycles and ambiguous field ownership.
     */
    public static function invalidReferences(): iterable
    {
        yield 'path cycle' => [['$ref' => 'referenced.yaml'], "\$ref: api.json#/paths/~1pets\n", 'Cyclic Path Item reference'];
        yield 'operation cycle' => [['get' => ['$ref' => 'referenced.yaml']], "\$ref: api.json#/paths/~1pets/get\n", 'Cyclic operation reference'];
        yield 'duplicate method' => [['$ref' => 'referenced.yaml', 'get' => (object) []], "get: {}\n", 'field [get] also appears'];
        yield 'duplicate parameters' => [['$ref' => 'referenced.yaml', 'parameters' => []], "parameters: []\n", 'field [parameters] also appears'];
    }

    public function testEmptyPathsAndInboundOperationsDoNotProduceClientOperations(): void
    {
        [$references] = $this->source([
            'paths' => (object) ['x-documentation' => ['$ref' => 'missing.yaml'], '/hidden' => (object) []],
            'webhooks' => ['incoming' => ['post' => ['operationId' => 'receiveEvent']]],
        ]);

        $this->assertSame([], (new OperationDiscovery)->discover($references));
    }

    /**
     * Load a real entry document and optional relative files through the pipeline.
     *
     * @return array{ReferenceResolver, SourceRepository}
     */
    private function source(array $document, array $documents = []): array
    {
        if (! array_key_exists('swagger', $document) && ! array_key_exists('openapi', $document)) {
            $document += ['openapi' => '3.1.2'];
        }

        foreach ($documents as $file => $contents) {
            $this->files->ensureDirectoryExists(dirname($this->tempDir . '/' . $file));
            $this->files->put($this->tempDir . '/' . $file, $contents);
        }

        return $this->loadReferences($document, OpenApiSource::file('api.json')->key('pets'));
    }
}
