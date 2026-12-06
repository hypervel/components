<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\Generation\RawBodyResolver;
use Hypervel\SdkGenerator\Generation\ResponseCompiler;
use Hypervel\SdkGenerator\Generation\ResponseSelector;
use Hypervel\SdkGenerator\Generation\ResponseValueCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaPathCompiler;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ResponseNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;

class ResponseCompilerTest extends TestCase
{
    public function testExcludedDeclarationsKeepPrecedenceWithoutLoadingTheirBodies(): void
    {
        [$compiler, $operation, $sources] = $this->prepare([
            '200' => ['$ref' => 'missing.json'],
            '204' => 'unselected invalid response',
            '2XX' => ['description' => 'Success', 'content' => ['application/json' => ['schema' => ['type' => 'string']]]],
            'default' => ['description' => 'Fallback', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
        ]);
        $mapping = ResponseMapping::make()->statuses('2XX', 'default')->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame([200, 204, '2XX', 'default'], $result->declarations);
        $this->assertSame(['200', '204'], $result->branches[0]->status->excluded);
        $this->assertSame([205], $result->branches[0]->bodylessStatuses);
        $this->assertSame(['2XX'], $result->branches[1]->status->excluded);
        $this->assertSame([304], $result->branches[1]->bodylessStatuses);
        $this->assertSame(ResponseDecoder::Json, $result->branches[0]->value->decoder);
        $this->assertSame(ResponseDecoder::Text, $result->branches[1]->value->decoder);
        $this->assertCount(1, $sources->documents());
    }

    public function testDeclaredNoContentCanShareATypePolicyWithABodyBearingResponse(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['description' => 'Value', 'content' => ['application/json' => ['schema' => ['type' => 'integer']]]],
            '204' => ['description' => 'Empty', 'content' => ['application/json' => ['schema' => ['$ref' => 'missing.json']]]],
        ]);
        $mapping = ResponseMapping::make()->type('string')->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame('string', $result->branches[0]->value->path->schema->type);
        $this->assertSame([], $result->branches[0]->bodylessStatuses);
        $this->assertSame(ResponseDecoder::None, $result->branches[1]->value->decoder);
        $this->assertSame([], $result->branches[1]->media);
    }

    public function testWhollyBodylessSelectionsRejectTypedPolicies(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['description' => 'Headers']], method: 'head');
        $mapping = ResponseMapping::make()->type('string')->freeze($this->packageLayout());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('every selected response is no-content');
        $compiler->compile($operation, $mapping);
    }

    #[DataProvider('undescribedResponses')]
    public function testUndescribedSuccessesStaySeparateFromSourceDeclarations(?array $responses, string $method, ResponseDecoder $decoder, bool $warns): void
    {
        [$compiler, $operation, $sources] = $this->prepare($responses, method: $method);
        $result = $compiler->compile($operation, null);

        $this->assertCount(1, $result->branches);
        $this->assertNull($result->branches[0]->source);
        $this->assertNull($result->branches[0]->status);
        $this->assertSame([], $result->branches[0]->media);
        $this->assertSame($decoder, $result->branches[0]->value->decoder);
        $this->assertSame([], $result->branches[0]->bodylessStatuses);
        $this->assertCount($warns ? 1 : 0, $result->warnings);
        $this->assertCount(1, $sources->documents());
    }

    /**
     * Cover absent and error-only response maps without reading excluded errors.
     */
    public static function undescribedResponses(): iterable
    {
        yield [null, 'get', ResponseDecoder::Stream, true];
        yield [['404' => ['$ref' => 'missing.json']], 'get', ResponseDecoder::Stream, true];
        yield [null, 'head', ResponseDecoder::None, false];
    }

    public function testExplicitUndescribedDecodingHasOnlySuccessfulBodylessGuards(): void
    {
        [$compiler, $operation] = $this->prepare(['404' => ['$ref' => 'missing.json']]);
        $mapping = ResponseMapping::make()->media('application/json')->type('string')->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame([404], $result->declarations);
        $this->assertSame([], $result->warnings);
        $this->assertSame([204, 205], $result->branches[0]->bodylessStatuses);
        $this->assertSame('string', $result->branches[0]->value->path->opaqueType);
        $this->assertNull($result->branches[0]->value->path->schema);
    }

    public function testExplicitStatusesSelectRealErrorsRatherThanTriggeringTheFallback(): void
    {
        [$compiler, $operation] = $this->prepare(['404' => ['description' => 'Missing', 'content' => ['text/plain' => (object) []]]]);
        $mapping = ResponseMapping::make()->statuses(404)->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame('404', $result->branches[0]->status->value);
        $this->assertSame(ResponseDecoder::Text, $result->branches[0]->value->decoder);
        $this->assertSame([], $result->warnings);
    }

    public function testDeclaredJsonWithoutASchemaIsUnconstrained(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['description' => 'Value', 'content' => ['application/json' => (object) []]]]);
        $result = $compiler->compile($operation, null);

        $this->assertSame(ResponseDecoder::Json, $result->branches[0]->value->decoder);
        $this->assertNull($result->branches[0]->value->path->schema);
        $this->assertNull($result->branches[0]->value->path->opaqueType);
    }

    public function testUndescribedJsonAllowsAnExplicitMixedMapping(): void
    {
        [$compiler, $operation] = $this->prepare(null);
        $mapping = ResponseMapping::make()->media('application/json')->servedAs('text/plain', 'application/octet-stream')->type('mixed')->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame(ResponseDecoder::Json, $result->branches[0]->value->decoder);
        $this->assertSame('mixed', $result->branches[0]->value->path->opaqueType);
        $this->assertSame('application/json', $result->branches[0]->media[0]->type->value);
        $this->assertTrue($result->branches[0]->media[0]->matches(MediaType::parse('text/plain')));
        $this->assertTrue($result->branches[0]->media[0]->matches(MediaType::parse('application/octet-stream')));
        $this->assertFalse($result->branches[0]->media[0]->matches(MediaType::parse('application/json')));
    }

    #[DataProvider('explicitUndescribedModes')]
    public function testExplicitUndescribedModesDoNotWarnOrInventMedia(ResponseMapping $mapping, ResponseDecoder $decoder): void
    {
        [$compiler, $operation] = $this->prepare(null);
        $result = $compiler->compile($operation, $mapping->freeze($this->packageLayout()));

        $this->assertSame($decoder, $result->branches[0]->value->decoder);
        $this->assertSame([], $result->branches[0]->media);
        $this->assertSame([], $result->branches[0]->bodylessStatuses);
        $this->assertSame([], $result->warnings);
    }

    /**
     * Keep explicit raw and no-content choices distinct from an automatic fallback.
     */
    public static function explicitUndescribedModes(): iterable
    {
        yield [ResponseMapping::make()->stream(), ResponseDecoder::Stream];
        yield [ResponseMapping::make()->noContent(), ResponseDecoder::None];
    }

    #[DataProvider('inapplicablePolicies')]
    public function testInapplicablePoliciesFailInsteadOfChangingTheContract(?array $responses, string $method, ResponseMapping $mapping, string $message): void
    {
        [$compiler, $operation] = $this->prepare($responses, method: $method);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);
        $compiler->compile($operation, $mapping->freeze($this->packageLayout()));
    }

    /**
     * Cover missing codec, incompatible media and genuinely bodyless failures.
     */
    public static function inapplicablePolicies(): iterable
    {
        yield [null, 'get', ResponseMapping::make()->type('string'), 'require a concrete'];
        yield [null, 'get', ResponseMapping::make()->media('application/json'), 'require ResponseMapping::type()'];
        yield [null, 'get', ResponseMapping::make()->media('application/x-ndjson')->jsonLines(), 'require ResponseMapping::type()'];
        yield [null, 'head', ResponseMapping::make()->type('string'), 'HEAD responses are no-content'];
        yield [null, 'get', ResponseMapping::make()->statuses(200), 'is not declared'];
        yield [
            ['200' => ['description' => 'Text', 'content' => ['text/plain' => (object) []]]],
            'get',
            ResponseMapping::make()->media('application/json'),
            'matches no declared representation',
        ];
    }

    public function testSelectedMediaKeepsExcludedParameterizedPrecedence(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['description' => 'Value', 'content' => [
            'application/json;stream=watch' => ['schema' => ['$ref' => 'missing.json']],
            'application/json' => ['schema' => ['type' => 'string']],
        ]]]);
        $result = $compiler->compile($operation, null);
        $selection = $result->branches[0]->media[0];

        $this->assertTrue($selection->matches(MediaType::parse('application/json')));
        $this->assertFalse($selection->matches(MediaType::parse('application/json;stream=watch')));
        $this->assertSame(ResponseDecoder::Json, $result->branches[0]->value->decoder);
    }

    public function testSwaggerFilesNeedNoInventedMediaAndMissingSchemasRemainEmpty(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['description' => 'Download', 'schema' => ['type' => 'file']],
            '201' => ['description' => 'No body'],
        ], version: '2.0');
        $result = $compiler->compile($operation, null);

        $this->assertSame(ResponseDecoder::Stream, $result->branches[0]->value->decoder);
        $this->assertTrue($result->branches[0]->media[0]->content->unspecified);
        $this->assertSame(ResponseDecoder::None, $result->branches[1]->value->decoder);
    }

    public function testExplicitStreamsRetainAllMediaWithoutLoadingTheirSchemas(): void
    {
        [$compiler, $operation, $sources] = $this->prepare(['200' => ['description' => 'Export', 'content' => [
            'application/json' => ['schema' => ['$ref' => 'missing-json.json']],
            'text/*' => ['schema' => ['$ref' => 'missing-text.json']],
        ]]]);
        $result = $compiler->compile($operation, ResponseMapping::make()->stream()->freeze($this->packageLayout()));

        $this->assertCount(1, $result->branches);
        $this->assertSame(['application/json', 'text/*'], array_map(static fn ($selection) => $selection->type->value, $result->branches[0]->media));
        $this->assertSame(ResponseDecoder::Stream, $result->branches[0]->value->decoder);
        $this->assertCount(1, $sources->documents());

        $selected = $compiler->compile($operation, ResponseMapping::make()->stream()->media('text/*', 'application/json')->freeze($this->packageLayout()));
        $this->assertCount(1, $selected->branches[0]->media);
        $this->assertSame('text/*', $selected->branches[0]->media[0]->type->value);
        $this->assertSame(ResponseDecoder::Stream, $selected->branches[0]->value->decoder);

        $served = $compiler->compile($operation, ResponseMapping::make()->stream()->servedAs('application/octet-stream', 'text/plain')->freeze($this->packageLayout()));

        foreach ($served->branches[0]->media as $selection) {
            $this->assertTrue($selection->matches(MediaType::parse('application/octet-stream')));
            $this->assertTrue($selection->matches(MediaType::parse('text/plain')));
            $this->assertFalse($selection->matches(MediaType::parse($selection->type->value)));
        }
    }

    public function testEnvelopeCompilationProducesOnlyTheSelectedLeafUse(): void
    {
        [$compiler, $operation, $sources] = $this->prepare(['200' => ['description' => 'Envelope', 'content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'properties' => ['value' => ['type' => 'string'], 'unused' => ['$ref' => 'missing.json']],
        ]]]]]);
        $mapping = ResponseMapping::make()->path('value')->freeze($this->packageLayout());
        $result = $compiler->compile($operation, $mapping);

        $this->assertSame(['value'], $result->branches[0]->value->path->segments);
        $this->assertStringEndsWith('/properties/value', $result->branches[0]->value->path->schema->source->address->pointer);
        $this->assertCount(1, $sources->documents());
    }

    /**
     * Assemble the real source, selection and schema collaborators for one operation.
     */
    private function prepare(?array $responses, string $version = '3.1.2', string $method = 'get'): array
    {
        $definition = $this->tempDir . '/sdk.php';
        $operation = ['operationId' => 'getValue'];

        if ($responses !== null) {
            $operation['responses'] = $responses;
        }

        $document = [$version === '2.0' ? 'swagger' : 'openapi' => $version, 'paths' => ['/value' => [$method => $operation]]];
        [$references, $sources] = $this->loadReferences($document, OpenApiSource::file('api.json'));
        $configuration = $sources->configuration;
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector((new TypeMapping)->freeze($this->packageLayout(), [$configuration->entry->source => $configuration]));
        $types = new TypeResolver;
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, $types, new SchemaAncestry($references, $schemas));
        $media = new MediaNormalizer;
        $values = new ResponseValueCompiler(new RawBodyResolver($references), $schemas, $compositions, new SchemaPathCompiler($schemas, new ObjectNormalizer, new ArrayNormalizer), $types);

        return [
            new ResponseCompiler($references, new ResponseNormalizer(new HeaderNormalizer($media), $media), new ResponseSelector($definition, null, []), new MediaSelector, $media, $values),
            (new OperationDiscovery)->discover($references)[0],
            $sources,
        ];
    }
}
