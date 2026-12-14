<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class HeaderNormalizerTest extends TestCase
{
    public function testHeaderNamesAreNormalizedWithoutDiscardingSourceMetadata(): void
    {
        $headers = $this->normalize([
            'Content-Type' => ['invalid' => true],
            'Set-Cookie' => ['schema' => ['type' => 'string'], 'example' => 'session=abc; Secure'],
            'X-Request-Id' => ['schema' => ['type' => 'string'], 'required' => true, 'deprecated' => true],
            '200' => ['schema' => ['type' => 'integer']],
        ]);

        $this->assertSame([200, 'set-cookie', 'x-request-id'], array_keys($headers));
        $this->assertSame('200', $headers[200]->name);
        $this->assertSame('Set-Cookie', $headers['set-cookie']->name);
        $this->assertSame('session=abc; Secure', $headers['set-cookie']->declaration->node->get('example')->value);
        $this->assertSame('simple', $headers['set-cookie']->style);
        $this->assertFalse($headers['set-cookie']->explode);
        $this->assertFalse($headers['set-cookie']->required);
        $this->assertTrue($headers['x-request-id']->required);
        $this->assertTrue($headers['x-request-id']->deprecated);
    }

    public function testMissingAndEmptyHeaderMapsHaveNoDeclarations(): void
    {
        $this->assertSame([], $this->normalize(null));
        $this->assertSame([], $this->normalize((object) []));
    }

    public function testReferencesKeepTheirUseSiteAndPermittedDescriptionOverride(): void
    {
        $this->files->put($this->tempDir . '/header.yaml', "description: Shared\nschema:\n  \$ref: missing.yaml\n");
        $headers = $this->normalize(['X-Count' => ['$ref' => 'header.yaml', 'description' => 'Local']]);
        $header = $headers['x-count'];

        $this->assertSame('Local', $header->description);
        $this->assertSame($this->tempDir . '/api.json', $header->rawSource->address->file);
        $this->assertSame($this->tempDir . '/header.yaml', $header->declaration->address->file);
        $this->assertSame('missing.yaml', $header->schema->node->get('$ref')->value);

        $older = $this->normalize(['X-Count' => ['$ref' => 'header.yaml', 'description' => false]], '3.0.4');
        $this->assertSame('Shared', $older['x-count']->description);
    }

    public function testContentHeadersDeferSchemaVocabularyAndDoNotApplySimpleStyle(): void
    {
        $headers = $this->normalize(['X-Filter' => ['content' => [
            'application/json' => ['schema' => [
                '$schema' => 'https://provider.example/custom', 'type' => ['custom' => true],
            ]],
        ]]]);
        $header = $headers['x-filter'];

        $this->assertSame('application/json', $header->contentType->value);
        $this->assertNull($header->style);
        $this->assertTrue($header->schema->node->get('type')->get('custom')->value);
        $this->assertSame('/paths/~1items/get/responses/200/headers/X-Filter/content/application~1json/schema', $header->schema->address->pointer);
    }

    public function testSwaggerHeadersKeepInlineSchemaAddressesAndCollectionFormats(): void
    {
        $header = $this->normalize(['X-Ids' => [
            'type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'pipes',
            'description' => 'Selected IDs.',
        ]], '2.0')['x-ids'];

        $this->assertSame('pipes', $header->collectionFormat);
        $this->assertNull($header->style);
        $this->assertSame($header->declaration, $header->schema);
        $this->assertSame('Selected IDs.', $header->description);
        $this->assertSame('csv', $this->normalize(['X-Ids' => [
            'type' => 'array', 'items' => ['type' => 'integer'],
        ]], '2.0')['x-ids']->collectionFormat);
    }

    #[DataProvider('invalidHeaders')]
    public function testInvalidConsumedHeaderMetadataFailsAtItsSource(mixed $headers, string $version, string $message): void
    {
        try {
            $this->normalize($headers, $version);
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
            $this->assertSame($this->tempDir . '/api.json', $exception->location->file);
            $this->assertStringStartsWith('/paths/~1items/get/responses/200/headers', $exception->location->pointer);

            return;
        }

        $this->fail('Invalid header metadata was accepted.');
    }

    /**
     * Provide header naming, reference and serialization failures.
     */
    public static function invalidHeaders(): iterable
    {
        yield [[], '3.1.2', 'Headers must be an object'];
        yield [['X-Value' => null], '3.1.2', 'header must be an object'];
        yield [['Bad Header' => ['schema' => true]], '3.1.2', 'token syntax'];
        yield [['X-ID' => ['schema' => true], 'x-id' => ['schema' => true]], '3.1.2', 'collides'];
        yield [['X-Value' => (object) []], '3.1.2', 'exactly one schema or content'];
        yield [['X-Value' => ['schema' => true, 'content' => ['text/plain' => (object) []]]], '3.1.2', 'exactly one schema or content'];
        yield [['X-Value' => ['schema' => true, 'style' => 'form']], '3.1.2', 'style must be simple'];
        yield [['X-Value' => ['schema' => true, 'explode' => 'true']], '3.1.2', '[explode] must be a boolean'];
        yield [['X-Value' => ['schema' => true, 'required' => 1]], '3.1.2', '[required] must be a boolean'];
        yield [['X-Value' => ['schema' => true, 'description' => 1]], '3.1.2', '[description] must be a string'];

        foreach (['name', 'in', 'allowReserved', 'allowEmptyValue'] as $field) {
            yield [['X-Value' => ['schema' => true, $field => false]], '3.1.2', "cannot declare [{$field}]"];
        }

        yield [['X-Value' => ['content' => (object) []]], '3.1.2', 'exactly one media type'];
        yield [['X-Value' => ['content' => ['application/json' => [], 'text/plain' => []]]], '3.1.2', 'exactly one media type'];
        yield [['X-Value' => ['content' => ['application/json' => []]]], '3.1.2', 'media content must be an object'];
        yield [['X-Value' => ['content' => ['invalid' => (object) []]]], '3.1.2', 'media type'];
        yield [['X-Value' => ['content' => ['application/json' => ['$ref' => '#/components/mediaTypes/Value']]]], '3.2.0', 'reusable Media Type Objects'];
        yield [['X-Value' => ['type' => 'file']], '2.0', 'supported primitive or array type'];
        yield [['X-Value' => ['type' => 'array', 'items' => ['type' => 'string'], 'collectionFormat' => 'multi']], '2.0', 'collectionFormat'];
        yield [['X-Value' => ['$ref' => '#/headers/X-Value']], '2.0', 'do not support references'];
        yield [['X-Value' => ['$ref' => '#/paths/~1items/get/responses/200/headers/X-Value']], '3.1.2', 'Cyclic header reference'];
    }

    /**
     * Normalize response headers through the real local reference resolver.
     */
    private function normalize(mixed $headers, string $version = '3.1.2'): array
    {
        $response = ['description' => 'OK'];

        if ($headers !== null) {
            $response['headers'] = $headers;
        }

        $document = [
            $version === '2.0' ? 'swagger' : 'openapi' => $version,
            'paths' => ['/items' => ['get' => ['responses' => ['200' => $response]]]],
        ];
        [$references] = $this->loadReferences($document);
        $target = $references->entry()->get('paths')->get('/items')->get('get')->get('responses')->get('200')->get('headers');

        return (new HeaderNormalizer(new MediaNormalizer))->normalize($target, $references);
    }
}
