<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\AuthenticationSelector;
use Hypervel\SdkGenerator\Generation\FormCompiler;
use Hypervel\SdkGenerator\Generation\FormContentTypeResolver;
use Hypervel\SdkGenerator\Generation\FormSchemaCompiler;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\Generation\OperationCompiler;
use Hypervel\SdkGenerator\Generation\PaginationCompiler;
use Hypervel\SdkGenerator\Generation\PaginationSelector;
use Hypervel\SdkGenerator\Generation\ParameterCompiler;
use Hypervel\SdkGenerator\Generation\ParameterSelector;
use Hypervel\SdkGenerator\Generation\RawBodyResolver;
use Hypervel\SdkGenerator\Generation\RequestBodyCompiler;
use Hypervel\SdkGenerator\Generation\RequestMediaSelector;
use Hypervel\SdkGenerator\Generation\ResponseCompiler;
use Hypervel\SdkGenerator\Generation\ResponseSelector;
use Hypervel\SdkGenerator\Generation\ResponseValueCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaPathCompiler;
use Hypervel\SdkGenerator\Generation\TransportSelector;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\Generation\VariantSelector;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\EncodingNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\HeaderNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\RequestBodyNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ResponseNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecurityNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecuritySchemeNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ServerNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;

use function array_map;
use function iterator_to_array;

class OperationCompilerTest extends TestCase
{
    public function testWatchVariantChangesOnlyItsOwnPoliciesAndRetainsOrdinaryRequest(): void
    {
        $schema = ['type' => 'object', 'properties' => ['data' => ['type' => 'string']]];
        [$compiler, $operation, $server, $selectors] = $this->prepare([
            'parameters' => [['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
            'responses' => ['200' => ['description' => 'Items', 'content' => [
                'application/json' => ['schema' => $schema],
                'application/json;stream=watch' => ['schema' => ['$ref' => 'unloaded-watch.json']],
            ]]],
        ], [OperationVariant::make('Watch')->fixedParameter('watch', true)->accept('application/json;stream=watch')->withoutPagination()->streaming()], ResponseMapping::make()->statuses(200));
        [$ordinary, $watch] = $compiler->compile($operation, $server);

        $this->assertNull($ordinary->variant);
        $this->assertSame('Watch', $watch->variant);
        $this->assertSame($operation, $ordinary->source);
        $this->assertSame($operation, $watch->source);
        $this->assertSame($ordinary->parameters, $watch->parameters);
        $this->assertSame([], $ordinary->fixedParameters);
        $this->assertSame($ordinary->parameters[0], $watch->fixedParameters[0]['parameter']);
        $this->assertTrue($watch->fixedParameters[0]['value']->value);
        $this->assertSame('application/json', $ordinary->responses->branches[0]->media[0]->type->value);
        $this->assertSame('application/json;stream=watch', $watch->responses->branches[0]->media[0]->type->value);
        $this->assertSame(['200'], $watch->responsePolicy->statuses);
        $this->assertSame(ResponseDecoder::Stream, $watch->responses->branches[0]->value->decoder);
        $this->assertNull($watch->responses->branches[0]->value->path);
        $this->assertSame([$watch->parameters[0]->schema], iterator_to_array($watch->schemaUses(), false));
        $this->assertSame([], $ordinary->responsePolicy->media);
        $this->assertSame(Transport::Ordinary, $ordinary->transport);
        $this->assertSame(Transport::StreamingResponse, $watch->transport);
        $this->assertTrue($ordinary->inheritPagination);
        $this->assertFalse($watch->inheritPagination);
        $this->assertSame($ordinary->security, $watch->security);
        $this->assertSame([
            $ordinary->parameters[0]->schema,
            $ordinary->responses->branches[0]->value->path->schema,
        ], iterator_to_array($ordinary->schemaUses(), false));

        foreach ($selectors as $selector) {
            $selector->validate();
        }
    }

    public function testPaginationReadsRawEnvelopeAndVariantsInheritOrOptOut(): void
    {
        [$compiler, $operation, $server, $selectors] = $this->prepare(
            [
                'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
                'responses' => [
                    '200' => ['description' => 'Envelope', 'content' => ['application/json' => ['schema' => [
                        'type' => 'object', 'properties' => [
                            'value' => ['type' => 'string'],
                            'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ]]]],
                ],
            ],
            [OperationVariant::make('Alias'), OperationVariant::make('Watch')->response(ResponseMapping::make()->stream())->withoutPagination()->streaming()],
            ResponseMapping::make()->path('value'),
            pagination: Pagination::page(perPageParameter: null, items: 'items')
        );

        [$ordinary, $alias, $watch] = $compiler->compile($operation, $server);

        $this->assertSame(['value'], $ordinary->responses->branches[0]->value->path->segments);
        $this->assertSame(['items'], $ordinary->pagination->responses[0]->items->segments);
        $this->assertSame($ordinary->pagination->configuration, $alias->pagination->configuration);
        $this->assertSame(['items'], $alias->pagination->responses[0]->items->segments);
        $this->assertNull($watch->pagination);
        $this->assertContains($ordinary->pagination->responses[0]->items->schema, iterator_to_array($ordinary->schemaUses(), false));

        foreach ($selectors as $selector) {
            $selector->validate();
        }
    }

    public function testVariantsInheritOrReplaceTheWholeParameterPolicy(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'parameters' => [
                ['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                ['name' => 'manager', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'mode', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
        ], [
            OperationVariant::make('Alias'),
            OperationVariant::make('Reset')->parameters(ParameterMapping::make()),
            OperationVariant::make('Watch')->fixedParameter('watch', true),
        ], parameters: ParameterMapping::make()->exclude('watch')->required('manager')->fixed('mode', 'ordinary'));
        [$ordinary, $alias, $reset, $watch] = $compiler->compile($operation, $server);

        $this->assertSame(['manager', 'mode'], array_map(static fn ($parameter): string => $parameter->source->name, $ordinary->parameters));
        $this->assertTrue($ordinary->parameters[0]->source->required);
        $this->assertSame('ordinary', $ordinary->fixedParameters[0]['value']->value);
        $this->assertSame($ordinary->parameters, $alias->parameters);
        $this->assertSame($ordinary->fixedParameters, $alias->fixedParameters);
        $this->assertCount(3, $reset->parameters);
        $this->assertFalse($reset->parameters[1]->source->required);
        $this->assertSame([], $reset->fixedParameters);
        $this->assertSame($reset->parameters, $watch->parameters);
        $this->assertTrue($watch->fixedParameters[0]['value']->value);
        $this->assertSame($ordinary->parameters[1], $reset->parameters[2]);
    }

    public function testExcludedParameterSchemasAreNotCompiled(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'parameters' => [['name' => 'unused', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'schema' => ['$ref' => 'missing.json']]],
        ], parameters: ParameterMapping::make()->exclude('unused'));

        $this->assertSame([], $compiler->compile($operation, $server)[0]->parameters);
    }

    public function testFixedPageCannotAlsoBeControlledByInheritedPagination(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Items', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]]]]],
        ], [OperationVariant::make('FirstPage')->fixedParameter('page', 1)], pagination: Pagination::page(perPageParameter: null));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('has a fixed value');
        $compiler->compile($operation, $server);
    }

    public function testStreamingVariantCannotInheritPagination(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Items', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]]]]],
        ], [OperationVariant::make('Watch')->streaming()], pagination: Pagination::page(perPageParameter: null));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('withoutPagination()');
        $compiler->compile($operation, $server);
    }

    public function testVariantResponseReplacesThePolicyWhileRequestMediaSelectsItsOwnBody(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'requestBody' => ['content' => [
                'application/json' => ['schema' => ['type' => 'string']],
                'application/xml' => ['schema' => ['$ref' => 'unloaded.xml.json']],
            ]],
            'responses' => ['200' => ['description' => 'Envelope', 'content' => ['application/json' => ['schema' => [
                'type' => 'object', 'properties' => ['data' => ['type' => 'string']],
            ]]]]],
        ], [OperationVariant::make('Xml')->requestMedia('application/xml')->response(ResponseMapping::make()->noContent())], ResponseMapping::make()->path('data'));
        [$ordinary, $xml] = $compiler->compile($operation, $server);

        $this->assertSame(BodyEncoder::Json, $ordinary->body->encoder);
        $this->assertSame(BodyEncoder::Xml, $xml->body->encoder);
        $this->assertFalse($xml->body->source->required);
        $this->assertSame(['data'], $ordinary->responsePolicy->path);
        $this->assertSame([], $xml->responsePolicy->path);
        $this->assertSame(ResponseDecoder::None, $xml->responses->branches[0]->value->decoder);
        $this->assertSame([], iterator_to_array($xml->schemaUses(), false));
        $this->assertSame([
            $ordinary->body->schema,
            $ordinary->responses->branches[0]->value->path->schema,
        ], iterator_to_array($ordinary->schemaUses(), false));
    }

    public function testAcceptOverridesMediaWithoutDiscardingAnExplicitJsonLinesContract(): void
    {
        $schema = ['type' => 'object', 'properties' => ['data' => ['type' => 'string']]];
        [$compiler, $operation, $server] = $this->prepare([
            'responses' => ['200' => ['description' => 'Events', 'content' => [
                'application/json' => ['schema' => $schema],
                'application/x-ndjson' => ['schema' => $schema],
            ]]],
        ], [OperationVariant::make('Events')
            ->response(ResponseMapping::make()->statuses(200)->media('application/json')->path('data')->jsonLines())
            ->accept('application/x-ndjson')->streaming()]);
        [$ordinary, $events] = $compiler->compile($operation, $server);

        $this->assertSame(ResponseDecoder::Json, $ordinary->responses->branches[0]->value->decoder);
        $this->assertSame(ResponseDecoder::JsonLines, $events->responses->branches[0]->value->decoder);
        $this->assertSame(['data'], $events->responses->branches[0]->value->path->segments);
        $this->assertSame('application/x-ndjson', $events->responses->branches[0]->media[0]->type->value);
        $this->assertSame(['200'], $events->responsePolicy->statuses);
    }

    public function testOrdinaryVariantDoesNotInheritATransportSynthesizedStreamMode(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'responses' => ['200' => ['description' => 'Value', 'content' => ['application/json' => ['schema' => ['type' => 'string']]]]],
        ], [OperationVariant::make('Buffered')->transport(Transport::Ordinary)], transport: Transport::StreamingResponse);
        [$ordinary, $buffered] = $compiler->compile($operation, $server);

        $this->assertSame(ResponseDecoder::Stream, $ordinary->responses->branches[0]->value->decoder);
        $this->assertSame(ResponseDecoder::Json, $buffered->responses->branches[0]->value->decoder);
        $this->assertSame(Transport::Ordinary, $buffered->transport);
    }

    public function testStreamingVariantDoesNotSilentlyEraseAnInheritedDecodedPath(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'responses' => ['200' => ['description' => 'Value', 'content' => ['application/json' => ['schema' => [
                'type' => 'object', 'properties' => ['data' => ['type' => 'string']],
            ]]]]],
        ], [OperationVariant::make('Watch')->streaming()], ResponseMapping::make()->path('data'));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('explicit stream() or jsonLines()');
        $compiler->compile($operation, $server);
    }

    public function testUnchangedVariantSharesCompiledBodiesAndResponses(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'string']]]],
        ], [OperationVariant::make('Alias')]);
        [$ordinary, $alias] = $compiler->compile($operation, $server);

        $this->assertSame($ordinary->body, $alias->body);
        $this->assertSame($ordinary->responses, $alias->responses);
    }

    public function testUnsupportedTransportFailsBeforeConsumingTheOperationBody(): void
    {
        [$compiler, $operation, $server] = $this->prepare(['parameters' => false], transport: Transport::UpgradedConnection);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('upgraded connection');
        $compiler->compile($operation, $server);
    }

    public function testVariantsRejectFixedValuesOutsideTheEffectiveWireKind(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'parameters' => [['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
        ], [OperationVariant::make('Watch')->fixedParameter('watch', 'yes')]);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Fixed value at');
        $this->expectExceptionMessage('/paths/~1value/post/parameters/0');
        $compiler->compile($operation, $server);
    }

    public function testExplicitPublicSecurityAndNestedServerApplyToEveryVariant(): void
    {
        [$compiler, $operation, $server] = $this->prepare([
            'security' => [],
            'servers' => [['url' => 'https://other.example.test/v2']],
        ], [OperationVariant::make('Alias')]);
        [$ordinary, $alias] = $compiler->compile($operation, $server, AuthRequirement::Required);

        $this->assertSame(AuthRequirement::Public, $ordinary->security->requirement);
        $this->assertSame('https://other.example.test/v2', (string) $ordinary->server->uri);
        $this->assertSame($ordinary->server, $alias->server);
        $this->assertSame($ordinary->security, $alias->security);
    }

    /**
     * Assemble real source-local compilers and shared policy selectors.
     *
     * @param list<OperationVariant> $variants
     */
    private function prepare(array $operation, array $variants = [], ?ResponseMapping $mapping = null, ?Transport $transport = null, ?Pagination $pagination = null, ?ParameterMapping $parameters = null): array
    {
        $definition = $this->tempDir . '/sdk.php';
        $operation = ['operationId' => 'getValue', ...$operation];
        $document = ['openapi' => '3.1.2', 'servers' => [['url' => 'https://api.example.test']], 'paths' => ['/value' => ['post' => $operation]]];
        [$references, $sources] = $this->loadReferences($document);
        $configuration = $sources->configuration;
        $package = $this->packageLayout();
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $typePolicies = new TypeSelector((new TypeMapping)->freeze($package, ['service' => $configuration]));
        $types = new TypeResolver;
        $compositions = new SchemaCompositionResolver($references, $schemas, $typePolicies, $types, new SchemaAncestry($references, $schemas));
        $media = new MediaNormalizer;
        $mediaSelector = new MediaSelector;
        $headers = new HeaderNormalizer($media);
        $raw = new RawBodyResolver($references);
        $forms = new FormCompiler(
            new FormSchemaCompiler($references, $schemas, new ObjectNormalizer, new EncodingNormalizer($references, $headers)),
            new FormContentTypeResolver($references, $schemas),
            $schemas,
            $compositions,
        );
        $responsePolicies = new ResponseSelector($definition, $mapping?->freeze($package), []);
        $parameterPolicies = new ParameterSelector($definition, $parameters === null ? [] : [['operation' => 'getValue', 'source' => null, 'value' => $parameters->freeze($definition)]]);
        $requestMedia = new RequestMediaSelector($definition, [], $mediaSelector);
        $variantPolicies = new VariantSelector($definition, array_map(static fn (OperationVariant $variant): array => [
            'operation' => 'getValue', 'source' => null, 'value' => $variant->freeze($package),
        ], $variants));
        $transports = new TransportSelector($definition, $transport === null ? [] : [['operation' => 'getValue', 'source' => null, 'value' => $transport]]);
        $authentication = new AuthenticationSelector((new Authentication)->freeze($definition, ['service' => $configuration]));
        $servers = new ServerNormalizer($references, (new ConnectorConfiguration)->allowBaseUrlOverride()->freeze($definition, 'Connector'), 'service');
        $values = new ResponseValueCompiler($raw, $schemas, $compositions, new SchemaPathCompiler($schemas, new ObjectNormalizer, new ArrayNormalizer), $types);
        $paginationPolicies = new PaginationSelector($definition, $pagination === null ? [] : [['operation' => 'getValue', 'source' => null, 'value' => $pagination->freeze($definition)]]);
        $compiler = new OperationCompiler(
            $references,
            new ParameterNormalizer($media),
            new ParameterCompiler($references, $compositions),
            $parameterPolicies,
            new RequestBodyNormalizer($media),
            new RequestBodyCompiler($references, $mediaSelector, $media, $raw, $compositions, $forms),
            new ResponseCompiler($references, new ResponseNormalizer($headers, $media), $responsePolicies, $mediaSelector, $media, $values),
            $servers,
            new SecurityNormalizer($references, new SecuritySchemeNormalizer),
            $requestMedia,
            $responsePolicies,
            $variantPolicies,
            $transports,
            $authentication,
            $paginationPolicies,
            new PaginationCompiler(new SchemaPathCompiler($schemas, new ObjectNormalizer, new ArrayNormalizer), $schemas, $compositions, new ArrayNormalizer),
        );

        return [$compiler, (new OperationDiscovery)->discover($references)[0], $servers->root(), [$requestMedia, $responsePolicies, $parameterPolicies, $variantPolicies, $transports, $authentication, $paginationPolicies]];
    }
}
