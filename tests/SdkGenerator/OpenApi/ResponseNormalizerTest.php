<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ResponseNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class ResponseNormalizerTest extends TestCase
{
    public function testDeclarationDiscoveryDoesNotLoadUnselectedResponses(): void
    {
        [$operation, $references, $normalizer] = $this->prepare([
            '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => 'unloaded-schema.json']]]],
            '500' => ['$ref' => 'unloaded-response.json'],
            '2XX' => 'unused invalid response',
            'default' => ['description' => 'Fallback'],
            'x-provider' => ['example' => ['$ref' => 'not-a-reference.json']],
        ]);
        $declarations = $normalizer->declarations($operation, $references);
        $response = $normalizer->normalize('200', $declarations[200], $operation, $references);

        $this->assertSame([200, '2XX', 500, 'default'], array_keys($declarations));
        $this->assertSame('200', $response->status);
        $this->assertSame('unloaded-schema.json', $response->content[0]->schema->node->get('$ref')->value);
        $this->assertSame('unloaded-response.json', $declarations[500]->node->get('$ref')->value);
    }

    #[DataProvider('bodylessResponses')]
    public function testProtocolBodylessResponsesKeepHeadersWithoutConsumingBodyMetadata(string $version, string $method, string $status): void
    {
        $header = $version === '2.0' ? ['type' => 'integer'] : ['schema' => ['type' => 'integer']];
        [$operation, $references, $normalizer] = $this->prepare([$status => [
            'description' => 'Metadata only',
            'headers' => ['X-Count' => $header],
            'schema' => ['$ref' => 'missing-swagger.json'],
            'content' => ['application/json' => ['schema' => ['$ref' => 'missing-openapi.json']]],
        ]], $version, $method, ['produces' => false]);
        $declarations = $normalizer->declarations($operation, $references);
        $response = $normalizer->normalize($status, $declarations[$status], $operation, $references);

        $this->assertSame([], $response->content);
        $this->assertSame('X-Count', $response->headers['x-count']->name);
        $this->assertNotNull($response->declaration->get('content'));
        $this->assertSame('Metadata only', $response->description);
    }

    /**
     * Provide method-owned and exact-status no-content responses in both vocabularies.
     */
    public static function bodylessResponses(): iterable
    {
        foreach (['2.0', '3.0.4', '3.1.2'] as $version) {
            yield [$version, 'head', '200'];
            yield [$version, 'head', 'default'];

            foreach (['204', '205', '304'] as $status) {
                yield [$version, 'get', $status];
            }
        }
    }

    public function testRangeAndDefaultBodiesRemainAvailableForStatusAwareDispatch(): void
    {
        [$operation, $references, $normalizer] = $this->prepare([
            '2XX' => ['description' => 'Success', 'content' => ['application/json' => ['schema' => ['type' => 'string']]]],
            'default' => ['description' => 'Fallback', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
        ]);
        $declarations = $normalizer->declarations($operation, $references);

        foreach (['2XX', 'default'] as $status) {
            $this->assertCount(1, $normalizer->normalize($status, $declarations[$status], $operation, $references)->content);
        }
    }

    public function testSwaggerSchemaPresenceDeterminesBodyPresenceIndependentlyOfProduces(): void
    {
        [$operation, $references, $normalizer] = $this->prepare([
            '200' => ['description' => 'Download', 'schema' => ['type' => 'file']],
            '201' => ['description' => 'Empty'],
        ], '2.0');
        $declarations = $normalizer->declarations($operation, $references);
        $download = $normalizer->normalize('200', $declarations[200], $operation, $references);
        $empty = $normalizer->normalize('201', $declarations[201], $operation, $references);

        $this->assertTrue($download->content[0]->unspecified);
        $this->assertSame('file', $download->content[0]->schema->node->get('type')->value);
        $this->assertSame([], $empty->content);

        [$operation, $references, $normalizer] = $this->prepare(['200' => ['description' => 'Empty']], '2.0', root: ['produces' => false]);
        $empty = $normalizer->normalize('200', $normalizer->declarations($operation, $references)[200], $operation, $references);
        $this->assertSame([], $empty->content);
    }

    public function testReferencesRetainDescriptionsAndHeaderSourcesAcrossFiles(): void
    {
        $this->files->put($this->tempDir . '/response.yaml', "description: Shared\nheaders:\n  X-Count:\n    schema:\n      type: integer\ncontent:\n  application/json:\n    schema:\n      \$ref: unloaded.json\n");
        [$operation, $references, $normalizer] = $this->prepare(['200' => ['$ref' => 'response.yaml', 'description' => 'Local']]);
        $response = $normalizer->normalize('200', $normalizer->declarations($operation, $references)[200], $operation, $references);

        $this->assertSame('Local', $response->description);
        $this->assertSame($this->tempDir . '/api.json', $response->rawSource->address->file);
        $this->assertSame($this->tempDir . '/response.yaml', $response->declaration->address->file);
        $this->assertSame($this->tempDir . '/response.yaml', $response->headers['x-count']->schema->address->file);
    }

    public function testEmptyContentIsNoContentAndMissingModernResponsesRemainUndescribed(): void
    {
        [$operation, $references, $normalizer] = $this->prepare(['200' => ['description' => 'Empty', 'content' => (object) []]]);
        $response = $normalizer->normalize('200', $normalizer->declarations($operation, $references)[200], $operation, $references);
        $this->assertSame([], $response->content);

        [$operation, $references, $normalizer] = $this->prepare(null);
        $this->assertSame([], $normalizer->declarations($operation, $references));
    }

    #[DataProvider('invalidDeclarations')]
    public function testInvalidStatusDeclarationsFailBeforeTheirGraphsAreRead(mixed $responses, string $version, string $message): void
    {
        [$operation, $references, $normalizer] = $this->prepare($responses, $version);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($message);
        $normalizer->declarations($operation, $references);
    }

    /**
     * Provide missing legacy declarations, malformed maps and unsupported status keys.
     */
    public static function invalidDeclarations(): iterable
    {
        yield [null, '2.0', 'Responses must be an object'];
        yield [null, '3.0.4', 'Responses must be an object'];
        yield [[], '3.1.2', 'Responses must be an object'];
        yield [(object) [], '3.1.2', 'at least one status'];
        yield [['x-provider' => true], '3.1.2', 'at least one status'];
        yield [['2XX' => ['$ref' => 'missing.json']], '2.0', 'Unsupported response status'];
        yield [['2xx' => (object) []], '3.1.2', 'Unsupported response status'];
        yield [['600' => (object) []], '3.1.2', 'Unsupported response status'];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidSelectedResponsesFailAtTheirSource(mixed $value, string $message): void
    {
        [$operation, $references, $normalizer] = $this->prepare(['200' => $value]);
        $declarations = $normalizer->declarations($operation, $references);

        try {
            $normalizer->normalize('200', $declarations[200], $operation, $references);
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertSame($this->tempDir . '/api.json', $exception->location->file);
            $this->assertStringStartsWith('/paths/~1items/get/responses/200', $exception->location->pointer);

            return;
        }

        $this->fail('An invalid selected response was accepted.');
    }

    /**
     * Provide selected response failures without duplicating schema validation tests.
     */
    public static function invalidResponses(): iterable
    {
        yield [null, 'response must be an object'];
        yield [(object) [], 'description string'];
        yield [['description' => 1], 'description string'];
        yield [['description' => 'OK', 'content' => []], 'map of media types'];
        yield [['$ref' => '#/paths/~1items/get/responses/200'], 'Cyclic response reference'];
    }

    /**
     * Prepare one real operation and its source-aware response normalizer.
     */
    private function prepare(mixed $responses, string $version = '3.1.2', string $method = 'get', array $root = []): array
    {
        $operation = $responses === null ? (object) [] : ['responses' => $responses];
        $document = $root + [
            $version === '2.0' ? 'swagger' : 'openapi' => $version,
            'paths' => ['/items' => [$method => $operation]],
        ];
        [$references] = $this->loadReferences($document);
        $media = new MediaNormalizer;

        return [
            (new OperationDiscovery)->discover($references)[0],
            $references,
            new ResponseNormalizer(new HeaderNormalizer($media), $media),
        ];
    }
}
