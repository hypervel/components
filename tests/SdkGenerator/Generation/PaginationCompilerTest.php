<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\PaginationCompiler;
use Hypervel\SdkGenerator\Generation\ParameterCompiler;
use Hypervel\SdkGenerator\Generation\SchemaCompositionResolver;
use Hypervel\SdkGenerator\Generation\SchemaPathCompiler;
use Hypervel\SdkGenerator\Generation\TypeResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledPagination;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseValue;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityRequirements;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ParameterNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Support\Collection;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_keys;
use function array_map;

class PaginationCompilerTest extends TestCase
{
    public function testListResponseRetainsDefaultErrorWithoutRequiringItToProvideItems(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'string']]]],
            'default' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string']], 'additionalProperties' => false],
        ]);
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null, items: 'items')->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $this->assertCount(1, $pagination->responses);
        $this->assertCount(2, $operation->responses->branches);
        $this->assertSame(['items'], $pagination->responses[0]->items->segments);
        $this->assertSame($operation->parameters[0], $pagination->parameters['page']);
        $compiler->validate($operation, $pagination);
    }

    public function testDefaultListRetainsExcludedStatusPrecedence(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'string'],
            'default' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], selected: ['default']);
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $status = $pagination->responses[0]->response->status;
        $this->assertFalse($status->matches(200));
        $this->assertTrue($status->matches(201));
        $compiler->validate($operation, $pagination);
    }

    public function testEmptyStatusesRetainOrdinaryResponsesWithoutItemPaths(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'array', 'items' => ['type' => 'string']],
            '201' => ['type' => 'object', 'additionalProperties' => false],
            '204' => null,
        ]);
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->emptyOn(201, 204)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $this->assertCount(1, $pagination->responses);
        $this->assertCount(3, $operation->responses->branches);
        $this->assertSame('200', $pagination->responses[0]->response->status->value);
        $compiler->validate($operation, $pagination);
    }

    #[DataProvider('emptyStatusSelections')]
    public function testEmptyStatusesRespectResponseSelection(array $responses, ?array $selected, ?string $error): void
    {
        [$compiler, $operation] = $this->prepare($responses, selected: $selected);
        $result = $compiler->probe($operation, Pagination::page(perPageParameter: null)->emptyOn(204)->freeze('/sdk.php'));

        if ($error === null) {
            $this->assertInstanceOf(CompiledPagination::class, $result);
            $this->assertCount(1, $result->responses);
        } else {
            $this->assertIsString($result);
            $this->assertStringContainsString($error, $result);
        }
    }

    /**
     * Keep empty-page policies within selected declarations and retain an item type.
     */
    public static function emptyStatusSelections(): iterable
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];
        yield 'undeclared' => [['200' => $list], null, 'does not match a selected response'];
        yield 'excluded exact beats range' => [['204' => null, '2XX' => $list], ['2XX'], 'does not match a selected response'];
        yield 'excluded range beats default' => [['2XX' => $list, 'default' => $list], ['default'], 'does not match a selected response'];
        yield 'range' => [['2XX' => $list], null, null];
        yield 'default' => [['default' => $list], null, null];
        yield 'only empty' => [['204' => null], null, 'No selected success'];
    }

    public function testUnknownControlLeafIsMappedOnlyAfterSelection(): void
    {
        [$compiler, $operation, $policies] = $this->prepare([
            '200' => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'pages' => true,
            ]],
        ], (new TypeMapping)->pointer('/components/schemas/200/properties/pages', 'int'));
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null, items: 'items', totalPages: 'pages')->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        try {
            $policies->validate();
            $this->fail('Probing must not consume a control-leaf policy.');
        } catch (InvalidDefinitionException $exception) {
            $this->assertStringContainsString('/properties/pages', $exception->getMessage());
        }

        $compiler->validate($operation, $pagination);
        $policies->validate();
    }

    public function testSelectedControlTypeContradictionFailsInsteadOfSkipping(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'pages' => ['type' => 'integer'],
            ]],
        ], (new TypeMapping)->pointer('/components/schemas/200/properties/pages', 'string'));
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null, items: 'items', totalPages: 'pages')->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Pagination [totalPages]');
        $compiler->validate($operation, $pagination);
    }

    public function testPlainHeaderControlsNeedNoInventedBodySchema(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['type' => 'array', 'items' => ['type' => 'string']]]);
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->totalPagesHeader('X-Total-Pages')->freeze('/sdk.php'));

        $this->assertSame('X-Total-Pages', $pagination->responses[0]->fields['totalPages']);
        $compiler->validate($operation, $pagination);
    }

    #[DataProvider('linkCollections')]
    public function testLinkRelationsRequireDeclaredRecordShapes(array $links, ?string $error): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['type' => 'object', 'properties' => [
            'items' => ['type' => 'array', 'items' => ['type' => 'string']],
            'links' => $links,
        ]]]);
        $result = $compiler->probe($operation, Pagination::linkRelations(items: 'items', perPageParameter: null)->freeze('/sdk.php'));

        if ($error === null) {
            $this->assertInstanceOf(CompiledPagination::class, $result);
            $compiler->validate($operation, $result);
        } else {
            $this->assertIsString($result);
            $this->assertStringContainsString($error, $result);
        }
    }

    /**
     * Check list members and tuple tails rather than only the first link.
     */
    public static function linkCollections(): iterable
    {
        $record = ['type' => 'object', 'properties' => ['rel' => ['type' => 'string'], 'href' => ['type' => 'string']]];
        yield 'records' => [['type' => 'array', 'items' => $record], null];
        yield 'tuple records' => [['type' => 'array', 'prefixItems' => [$record], 'items' => $record], null];
        yield 'map' => [['type' => 'object', 'additionalProperties' => $record], 'non-nullable list'];
        yield 'undeclared items' => [['type' => 'array'], 'Each link must declare'];
        yield 'scalar tail' => [['type' => 'array', 'prefixItems' => [$record], 'items' => ['type' => 'string']], 'Each link must declare'];
        yield 'numeric target' => [['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'rel' => ['type' => 'string'], 'href' => ['type' => 'integer'],
        ]]], 'link [href]'];
        yield 'missing target' => [['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'rel' => ['type' => 'string'],
        ]]], 'no declared value schema'];
    }

    public function testContinuationFlagRequiresABooleanSourceKind(): void
    {
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'next' => ['type' => 'string'],
                'has_more' => ['type' => 'string'],
            ]],
        ], querySchema: ['type' => 'string']);
        $pagination = $compiler->probe($operation, Pagination::cursor(
            cursorParameter: 'page',
            perPageParameter: null,
            items: 'items',
            nextCursor: 'next',
            hasMore: 'has_more',
        )->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Pagination [hasMore]');
        $this->expectExceptionMessage('requires [boolean]');
        $compiler->validate($operation, $pagination);
    }

    #[DataProvider('collectionSchemas')]
    public function testWholeCollectionExternalAdapterFailsOnlyAfterProtocolSelection(array $schema): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$compiler, $operation] = $this->prepare([
            '200' => $schema,
        ], (new TypeMapping)->pointer('/components/schemas/200', $mapping));
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Map individual items instead of the whole collection');
        $compiler->validate($operation, $pagination);
    }

    /**
     * Keep list and keyed-map containers under the same adapter restriction.
     */
    public static function collectionSchemas(): iterable
    {
        yield 'list' => [['type' => 'array', 'items' => ['type' => 'string']]];
        yield 'map' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']]];
    }

    public function testMapProbeDoesNotConsumeItsContainerMapping(): void
    {
        [$compiler, $operation, $policies] = $this->prepare([
            '200' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ], (new TypeMapping)->pointer('/components/schemas/200', 'array'));
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);

        try {
            $policies->validate();
            $this->fail('Probing must not consume the map policy.');
        } catch (InvalidDefinitionException $exception) {
            $this->assertStringContainsString('/components/schemas/200', $exception->getMessage());
        }

        $compiler->validate($operation, $pagination);
        $policies->validate();
    }

    public function testItemAdaptersDoNotChangeTheListContract(): void
    {
        $mapping = ExternalType::make(Collection::class)->providedBy('hypervel/collections')
            ->hydrateUsing(Collection::class, 'make')->serializeUsing('all');
        [$compiler, $operation] = $this->prepare([
            '200' => ['type' => 'array', 'items' => ['type' => 'object']],
        ], (new TypeMapping)->pointer('/components/schemas/200/items', $mapping));
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $compiler->validate($operation, $pagination);
    }

    public function testNullableQueryRoleStillAcceptsConcretePageValues(): void
    {
        [$compiler, $operation] = $this->prepare(
            ['200' => ['type' => 'array', 'items' => ['type' => 'string']]],
            querySchema: ['type' => ['integer', 'null']],
        );
        $pagination = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertInstanceOf(CompiledPagination::class, $pagination);
        $compiler->validate($operation, $pagination);
    }

    public function testContainerQueryParameterMakesAProtocolInapplicable(): void
    {
        [$compiler, $operation] = $this->prepare(
            ['200' => ['type' => 'array', 'items' => ['type' => 'string']]],
            querySchema: ['type' => 'array', 'items' => ['type' => 'integer']],
        );
        $result = $compiler->probe($operation, Pagination::page(perPageParameter: null)->freeze('/sdk.php'));

        $this->assertSame('Query parameter [page] for [page] requires a scalar value, not a container.', $result);
    }

    public function testFalsyCursorValuesAndExplicitFalseLinkTerminationKeepTheirWireKinds(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['type' => 'object', 'properties' => [
            'items' => ['type' => 'array', 'items' => ['type' => 'string']],
            'cursor' => ['type' => ['boolean', 'integer', 'string', 'null']],
            'next' => ['type' => ['boolean', 'string']],
        ]]]);
        $cursor = $compiler->probe($operation, Pagination::cursor(cursorParameter: 'page', perPageParameter: null, items: 'items', nextCursor: 'cursor')->freeze('/sdk.php'));
        $links = $compiler->probe($operation, Pagination::links(items: 'items', nextLink: 'next', pageParameter: null, perPageParameter: null)->stopWhen(false)->freeze('/sdk.php'));

        $this->assertSame([null, ''], $cursor->configuration->terminalValues);
        $this->assertSame([false], $links->configuration->terminalValues);
        $compiler->validate($operation, $cursor);
        $compiler->validate($operation, $links);
    }

    #[DataProvider('inapplicableResponses')]
    public function testSourceIncompatibilitiesReturnReasons(array $responses, array $items, string $reason): void
    {
        [$compiler, $operation] = $this->prepare($responses);
        $result = $compiler->probe($operation, Pagination::page(perPageParameter: null, items: $items)->freeze('/sdk.php'));

        $this->assertIsString($result);
        $this->assertStringContainsString($reason, $result);
    }

    /**
     * Cover protocol mismatches without malformed source documents.
     */
    public static function inapplicableResponses(): iterable
    {
        yield 'scalar success' => [['200' => ['type' => 'string']], [], 'source list'];
        yield 'nullable items' => [['200' => ['type' => ['array', 'null']]], [], 'source list'];
        yield 'untyped items' => [['200' => true], [], 'source list'];
        yield 'nullable map' => [['200' => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string']]], [], 'source list'];
        yield 'fixed fields' => [['200' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]], [], 'pure map'];
        yield 'closed object' => [['200' => ['type' => 'object', 'additionalProperties' => false]], [], 'pure map'];
        yield 'map alternatives' => [['200' => ['type' => 'object', 'oneOf' => [
            ['additionalProperties' => ['type' => 'string']], ['additionalProperties' => ['type' => 'integer']],
        ]]], [], 'pure map'];
        yield 'no content' => [['204' => null], [], 'no-content'];
        yield 'missing property' => [['200' => ['type' => 'object', 'additionalProperties' => false]], ['items'], 'forbidden'];
        yield 'default error only' => [['default' => ['type' => 'string']], [], 'No selected success'];
        yield 'error only' => [['400' => ['type' => 'array']], [], 'No selected success'];
    }

    public function testBrokenReferencesAreNotTreatedAsInapplicablePaths(): void
    {
        [$compiler, $operation] = $this->prepare(['200' => ['$ref' => '#/components/schemas/Missing']]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('does not identify an existing value');
        $compiler->probe($operation, Pagination::page(perPageParameter: null, items: 'items')->freeze('/sdk.php'));
    }

    /**
     * Assemble real schema resolution around already selected response branches.
     */
    private function prepare(array $responses, ?TypeMapping $mapping = null, ?array $selected = null, array $querySchema = ['type' => 'integer']): array
    {
        $document = [
            'openapi' => '3.1.2',
            'paths' => ['/items' => ['get' => [
                'operationId' => 'listItems',
                'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => $querySchema]],
                'responses' => ['200' => ['description' => 'Items']],
            ]]],
            'components' => ['schemas' => (object) array_filter($responses, static fn (mixed $schema): bool => $schema !== null)],
        ];
        [$references, $sources] = $this->loadReferences($document);
        $schemas = new SchemaResolver($references, new SchemaNormalizer);
        $policies = new TypeSelector(($mapping ?? new TypeMapping)->freeze($this->packageLayout(requirements: ['hypervel/collections' => '*']), ['service' => $sources->configuration]));
        $compositions = new SchemaCompositionResolver($references, $schemas, $policies, new TypeResolver, new SchemaAncestry($references, $schemas));
        $operation = (new OperationDiscovery)->discover($references)[0];
        $parameterCompiler = new ParameterCompiler($references, $compositions);
        $parameters = array_map($parameterCompiler->compile(...), (new ParameterNormalizer(new MediaNormalizer))->forOperation($operation, $references));
        $branches = [];
        $declarations = array_keys($responses);

        foreach ($selected ?? $declarations as $status) {
            $schema = $responses[$status] === null ? null : $references->entry()->get('components')->get('schemas')->get((string) $status);
            $media = $schema === null ? null : new MediaContent(MediaType::parse('application/json'), $schema, null, $schema);
            $branches[] = new CompiledResponse(
                ResponseStatus::from((string) $status, $declarations),
                null,
                $media === null ? [] : [new MediaSelection($media, $media->type, [])],
                new ResponseValue($media === null ? ResponseDecoder::None : ResponseDecoder::Json),
            );
        }

        return [
            new PaginationCompiler(new SchemaPathCompiler($schemas, new ObjectNormalizer, new ArrayNormalizer), $schemas, $compositions, new ArrayNormalizer),
            new CompiledOperation($operation, null, $parameters, [], null, new ResponseSet($declarations, $branches), null, new SecurityRequirements([], AuthRequirement::Public, $operation->rawSource), null, Transport::Ordinary),
            $policies,
        ];
    }
}
