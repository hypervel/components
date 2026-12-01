<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\RawBodyResolver;
use Hypervel\SdkGenerator\Generation\ResponseValueCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaPathCompiler;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ResponseValueCompilerTest extends TestCase
{
    #[DataProvider('decoders')]
    public function testConcreteMediaSelectsTheDecoderWithoutInventingSchemas(string $media, ResponseDecoder $decoder): void
    {
        [$compiler, $source] = $this->prepare(true);
        $value = $compiler->compile(null, MediaType::parse($media), $source->node->location);

        $this->assertSame($decoder, $value->decoder);
        $this->assertNull($value->path?->schema);
        $this->assertNull($value->path?->opaqueType);
    }

    /**
     * Keep concrete JSON/XML suffixes distinct from text and undecoded payloads.
     */
    public static function decoders(): iterable
    {
        yield ['application/problem+json', ResponseDecoder::Json];
        yield ['text/json', ResponseDecoder::Json];
        yield ['application/problem+xml', ResponseDecoder::Xml];
        yield ['text/xml', ResponseDecoder::Xml];
        yield ['text/plain', ResponseDecoder::Text];
        yield ['application/octet-stream', ResponseDecoder::Stream];
        yield ['application/vnd.provider', ResponseDecoder::Stream];
        yield ['application/*', ResponseDecoder::Stream];
    }

    public function testJsonLinesCompilesEachRecordsEnvelopeUsingTheOrdinaryLeafPolicy(): void
    {
        [$compiler, $source, $compositions, $policies] = $this->prepare([
            'type' => 'object',
            'properties' => ['value' => ['type' => 'integer'], 'unused' => ['$ref' => 'missing.json']],
        ], (new TypeMapping)->pointer('/components/schemas/Value/properties/value', 'string'));
        $mapping = ResponseMapping::make()->jsonLines()->path('value')->freeze($this->packageLayout());
        $value = $compiler->compile($source, MediaType::parse('application/x-ndjson'), $source->node->location, $mapping);

        $this->assertSame(ResponseDecoder::JsonLines, $value->decoder);
        $this->assertSame(['value'], $value->path->segments);
        $this->assertNull($value->path->schema->kinds);
        $this->assertSame(['string'], $compositions->resolve($value->path->schema)->types);
        $policies->validate();
    }

    public function testTextNarrowsItsUseWithoutChangingTheSharedJsonSchema(): void
    {
        [$compiler, $source, $compositions] = $this->prepare(['type' => ['string', 'null'], 'format' => 'date-time']);
        $text = $compiler->compile($source, MediaType::parse('text/plain'), $source->node->location);
        $json = $compiler->compile($source, MediaType::parse('application/json'), $source->node->location);

        $this->assertSame(['string'], $text->path->schema->kinds);
        $this->assertSame(['string'], $compositions->resolve($text->path->schema)->types);
        $this->assertSame('date-time', $compositions->resolve($text->path->schema)->branches[0]->format);
        $this->assertSame(['null', 'string'], $compositions->resolve($json->path->schema)->types);
    }

    public function testTypedTextRejectsNumericCoercionButAcceptsAnExplicitStringOverride(): void
    {
        [$compiler, $source, $compositions] = $this->prepare(['type' => 'integer']);

        try {
            $compiler->compile($source, MediaType::parse('text/plain'), $source->node->location);
            $this->fail('Text must not be silently parsed as a number.');
        } catch (InvalidDefinitionException $exception) {
            $this->assertStringContainsString('effective schema excludes strings', $exception->getMessage());
        }

        $mapping = ResponseMapping::make()->type('string')->freeze($this->packageLayout());
        $value = $compiler->compile($source, MediaType::parse('text/plain'), $source->node->location, $mapping);
        $this->assertSame(['string'], $compositions->resolve($value->path->schema)->types);
    }

    public function testOpaqueTextCanUseAStringTakingExternalAdapter(): void
    {
        [$compiler, $source] = $this->prepare(true);
        $mapping = ResponseMapping::make()->type(
            ExternalType::make(Stringable::class)->hydrateUsing(Str::class, 'of')->serializeUsing('toString')->providedBy('hypervel/support'),
        )->freeze($this->packageLayout());
        $value = $compiler->compile(null, MediaType::parse('text/plain'), $source->node->location, $mapping);

        $this->assertSame(ResponseDecoder::Text, $value->decoder);
        $this->assertNull($value->path->schema);
        $this->assertSame(Stringable::class, $value->path->opaqueType->class);
    }

    public function testRawAndXmlModesLeaveSchemaChildrenUnconsumed(): void
    {
        [$compiler, $source, , , $sources] = $this->prepare(['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]]);

        foreach (['application/xml', 'application/octet-stream'] as $media) {
            $this->assertNull($compiler->compile($source, MediaType::parse($media), $source->node->location)->path);
        }

        $this->assertCount(1, $sources->documents());
    }

    #[DataProvider('rawRoots')]
    public function testLegacyRawRootsTakePrecedenceOverMedia(string $version, array $schema, string $media): void
    {
        [$compiler, $source, , , $sources] = $this->prepare($schema, version: $version);
        $value = $compiler->compile($source, MediaType::parse($media), $source->node->location);

        $this->assertSame(ResponseDecoder::Stream, $value->decoder);
        $this->assertNull($value->path);
        $this->assertCount(1, $sources->documents());
    }

    /**
     * Cover legacy raw declarations independently of a concrete codec or media range.
     */
    public static function rawRoots(): iterable
    {
        foreach (['application/octet-stream', 'application/json', 'application/xml', 'text/plain', '*/*'] as $media) {
            yield ['2.0', ['type' => 'file'], $media];

            foreach (['2.0', '3.0.4'] as $version) {
                yield [$version, ['type' => 'string', 'format' => 'binary'], $media];
            }
        }
    }

    public function testLegacyReferencesUseTheTargetAndIgnoreSiblingFormats(): void
    {
        [$compiler, $source] = $this->prepare(
            ['$ref' => '#/definitions/Binary'],
            version: '2.0',
            schemas: ['Binary' => ['type' => 'file']],
        );
        $this->assertSame(ResponseDecoder::Stream, $compiler->compile($source, MediaType::parse('*/*'), $source->node->location)->decoder);

        [$compiler, $source] = $this->prepare(
            ['$ref' => '#/components/schemas/Text', 'format' => 'binary'],
            version: '3.0.4',
            schemas: ['Text' => ['type' => 'string']],
        );
        $this->assertSame(ResponseDecoder::Json, $compiler->compile($source, MediaType::parse('application/json'), $source->node->location)->decoder);
    }

    #[DataProvider('encodedOrNestedSchemas')]
    public function testEncodedAndNestedBinaryAnnotationsDoNotReplaceTheJsonDecoder(string $version, array $schema): void
    {
        [$compiler, $source] = $this->prepare($schema, version: $version);
        $value = $compiler->compile($source, MediaType::parse('application/json'), $source->node->location);

        $this->assertSame(ResponseDecoder::Json, $value->decoder);
        $this->assertSame($source, $value->path->schema->source);
    }

    /**
     * Preserve encoded strings and modern content metadata without lifting child formats.
     */
    public static function encodedOrNestedSchemas(): iterable
    {
        yield ['2.0', ['type' => 'string', 'format' => 'byte']];
        yield ['3.0.4', ['type' => 'string', 'format' => 'byte']];
        yield ['3.0.4', ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]];
        yield ['3.1.2', ['type' => 'string', 'format' => 'binary']];
        yield ['3.1.2', ['type' => 'string', 'contentEncoding' => 'base64', 'contentMediaType' => 'image/png']];
    }

    public function testModernRawMediaDoesNotRequireSchemaInspection(): void
    {
        [$compiler, $source] = $this->prepare((object) []);
        $this->assertSame(ResponseDecoder::Stream, $compiler->compile($source, MediaType::parse('image/png'), $source->node->location)->decoder);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('requires a concrete');
        $compiler->compile($source, MediaType::parse('image/*'), $source->node->location);
    }

    public function testRawRootsRejectDecodedSettings(): void
    {
        [$compiler, $source] = $this->prepare(['type' => 'file'], version: '2.0');

        foreach ([ResponseMapping::make()->type('string'), ResponseMapping::make()->path('value')] as $mapping) {
            try {
                $compiler->compile($source, MediaType::parse('application/json'), $source->node->location, $mapping->freeze($this->packageLayout()));
                $this->fail('Raw bytes cannot have decoded settings.');
            } catch (InvalidDefinitionException $exception) {
                $this->assertStringContainsString('cannot apply decoded', $exception->getMessage());
            }
        }
    }

    public function testExplicitModesSkipInspectionButAutomaticLegacyCyclesFail(): void
    {
        [$compiler, $source] = $this->prepare(['$ref' => '#/definitions/Value'], version: '2.0');

        foreach ([ResponseMapping::make()->stream(), ResponseMapping::make()->noContent()] as $mapping) {
            $configuration = $mapping->freeze($this->packageLayout());
            $this->assertNull($compiler->compile($source, MediaType::parse('application/json'), $source->node->location, $configuration)->path);
        }

        try {
            $compiler->compile($source, MediaType::parse('application/json'), $source->node->location);
            $this->fail('A cyclic legacy root must not be treated as raw data.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString('Cyclic body schema reference', $exception->getMessage());
            $this->assertSame($source->node->location, $exception->location);
        }
    }

    #[DataProvider('incompatibleMappings')]
    public function testInapplicableMappingsFailBeforeAnySchemaChildrenAreVisited(string $media, ResponseMapping $mapping, string $message): void
    {
        [$compiler, $source] = $this->prepare(['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]]);
        $configuration = $mapping->freeze($this->packageLayout());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);
        $compiler->compile($source, MediaType::parse($media), $source->node->location, $configuration);
    }

    /**
     * Reject guesses about codecs and unsupported decoded paths.
     */
    public static function incompatibleMappings(): iterable
    {
        yield ['application/*', ResponseMapping::make(), 'requires a concrete'];
        yield ['text/plain', ResponseMapping::make()->path('value'), 'cannot have an envelope path'];
        yield ['application/xml', ResponseMapping::make()->type('mixed'), 'cannot apply decoded'];
        yield ['application/octet-stream', ResponseMapping::make()->path('value'), 'cannot apply decoded'];
    }

    public function testAbsentSchemaCannotBeInventedByAnArrayMapping(): void
    {
        [$compiler, $source] = $this->prepare(true);
        $mapping = ResponseMapping::make()->type('array')->freeze($this->packageLayout());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('requires a known object or array wire shape');
        $compiler->compile(null, MediaType::parse('application/json'), $source->node->location, $mapping);
    }

    /**
     * Wire the real source, schema and mapping collaborators.
     */
    private function prepare(mixed $schema, ?TypeMapping $types = null, string $version = '3.1.2', array $schemas = []): array
    {
        $schemas = ['Value' => $schema] + $schemas;
        $document = $version === '2.0'
            ? ['swagger' => $version, 'definitions' => $schemas]
            : ['openapi' => $version, 'components' => ['schemas' => $schemas]];
        [$references, $sources] = $this->loadReferences($document, OpenApiSource::file('api.json'));
        $configuration = $sources->configuration;
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(), [$configuration->entry->source => $configuration]));
        $resolver = new TypeResolver;
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, $resolver, new SchemaAncestry($references, $schemas));

        return [
            new ResponseValueCompiler(new RawBodyResolver($references), $schemas, $compositions, new SchemaPathCompiler($schemas, new ObjectNormalizer, new ArrayNormalizer), $resolver),
            $version === '2.0' ? $references->entry()->get('definitions')->get('Value') : $references->entry()->get('components')->get('schemas')->get('Value'),
            $compositions,
            $policies,
            $sources,
        ];
    }
}
