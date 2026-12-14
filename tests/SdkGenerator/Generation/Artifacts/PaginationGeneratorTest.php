<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Closure;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Client\Factory;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Http\Sender;
use Hypervel\Saloon\Pagination\Exceptions\PaginationException;
use Hypervel\Saloon\SaloonManager;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\RequestGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use RuntimeException;
use stdClass;

use function array_map;
use function array_values;
use function count;
use function dirname;
use function hash;
use function is_callable;
use function iterator_to_array;
use function json_encode;
use function parse_str;
use function rawurlencode;
use function str_contains;
use function strrpos;
use function substr;
use function usleep;

class PaginationGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPaginatorDeprecationMatchesItsOperation(bool $deprecated): void
    {
        [$request, $connector] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [],
            deprecated: $deprecated,
        );
        $documentation = (new ReflectionClass($request->paginate($connector)))->getDocComment();

        $this->assertIsString($documentation);
        $this->assertSame($deprecated, str_contains($documentation, '@deprecated'));
    }

    public function testPaginationUsesTheResponseBigIntegerPolicy(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [
                MockResponse::make('{"items":[278969561018901340486471282831158785578,42]}', headers: ['Content-Type' => 'application/json']),
                MockResponse::make('{"items":[]}', headers: ['Content-Type' => 'application/json']),
            ],
            itemSchema: ['type' => ['integer', 'string']],
            responseMapping: ResponseMapping::make()->path('items')->bigIntegersAsStrings(),
        );

        $items = ['278969561018901340486471282831158785578', 42];
        $this->assertSame($items, iterator_to_array($request->paginate($connector)->items()));
        $this->assertSame($items, $mock->recorded()->first()->dto());
    }

    public function testMapItemsRetainPageKeysAndStopOnAnEmptyObject(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            ['items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
            [
                MockResponse::make('{"items":{"436444618":7,"key/with~symbols":8}}', headers: ['Content-Type' => 'application/json']),
                MockResponse::make('{"items":{}}', headers: ['Content-Type' => 'application/json']),
            ],
        );
        $paginator = $request->paginate($connector);

        $this->assertSame([7, 8], iterator_to_array($paginator->items()));
        $this->assertSame(2, $paginator->totalResults());
        $this->assertSame([436444618 => 7, 'key/with~symbols' => 8], $mock->recorded()->first()->dto());
        $this->assertSame('base=yes&page=2', $mock->lastResponse()->toPsrRequest()->getUri()->getQuery());
        $mock->assertSentCount(2);
    }

    #[DataProvider('invalidMaps')]
    public function testMapFailuresRetainTheirWirePointers(mixed $items, string $message): void
    {
        [$request, $connector] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            ['items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
            [MockResponse::make(json_encode(['items' => $items], JSON_THROW_ON_ERROR), headers: ['Content-Type' => 'application/json'])],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        iterator_to_array($request->paginate($connector)->items());
    }

    /**
     * Check the map container and its literal-key value boundary.
     */
    public static function invalidMaps(): iterable
    {
        yield 'array instead of object' => [[], 'Expected object at [/items].'];
        yield 'invalid item' => [(object) ['key/with~symbols' => 'wrong'], 'Expected integer at [/items/key~1with~0symbols].'];
    }

    #[DataProvider('finalPageCursors')]
    public function testContinuationFlagStopsBeforeReadingTheFinalCursor(bool $header, array $last): void
    {
        $pagination = Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: $header ? null : 'next', hasMore: 'has_more')
            ->stopWhenMissing(false);

        if ($header) {
            $pagination->nextCursorHeader('X-Next');
        }

        [$request, $connector, $mock] = $this->generate(
            $pagination,
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ['next' => ['type' => 'string'], 'has_more' => ['type' => 'boolean']],
            [
                MockResponse::make(['items' => [1], 'has_more' => true, 'next' => 'two'], headers: ['Content-Type' => 'application/json', 'X-Next' => 'two']),
                MockResponse::make(['items' => [2], 'has_more' => false, ...$last], headers: ['Content-Type' => 'application/json']),
            ],
        );

        $this->assertSame([1, 2], iterator_to_array($request->paginate($connector)->items(), false));
        $mock->assertSentCount(2);
        $this->assertSame('base=yes&cursor=two', $mock->lastResponse()->toPsrRequest()->getUri()->getQuery());
    }

    /**
     * End from the flag regardless of a final-page cursor's presence or value.
     */
    public static function finalPageCursors(): iterable
    {
        yield 'last item id' => [false, ['next' => 'last']];
        yield 'absent cursor' => [false, []];
        yield 'irrelevant malformed cursor' => [false, ['next' => []]];
        yield 'header cursor' => [true, []];
    }

    #[DataProvider('invalidContinuationFlags')]
    public function testContinuationFlagAndRequiredCursorFailuresKeepTheirPointers(array $body, string $message): void
    {
        [$request, $connector] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next', hasMore: 'has_more')->stopWhenMissing(false),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ['next' => ['type' => 'string'], 'has_more' => ['type' => 'boolean']],
            [MockResponse::make(['items' => [1], ...$body], headers: ['Content-Type' => 'application/json'])],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        iterator_to_array($request->paginate($connector)->items(), false);
    }

    /**
     * Reject missing or non-boolean flags and retain strict cursor absence rules.
     */
    public static function invalidContinuationFlags(): iterable
    {
        yield 'missing flag' => [[], 'Missing pagination value at [/has_more].'];
        yield 'string flag' => [['has_more' => 'false'], 'Expected boolean at [/has_more].'];
        yield 'true with missing required cursor' => [['has_more' => true], 'Missing pagination value at [/next].'];
    }

    #[DataProvider('cursorValues')]
    public function testCursorPreservesJsonKindsAndConfiguredTermination(mixed $cursor): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next')->stopWhen('done'),
            [['name' => 'cursor', 'in' => 'query', 'content' => ['application/json' => ['schema' => ['type' => ['string', 'integer', 'number', 'boolean', 'null']]]]]],
            ['next' => ['type' => ['string', 'integer', 'number', 'boolean', 'null']]],
            [MockResponse::make(['items' => [1], 'next' => $cursor], headers: ['Content-Type' => 'application/json']), MockResponse::make(['items' => [2], 'next' => 'done'], headers: ['Content-Type' => 'application/json'])],
        );
        $paginator = $request->paginate($connector);
        $this->assertSame([1, 2], iterator_to_array($paginator->items(), false));
        $queries = $mock->recorded()->map(static fn (Response $response): string => $response->toPsrRequest()->getUri()->getQuery())->all();
        $this->assertSame(['base=yes', 'base=yes&cursor=' . rawurlencode(json_encode($cursor, JSON_THROW_ON_ERROR))], $queries);
        $this->assertSame('/items', $request->resolveEndpoint());
    }

    /**
     * Keep falsy and numeric values distinct from JSON strings and omission.
     */
    public static function cursorValues(): iterable
    {
        yield 'false' => [false];
        yield 'zero' => [0];
        yield 'fraction' => [1.5];
        yield 'null explicitly allowed' => [null];
        yield 'empty string explicitly allowed' => [''];
    }

    public function testMissingCursorStopsByDefaultWithoutRehydratingItems(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next'),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ['next' => ['type' => ['string', 'null']]],
            [MockResponse::make(['items' => [1]], headers: ['Content-Type' => 'application/json'])],
        );
        $paginator = $request->paginate($connector);
        $this->assertSame([1], iterator_to_array($paginator->items(), false));
        $this->assertSame(1, $paginator->totalResults());
        $mock->assertSentCount(1);
    }

    public function testMissingCursorCanBeRequired(): void
    {
        [$request, $connector] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next')->stopWhenMissing(false),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ['next' => ['type' => ['string', 'null']]],
            [MockResponse::make(['items' => [1]], headers: ['Content-Type' => 'application/json'])],
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing pagination value at [/next].');
        iterator_to_array($request->paginate($connector)->items(), false);
    }

    public function testPaginationDecodesEachResponseOnceAndRewinds(): void
    {
        [$request, $connector] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next', hasMore: 'has_more'),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            ['next' => ['type' => ['string', 'null']], 'has_more' => ['type' => 'boolean']],
            [
                MockResponse::make(['items' => [1], 'next' => 'two', 'has_more' => true], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [2], 'next' => null, 'has_more' => true], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [3], 'next' => 'four', 'has_more' => true], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [4], 'next' => null, 'has_more' => true], headers: ['Content-Type' => 'application/json']),
            ],
            static function (GeneratedType $artifact): void {
                if ($artifact->type()->getName() === 'Wire') {
                    $artifact->type()->addProperty('decodes', 0)->setPublic()->setStatic()->setType('int');
                    $method = $artifact->type()->getMethod('decode');
                    $method->setBody("++self::\$decodes;\n" . $method->getBody());
                }
            },
        );
        $wire = substr($request::class, 0, strrpos($request::class, '\\')) . '\Support\Wire';
        $paginator = $request->paginate($connector);

        $this->assertSame([1, 2], iterator_to_array($paginator->items(), false));
        $this->assertSame(2, $wire::$decodes);
        $this->assertSame([3, 4], iterator_to_array($paginator->items(), false));
        $this->assertSame(4, $wire::$decodes);
    }

    public function testCallerItemMutationCannotChangeTheProviderCursor(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: ['items', 0, 'cursor']),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            [],
            [
                MockResponse::make(['items' => [['cursor' => 'original']]], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [['cursor' => '']]], headers: ['Content-Type' => 'application/json']),
            ],
            itemSchema: ['type' => 'object', 'properties' => ['cursor' => ['type' => 'string']]],
            configure: static fn (SdkDefinition $definition) => $definition->types(static fn (TypeMapping $types) => $types->pointer(
                '/paths/~1items/get/responses/200/content/application~1json/schema/properties/items/items',
                'mixed',
            )),
        );

        foreach ($request->paginate($connector)->items() as $item) {
            $item->cursor = 'changed-by-caller';
        }

        $mock->assertSentCount(2);
        $this->assertSame('base=yes&cursor=original', $mock->lastResponse()->toPsrRequest()->getUri()->getQuery());
    }

    public function testHeaderCursorPreservesZeroAndStopsOnAMissingHeader(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::cursor(perPageParameter: null, items: 'items')->nextCursorHeader('X-Next'),
            [['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']]],
            [],
            [
                MockResponse::make(['items' => [1]], headers: ['Content-Type' => 'application/json', 'X-Next' => '0']),
                MockResponse::make(['items' => [2]], headers: ['Content-Type' => 'application/json']),
            ],
        );
        $this->assertSame([1, 2], iterator_to_array($request->paginate($connector)->items(), false));
        $this->assertSame('base=yes&cursor=0', $mock->lastResponse()->toPsrRequest()->getUri()->getQuery());
    }

    public function testPageCountsInHeadersSupportPoolingAndExplicitStartingPages(): void
    {
        [$request, $connector] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items', firstPage: 0)->totalPagesHeader('X-Pages'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [static function (PendingRequest $pending): MockResponse {
                parse_str($pending->uri()->getQuery(), $query);

                return MockResponse::make(['items' => [(int) $query['page']]], headers: ['Content-Type' => 'application/json', 'X-Pages' => '5']);
            }],
        );
        $responses = $request->paginate($connector)->startPage(2)->pool();
        $this->assertSame([[2], [3], [4]], array_values(array_map(static fn (Response $response): array => $response->dto(), $responses)));
    }

    public function testPooledBodyReadsKeepEachResponseSnapshot(): void
    {
        [$request, $connector] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items')->totalPagesHeader('X-Pages'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [static function (PendingRequest $pending): MockResponse {
                parse_str($pending->uri()->getQuery(), $query);

                return new class((int) $query['page']) extends MockResponse {
                    /**
                     * Retain a distinct page for each pooled response.
                     */
                    public function __construct(private int $page)
                    {
                        parent::__construct('', headers: ['Content-Type' => 'application/json', 'X-Pages' => '3']);
                    }

                    /**
                     * Yield during the first read of each real response body.
                     */
                    public function createPsrResponse(): ResponseInterface
                    {
                        $body = json_encode(['items' => [$this->page]], JSON_THROW_ON_ERROR);
                        $sent = false;
                        $stream = new PumpStream(static function () use ($body, &$sent): string|false {
                            if ($sent) {
                                return false;
                            }

                            usleep(1000);
                            $sent = true;

                            return $body;
                        });

                        return new PsrResponse(200, $this->headers(), $stream);
                    }
                };
            }],
        );
        $paginator = $request->paginate($connector);
        $responses = $paginator->pool();

        $this->assertSame([[1], [2], [3]], array_values(array_map(static fn (Response $response): array => $response->dto(), $responses)));
        $this->assertSame(3, $paginator->totalResults());
    }

    public function testPageWithoutCountsTerminatesOnAnEmptyPage(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items'),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [MockResponse::make(['items' => [1]], headers: ['Content-Type' => 'application/json']), MockResponse::make(['items' => []], headers: ['Content-Type' => 'application/json'])],
        );
        $this->assertSame([1], iterator_to_array($request->paginate($connector)->items(), false));
        $mock->assertSentCount(2);
    }

    #[DataProvider('countedProtocols')]
    public function testCountedPaginationStopsAtTheLastPage(Pagination $pagination, array $parameters, array $fields, array $bodies, array $queries): void
    {
        [$request, $connector, $mock] = $this->generate($pagination, $parameters, $fields, array_map(static fn (array $body): MockResponse => MockResponse::make($body, headers: ['Content-Type' => 'application/json']), $bodies));
        $this->assertSame([1, 2, 3], iterator_to_array($request->paginate($connector)->items(), false));
        $this->assertSame($queries, $mock->recorded()->map(static fn (Response $response): string => $response->toPsrRequest()->getUri()->getQuery())->all());
    }

    /**
     * Exercise zero-based pages and a short final offset page.
     */
    public static function countedProtocols(): iterable
    {
        $parameter = static fn (string $name): array => ['name' => $name, 'in' => 'query', 'schema' => ['type' => 'integer']];
        yield 'zero based page count' => [
            Pagination::page(perPageParameter: null, items: 'items', totalPages: 'pages', firstPage: 0),
            [$parameter('page')], ['pages' => ['type' => 'integer']],
            [['items' => [1, 2], 'pages' => 2], ['items' => [3], 'pages' => 2]],
            ['base=yes&page=0', 'base=yes&page=1'],
        ];
        yield 'offset count' => [
            Pagination::offset(items: 'items', totalResults: 'total')->perPageLimit(2),
            [$parameter('offset'), $parameter('limit')], ['total' => ['type' => 'integer']],
            [['items' => [1, 2], 'total' => 3], ['items' => [3], 'total' => 3]],
            ['base=yes&offset=0&limit=2', 'base=yes&offset=2&limit=2'],
        ];
    }

    #[DataProvider('emptyPageProtocols')]
    public function testConfiguredEmptyStatusesEndPaginationWithoutReadingControls(Pagination $pagination, array $parameters, bool $first, int $status): void
    {
        $responses = $first ? [] : [MockResponse::make([
            'items' => [1], 'next' => '?cursor=next', 'page' => 3, 'pages' => 2, 'total' => 2,
        ], headers: ['Content-Type' => 'application/json', 'Link' => '<?cursor=next>; rel=next'])];
        $responses[] = MockResponse::make($status === 204 ? '' : '{}', $status, ['Content-Type' => 'application/json', 'Link' => '<?cursor=ignored>; rel=next']);
        [$request, $connector, $mock] = $this->generate(
            $pagination->emptyOn($status),
            $parameters,
            ['next' => ['type' => 'string'], 'page' => ['type' => 'integer'], 'pages' => ['type' => 'integer'], 'total' => ['type' => 'integer']],
            $responses,
            additionalResponses: [
                (string) $status => $status === 204 ? ['description' => 'Empty'] : ['description' => 'Empty', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => false]]]],
            ],
            responseMapping: ResponseMapping::make()->type('mixed'),
        );
        $paginator = $request->paginate($connector);

        $this->assertSame($first ? [] : [1], iterator_to_array($paginator->items(), false));
        $this->assertSame($first ? 0 : 1, $paginator->totalResults());
        $mock->assertSentCount($first ? 1 : 2);

        if ($status === 204) {
            $this->assertNull($mock->lastResponse()->dto());
        } else {
            $this->assertEquals(new stdClass, $mock->lastResponse()->dto());
        }
    }

    /**
     * Exercise every protocol's item and termination readers at either empty-page position.
     */
    public static function emptyPageProtocols(): iterable
    {
        $parameter = static fn (string $name, string $type = 'integer'): array => ['name' => $name, 'in' => 'query', 'schema' => ['type' => $type]];

        foreach ([true, false] as $first) {
            $position = $first ? 'first' : 'later';
            yield "page {$position}" => [Pagination::page(perPageParameter: null, items: 'items', currentPage: 'page', totalPages: 'pages', firstPage: 3), [$parameter('page')], $first, 204];
            yield "offset {$position}" => [Pagination::offset(items: 'items', totalResults: 'total')->perPageLimit(1), [$parameter('offset'), $parameter('limit')], $first, 204];
            yield "cursor {$position}" => [Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next')->stopWhenMissing(false), [$parameter('cursor', 'string')], $first, 204];
            yield "body links {$position}" => [Pagination::links(items: 'items', nextLink: 'next', pageParameter: null, perPageParameter: null)->stopWhenMissing(false), [], $first, 204];
            yield "header links {$position}" => [Pagination::linkHeader(items: 'items', pageParameter: null, perPageParameter: null), [], $first, 204];
        }

        yield 'body-bearing empty success' => [Pagination::linkHeader(items: 'items', pageParameter: null, perPageParameter: null), [], false, 201];
    }

    public function testEmptyFirstPageDoesNotReadPoolCountsAtANondefaultStart(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(perPageParameter: null, items: 'items', totalPages: 'pages', firstPage: 3)->emptyOn(204),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            ['pages' => ['type' => 'integer']],
            [MockResponse::make('', 204)],
            additionalResponses: ['204' => ['description' => 'Empty']],
        );
        $paginator = $request->paginate($connector)->startPage(5);

        $this->assertCount(1, $paginator->pool());
        $this->assertSame(0, $paginator->totalResults());
        $this->assertSame('base=yes&page=5', $mock->lastResponse()->toPsrRequest()->getUri()->getQuery());
        $mock->assertSentCount(1);
    }

    #[DataProvider('linkProtocols')]
    public function testLinksFollowCanonicalPathsWithoutLosingRepeatedQueryNames(bool $header): void
    {
        $pagination = $header ? Pagination::linkHeader(items: 'items', pageParameter: null, perPageParameter: null)
            : Pagination::links(items: 'items', nextLink: 'next', pageParameter: null, perPageParameter: null);
        $next = 'https://api.test/canonical/items?token=a&token=b';
        [$request, $connector, $mock] = $this->generate(
            $pagination,
            [],
            $header ? [] : ['next' => ['type' => ['string', 'null']]],
            [
                MockResponse::make($header ? ['items' => [1]] : ['items' => [1], 'next' => $next], 200, ['Content-Type' => 'application/json'] + ($header ? ['Link' => '<' . $next . '>; rel="next"'] : [])),
                MockResponse::make($header ? ['items' => [2]] : ['items' => [2], 'next' => '?token=c'], 200, ['Content-Type' => 'application/json'] + ($header ? ['Link' => '<?token=c>; rel="next"'] : [])),
                MockResponse::make($header ? ['items' => [3]] : ['items' => [3], 'next' => null], headers: ['Content-Type' => 'application/json']),
            ],
        );
        $this->assertSame([1, 2, 3], iterator_to_array($request->paginate($connector)->items(), false));
        $this->assertSame([
            'https://api.test/items?base=yes',
            'https://api.test/canonical/items?token=a&token=b',
            'https://api.test/canonical/items?token=c',
        ], $mock->recorded()->map(static fn (Response $response): string => (string) $response->toPsrRequest()->getUri())->all());
    }

    /**
     * Cover both provider-owned URL extraction and the framework Link parser.
     */
    public static function linkProtocols(): iterable
    {
        yield 'body URLs' => [false];
        yield 'Link header' => [true];
    }

    public function testBodyRelationsFollowOnlyContinuationLinksAcrossEmptyPages(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::linkRelations(items: 'items', pageParameter: null, perPageParameter: null, nextRelation: 'Continue'),
            [],
            ['links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'rel' => ['type' => 'string'], 'href' => ['type' => 'string'],
            ]]]],
            [
                MockResponse::make(['items' => [1], 'links' => [
                    ['rel' => 'approve', 'href' => 'https://other.test/action'],
                    ['rel' => 'Continue', 'href' => '/canonical?token=a&token=b'],
                ]], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [], 'links' => [['rel' => 'Continue', 'href' => '?token=c']]], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [2]], headers: ['Content-Type' => 'application/json']),
            ],
        );

        $this->assertSame([1, 2], iterator_to_array($request->paginate($connector)->items(), false));
        $this->assertSame([
            'https://api.test/items?base=yes',
            'https://api.test/canonical?token=a&token=b',
            'https://api.test/canonical?token=c',
        ], $mock->recorded()->map(static fn (Response $response): string => (string) $response->toPsrRequest()->getUri())->all());
    }

    public function testNumberedRelationsPreserveFiltersAndPostBodiesWithoutFollowingTargets(): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(items: 'items', perPageParameter: null, links: 'links')->emptyItemsWhenMissing(),
            [
                ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
                ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
            ['links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['rel' => ['type' => 'string']]]]],
            [
                MockResponse::make(['links' => [['rel' => 'next']]], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [1], 'links' => [['rel' => 'next', 'href' => 'https://other.test/wrong?drop=filter']]], headers: ['Content-Type' => 'application/json']),
                MockResponse::make(['items' => [2], 'links' => [['rel' => 'self']]], headers: ['Content-Type' => 'application/json']),
            ],
            method: 'post',
        );
        $request = new ($request::class)(fields: 'amount');
        $request->asJson(['status' => 'PAID']);

        $this->assertSame([1, 2], iterator_to_array($request->paginate($connector)->items(), false));
        $this->assertSame([
            'https://api.test/items?base=yes&page=1&fields=amount',
            'https://api.test/items?base=yes&page=2&fields=amount',
            'https://api.test/items?base=yes&page=3&fields=amount',
        ], $mock->recorded()->map(static fn (Response $response): string => (string) $response->toPsrRequest()->getUri())->all());

        foreach ($mock->recorded() as $response) {
            $this->assertSame('POST', $response->toPsrRequest()->getMethod());
            $this->assertSame('{"status":"PAID"}', (string) $response->toPsrRequest()->getBody());
        }
    }

    #[DataProvider('missingItemPolicies')]
    public function testMissingItemPolicyDoesNotCoercePresentInvalidValues(bool $empty, array $body, ?string $error): void
    {
        [$request, $connector, $mock] = $this->generate(
            Pagination::page(items: 'items', perPageParameter: null)->emptyItemsWhenMissing($empty),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            [],
            [MockResponse::make(json_encode((object) $body, JSON_THROW_ON_ERROR), headers: ['Content-Type' => 'application/json'])],
        );

        if ($error !== null) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($error);
        }

        $this->assertSame([], iterator_to_array($request->paginate($connector)->items()));
        $mock->assertSentCount(1);
    }

    /**
     * Keep absence opt-in and null distinct from an omitted collection.
     */
    public static function missingItemPolicies(): iterable
    {
        yield 'omitted strict' => [false, [], 'Missing pagination value at [/items]'];
        yield 'omitted empty' => [true, [], null];
        yield 'null remains invalid' => [true, ['items' => null], 'Expected list at [/items]'];
    }

    public function testBodyLastRelationSupportsNumberedPagePooling(): void
    {
        [$request, $connector] = $this->generate(
            Pagination::linkRelations(items: 'items', perPageParameter: null),
            [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            ['links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'rel' => ['type' => 'string'], 'href' => ['type' => 'string'],
            ]]]],
            [static function (PendingRequest $pending): MockResponse {
                parse_str($pending->uri()->getQuery(), $query);

                return MockResponse::make(['items' => [(int) $query['page']], 'links' => [
                    ['rel' => 'last', 'href' => '?page=3'],
                    ...((int) $query['page'] < 3 ? [['rel' => 'next', 'href' => '?page=' . ((int) $query['page'] + 1)]] : []),
                ]], headers: ['Content-Type' => 'application/json']);
            }],
        );

        $responses = $request->paginate($connector)->pool();
        $this->assertSame([[1], [2], [3]], array_values(array_map(static fn (Response $response): array => $response->dto(), $responses)));
    }

    #[DataProvider('invalidRelationLinks')]
    public function testSelectedRelationFailuresRemainExplicit(mixed $links, string $message, string $exception = RuntimeException::class): void
    {
        [$request, $connector] = $this->generate(
            Pagination::linkRelations(items: 'items', pageParameter: null, perPageParameter: null),
            [],
            ['links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'rel' => ['type' => 'string'], 'href' => ['type' => 'string'],
            ]]]],
            [MockResponse::make(json_encode(['items' => [1], 'links' => $links], JSON_THROW_ON_ERROR), headers: ['Content-Type' => 'application/json'])],
        );

        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        iterator_to_array($request->paginate($connector)->items());
    }

    /**
     * Reject broken selected links before sending another request.
     */
    public static function invalidRelationLinks(): iterable
    {
        yield 'non-list collection' => [(object) ['next' => '?page=2'], 'Expected list at [/links]'];
        yield 'missing target' => [[['rel' => 'next']], 'Expected string at [/links/0/href]'];
        yield 'non-string target' => [[['rel' => 'last', 'href' => 2]], 'Expected string at [/links/0/href]'];
        yield 'conflicting targets' => [[['rel' => 'next', 'href' => '?page=2'], ['rel' => 'next', 'href' => '?page=3']], 'Conflicting pagination links'];
        yield 'cross origin' => [[['rel' => 'next', 'href' => 'https://other.test/page']], 'same scheme, host, and port', PaginationException::class];
    }

    /**
     * Build a generated request/paginator pair and exercise the real Saloon lifecycle.
     */
    private function generate(
        Pagination $pagination,
        array $parameters,
        array $fields,
        array $responses,
        ?Closure $customize = null,
        array $itemSchema = ['type' => 'integer'],
        ?Closure $configure = null,
        array $additionalResponses = [],
        ?ResponseMapping $responseMapping = null,
        string $method = 'get',
        bool $deprecated = false,
    ): array {
        $namespace = __NAMESPACE__ . '\Pagination' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.2', 'info' => ['title' => 'Pagination', 'version' => '1'],
            'paths' => ['/items' => [$method => ['operationId' => 'listItems', 'deprecated' => $deprecated, 'parameters' => $parameters, 'responses' => [
                '200' => ['description' => 'Items', 'content' => ['application/json' => ['schema' => [
                    'type' => 'object', 'properties' => $fields + ['items' => ['type' => 'array', 'items' => $itemSchema]],
                ]]]],
            ] + $additionalResponses]]],
        ]);
        $definition = SdkDefinition::make('api.json', $namespace)->pagination('listItems', $pagination)
            ->response('listItems', $responseMapping ?? ResponseMapping::make()->path('items'));
        $configure?->__invoke($definition);
        $definition = $definition->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $generator = new RequestGenerator($context);
        $class = $namespace . '\ListItems';
        $artifact = $generator->generate($model->sources['default']->operations[0], $class, 'ListItems.php');
        $source = $model->sources['default']->entry->node;
        $artifacts = [...$generator->paginators(), $artifact, ...(new WireGenerator)->generate($namespace, $source, ...$generator->helpers())];
        $parametersArtifact = (new ParameterGenerator)->generate($namespace, $source, ...$generator->parameterHelpers());

        if ($parametersArtifact !== null) {
            $artifacts[] = $parametersArtifact;
        }

        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $generated) {
            $file = $this->tempDir . '/' . $generated->path();
            $this->files->ensureDirectoryExists(dirname($file));
            $this->files->put($file, $renderer->render($generated, $customize === null ? [] : [$customize]));
            require $file;
        }

        $http = new Factory;
        $http->registerConnection('saloon');
        $config = Double::for(ConfigRepository::class)->strict();
        $config->allows('string')->with('saloon.connection.name')->returns('saloon');
        $manager = new SaloonManager(new Sender($http, $config), Double::for(CacheFactory::class)->strict(), Double::for(RateLimiter::class, override: true)->strict()->instance(), $config, new Dispatcher);
        $mock = new MockClient(count($responses) === 1 && is_callable($responses[0]) ? [$class => $responses[0]] : $responses);
        $connector = new class($manager, $mock) extends Connector {
            /**
             * Retain isolated test services.
             */
            public function __construct(private SaloonManager $manager, private MockClient $mock)
            {
            }

            /**
             * Return the fixture service URL.
             */
            public function resolveBaseUrl(): string
            {
                return 'https://api.test?base=yes';
            }

            /**
             * Send through the real lifecycle with fixture responses.
             */
            public function send(Request $request, ?MockClient $mockClient = null): Response
            {
                return $this->manager->send($this, $request, $mockClient ?? $this->mock);
            }
        };

        return [new $class, $connector, $mock];
    }
}
