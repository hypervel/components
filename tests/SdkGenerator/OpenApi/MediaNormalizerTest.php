<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class MediaNormalizerTest extends TestCase
{
    public function testCandidatesRetainSourceSchemasAndDeferUnselectedContent(): void
    {
        $source = $this->source([
            'application/json' => [
                'schema' => ['$ref' => 'unloaded.json'],
                'encoding' => ['payload' => ['contentType' => 'application/json']],
                'example' => ['id' => 1],
            ],
            'application/xml' => 'unused invalid content',
        ]);
        $normalizer = new MediaNormalizer;
        $content = $normalizer->content($source);
        $normalizer->validate($content[0], OpenApiVersion::OpenApi31);

        $this->assertCount(2, $content);
        $this->assertSame('unloaded.json', $content[0]->schema->node->get('$ref')->value);
        $this->assertSame('/content/application~1json/encoding', $content[0]->encoding->address->pointer);
        $this->assertSame(1, $content[0]->rawSource->node->get('example')->get('id')->value);
        $this->assertFalse($content[0]->unspecified);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Selected media content must be an object');
        $normalizer->validate($content[1], OpenApiVersion::OpenApi31);
    }

    public function testEquivalentContentMapKeysFailWithBothSourcePointers(): void
    {
        $source = $this->source([
            'application/json; charset=UTF-8' => ['schema' => ['$ref' => 'unloaded.json']],
            'APPLICATION/JSON; CHARSET="utf-8"' => ['schema' => ['$ref' => 'also-unloaded.json']],
        ]);

        try {
            (new MediaNormalizer)->content($source);
            $this->fail('Equivalent media keys must not choose a schema by source order.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($source->get('APPLICATION/JSON; CHARSET="utf-8"')->node->location, $exception->location);
            $this->assertStringContainsString((string) $source->get('application/json; charset=UTF-8')->node->location, $exception->getMessage());
            $this->assertStringContainsString('correct the source with a patch', $exception->getMessage());
        }
    }

    #[DataProvider('swaggerFields')]
    public function testEquivalentSwaggerMediaEntriesShareTheirSingleSchema(string $field): void
    {
        [$operation, $references] = $this->swagger([$field => ['application/json;charset=UTF-8', 'APPLICATION/JSON;CHARSET="utf-8"', 'text/plain']], []);
        $content = (new MediaNormalizer)->swagger($operation, $references, $field, $operation->rawSource, $operation->rawSource);

        $this->assertCount(2, $content);
        $this->assertSame('application/json; charset=utf-8', $content[0]->type->key());
        $this->assertSame('/' . $field . '/0', $content[0]->rawSource->address->pointer);
        $this->assertSame($operation->rawSource, $content[0]->schema);
        $this->assertSame('text/plain', $content[1]->type->value);
    }

    #[DataProvider('swaggerFields')]
    public function testOperationMediaReplacesOrClearsTheEntryList(string $field): void
    {
        [$operation, $references] = $this->swagger([$field => ['application/json']], [$field => ['text/plain']]);
        $normalizer = new MediaNormalizer;
        $content = $normalizer->swagger($operation, $references, $field, $operation->rawSource, null);

        $this->assertSame('text/plain', $content[0]->type->value);
        $this->assertSame('/paths/~1items/post/' . $field . '/0', $content[0]->rawSource->address->pointer);

        [$operation, $references] = $this->swagger([$field => ['application/json']], [$field => []]);
        $cleared = $normalizer->swagger($operation, $references, $field, $operation->rawSource, null);

        $this->assertTrue($cleared[0]->unspecified);
        $this->assertSame('*/*', $cleared[0]->type->value);
        $this->assertSame('/paths/~1items/post/' . $field, $cleared[0]->rawSource->address->pointer);

        [$operation, $references] = $this->swagger([$field => ['application/json']], []);
        $inherited = $normalizer->swagger($operation, $references, $field, $operation->rawSource, null);
        $this->assertSame('application/json', $inherited[0]->type->value);
        $this->assertSame('/' . $field . '/0', $inherited[0]->rawSource->address->pointer);
    }

    /**
     * Provide both inherited Swagger body media fields.
     */
    public static function swaggerFields(): iterable
    {
        yield ['consumes'];
        yield ['produces'];
    }

    public function testUnspecifiedMediaRetainsTheBodyAndMatchesLikeADeclaredRange(): void
    {
        [$operation, $references] = $this->swagger([], ['responses' => ['200' => ['description' => 'Download', 'schema' => ['type' => 'file']]]]);
        $owner = $operation->rawSource->get('responses')->get('200');
        $schema = $owner->get('schema');
        $content = (new MediaNormalizer)->swagger($operation, $references, 'produces', $owner, $schema)[0];
        $declared = MediaType::parse('*/*');

        $this->assertTrue($content->unspecified);
        $this->assertSame($schema, $content->schema);
        $this->assertSame('file', $content->schema->node->get('type')->value);
        $this->assertSame($owner, $content->rawSource);
        $this->assertSame($declared->key(), $content->type->key());
        $this->assertSame($declared->priority(), $content->type->priority());

        foreach (['application/json', 'text/plain', 'application/octet-stream'] as $value) {
            $actual = MediaType::parse($value);
            $this->assertSame($declared->matches($actual), $content->type->matches($actual));
            $this->assertSame($declared->overlaps($actual), $content->type->overlaps($actual));
        }
    }

    public function testOverriddenInvalidRootMediaIsNotConsumed(): void
    {
        [$operation, $references] = $this->swagger(['consumes' => false], ['consumes' => ['text/plain']]);
        $content = (new MediaNormalizer)->swagger($operation, $references, 'consumes', $operation->rawSource, null);

        $this->assertSame('text/plain', $content[0]->type->value);
    }

    #[DataProvider('invalidMediaLists')]
    public function testInvalidEffectiveSwaggerMediaFailsAtTheListEntry(mixed $value, string $pointer): void
    {
        [$operation, $references] = $this->swagger(['produces' => $value], []);

        try {
            (new MediaNormalizer)->swagger($operation, $references, 'produces', $operation->rawSource, null);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);

            return;
        }

        $this->fail('An invalid media declaration was accepted.');
    }

    /**
     * Provide malformed lists and media values.
     */
    public static function invalidMediaLists(): iterable
    {
        yield [false, '/produces'];
        yield [[1], '/produces/0'];
        yield [['invalid'], '/produces/0'];
    }

    #[DataProvider('unsupportedSelectedMedia')]
    public function testUnsupportedSelectedMediaFeaturesFailWithoutFollowingTheirReferences(array $value, string $field): void
    {
        $normalizer = new MediaNormalizer;
        $content = $normalizer->content($this->source(['application/json' => $value]))[0];

        try {
            $normalizer->validate($content, OpenApiVersion::OpenApi32);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/content/application~1json/' . $field, $exception->location->pointer);

            return;
        }

        $this->fail('An unsupported media feature was accepted.');
    }

    /**
     * Provide reusable and sequential OpenAPI 3.2 media constructs.
     */
    public static function unsupportedSelectedMedia(): iterable
    {
        yield [['$ref' => 'missing.json'], '$ref'];
        yield [['itemSchema' => ['$ref' => 'missing.json']], 'itemSchema'];
        yield [['prefixEncoding' => []], 'prefixEncoding'];
        yield [['itemEncoding' => (object) []], 'itemEncoding'];
    }

    public function testSingleRepresentationUsesTheSameSelectedContentValidation(): void
    {
        $content = (new MediaNormalizer)->single($this->source(['application/json' => ['schema' => true]]), OpenApiVersion::OpenApi31);
        $this->assertTrue($content->schema->node->value);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('exactly one media type');
        (new MediaNormalizer)->single($this->source((object) []), OpenApiVersion::OpenApi31);
    }

    /**
     * Build a media subtree without loading unrelated files.
     */
    private function source(mixed $value): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/content');

        return new SourceTarget(SourceNode::from($value, $location), new SourceAddress('/api.json', '/content'));
    }

    /**
     * Discover one Swagger operation with its entry-owned media defaults.
     */
    private function swagger(array $root, array $operation): array
    {
        $document = $root + ['swagger' => '2.0', 'paths' => ['/items' => ['post' => (object) $operation]]];
        [$references] = $this->loadReferences($document);

        return [(new OperationDiscovery)->discover($references)[0], $references];
    }
}
