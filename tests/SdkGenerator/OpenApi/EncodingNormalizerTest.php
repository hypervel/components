<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_keys;

class EncodingNormalizerTest extends TestCase
{
    public function testAbsentStylesKeepContentEncodingAndLiteralFieldNames(): void
    {
        $result = $this->normalize([
            'metadata.name' => ['contentType' => 'application/json;profile="a,b", image/*'],
            '200' => (object) [],
        ], properties: ['metadata.name', '200']);

        $this->assertSame([200, 'metadata.name'], array_keys($result));
        $this->assertNull($result['metadata.name']->style);
        $this->assertSame(['profile' => 'a,b'], $result['metadata.name']->contentTypes[0]->parameters);
        $this->assertTrue($result['metadata.name']->contentTypes[1]->isRange());
        $this->assertSame([], $result[200]->contentTypes);
        $this->assertSame('/paths/~1upload/post/requestBody/content/multipart~1form-data/encoding/200', $result[200]->rawSource->address->pointer);
    }

    #[DataProvider('styleEncodings')]
    public function testExplicitStylesRespectTheVersionAndReplaceContentType(string $version, string $media, array $fields, ?string $style, bool $explode, bool $reserved): void
    {
        $result = $this->normalize(['value' => $fields], $version, $media)['value'];

        $this->assertSame($style, $result->style);
        $this->assertSame($explode, $result->explode);
        $this->assertSame($reserved, $result->allowReserved);
        $this->assertSame($style === null ? ['image/png'] : [], array_column($result->contentTypes, 'value'));
    }

    /**
     * Cover ignored multipart styles and explicit false values that select style mode.
     */
    public static function styleEncodings(): iterable
    {
        yield ['3.0.4', 'multipart/form-data', ['style' => false, 'explode' => 'invalid', 'contentType' => 'image/png'], null, false, false];
        yield ['3.1.2', 'multipart/mixed', ['style' => false, 'contentType' => 'image/png'], null, false, false];
        yield ['3.0.4', 'application/x-www-form-urlencoded', ['explode' => false, 'contentType' => false], 'form', false, false];
        yield ['3.1.2', 'multipart/form-data', ['allowReserved' => false, 'contentType' => false], 'form', true, false];
        yield ['3.1.2', 'application/x-www-form-urlencoded', ['style' => 'pipeDelimited', 'allowReserved' => true], 'pipeDelimited', false, true];
        yield ['3.2.0', 'multipart/form-data', ['style' => 'deepObject', 'explode' => true], 'deepObject', true, false];
    }

    public function testMultipartHeadersResolveReferencesWithoutLoadingTheirSchemaGraph(): void
    {
        $this->files->put($this->tempDir . '/header.yaml', "required: true\nschema:\n  \$ref: missing.yaml\n");
        $result = $this->normalize(['value' => ['headers' => [
            'Content-Type' => ['$ref' => 'also-missing.yaml'],
            'X-Checksum' => ['$ref' => 'header.yaml'],
        ]]])['value'];

        $this->assertSame(['x-checksum'], array_keys($result->headers));
        $this->assertTrue($result->headers['x-checksum']->required);
        $this->assertSame('missing.yaml', $result->headers['x-checksum']->schema->node->get('$ref')->value);
        $this->assertSame($this->tempDir . '/header.yaml', $result->headers['x-checksum']->declaration->address->file);
        $this->assertSame([], $this->normalize(['value' => ['headers' => false]], media: 'application/x-www-form-urlencoded')['value']->headers);
    }

    public function testNonFormAndPrunedEncodingsDoNotConsumeUnusedValues(): void
    {
        $this->assertSame([], $this->normalize(false, media: 'application/json'));
        $this->assertSame([], $this->normalize(null));
        $this->assertSame([], $this->normalize(['value' => false], excluded: ['value']));
        $this->assertSame([], $this->normalize(['value' => ['headers' => ['X-Id' => ['$ref' => 'missing.yaml']]]], excluded: ['value']));
    }

    #[DataProvider('invalidEncodings')]
    public function testInvalidConsumedEncodingsFailAtTheirSource(mixed $encoding, string $version, array $properties, array $excluded, string $pointer): void
    {
        try {
            $this->normalize($encoding, $version, properties: $properties, excluded: $excluded);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/paths/~1upload/post/requestBody/content/multipart~1form-data/encoding' . $pointer, $exception->location->pointer);

            return;
        }

        $this->fail('Invalid encoding was accepted.');
    }

    /**
     * Cover malformed consumed metadata, unknown keys and unsupported nested encoding.
     */
    public static function invalidEncodings(): iterable
    {
        yield [[], '3.1.2', ['value'], [], ''];
        yield [['missing' => (object) []], '3.1.2', ['value'], ['missing'], '/missing'];
        yield [['value' => false], '3.1.2', ['value'], [], '/value'];
        yield [['value' => ['$ref' => 'encoding.yaml']], '3.1.2', ['value'], [], '/value/$ref'];
        yield [['value' => ['contentType' => []]], '3.1.2', ['value'], [], '/value/contentType'];
        yield [['value' => ['contentType' => 'image/png,']], '3.1.2', ['value'], [], '/value/contentType'];
        yield [['value' => ['style' => 'simple']], '3.1.2', ['value'], [], '/value/style'];
        yield [['value' => ['style' => 1]], '3.1.2', ['value'], [], '/value/style'];
        yield [['value' => ['explode' => 1]], '3.1.2', ['value'], [], '/value/explode'];
        yield [['value' => ['allowReserved' => null]], '3.1.2', ['value'], [], '/value/allowReserved'];
        yield [['value' => ['style' => 'deepObject']], '3.1.2', ['value'], [], '/value'];
        yield [['value' => ['style' => 'spaceDelimited', 'explode' => true]], '3.1.2', ['value'], [], '/value'];
        yield [['value' => ['style' => 'pipeDelimited', 'explode' => true]], '3.1.2', ['value'], [], '/value'];

        foreach (['encoding', 'prefixEncoding', 'itemEncoding'] as $field) {
            yield [['value' => [$field => (object) []]], '3.2.0', ['value'], [], '/value/' . $field];
        }
    }

    /**
     * Normalize selected request encodings through the real source and header loaders.
     */
    private function normalize(mixed $encoding, string $version = '3.1.2', string $media = 'multipart/form-data', array $properties = ['value'], array $excluded = []): array
    {
        $content = $encoding === null ? (object) [] : ['encoding' => $encoding];
        $document = [
            'openapi' => $version,
            'paths' => ['/upload' => ['post' => ['requestBody' => ['content' => [$media => $content]]]]],
        ];
        [$references] = $this->loadReferences($document);
        $target = $references->entry()->get('paths')->get('/upload')->get('post')->get('requestBody')->get('content');
        $normalizer = new MediaNormalizer;
        $selected = $normalizer->content($target)[0];

        return (new EncodingNormalizer($references, new HeaderNormalizer($normalizer)))->normalize($selected, $selected->type, $properties, $excluded);
    }
}
