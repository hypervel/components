<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Pagination;

use Closure;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\Response as HttpResponse;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Exceptions\PoolException;
use Hypervel\Saloon\Http\Auth\QueryAuthenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Http\Sender;
use Hypervel\Saloon\Pagination\Contracts\MapPaginatedResponseItems;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Pagination\CursorPaginator;
use Hypervel\Saloon\Pagination\Exceptions\PaginationException;
use Hypervel\Saloon\Pagination\LinkHeaderPaginator;
use Hypervel\Saloon\Pagination\LinkPaginator;
use Hypervel\Saloon\Pagination\OffsetPaginator;
use Hypervel\Saloon\Pagination\PagedPaginator;
use Hypervel\Saloon\SaloonManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Throwable;
use WeakReference;

use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function ceil;
use function count;
use function hash;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function ksort;
use function max;
use function sort;
use function str_contains;
use function usleep;
use function usort;

class PaginatorTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('currentPageLoads')]
    public function testCurrentLoadsEachPageOnceAndRetriesFailedMapping(string $class, array $queries, int $mappingFailures): void
    {
        $mappingCalls = 0;
        $failure = new RuntimeException('Cannot map the first page.');
        $request = new class(static function (Response $response) use (&$mappingCalls, $mappingFailures, $failure): array {
            if (++$mappingCalls <= $mappingFailures) {
                throw $failure;
            }

            return $response->json('data');
        }) extends PagedRequestStub implements MapPaginatedResponseItems {
            /**
             * Share mapping observations across request clones.
             */
            public function __construct(public Closure $mapper)
            {
            }

            /**
             * Map the page through the test callback.
             */
            public function mapPaginatedResponseItems(Response $response): array
            {
                return ($this->mapper)($response);
            }
        };
        $requestedQueries = [];
        $manager = $this->manager();
        $manager->fake([$request::class => static function (PendingRequest $pendingRequest) use (&$requestedQueries, $queries): MockResponse {
            $query = $pendingRequest->uri()->getQuery();
            $requestedQueries[] = $query;
            $page = $query === $queries[0] ? 1 : 2;

            return MockResponse::make([
                'data' => [$page], 'page' => $page, 'pages' => 2, 'next' => $page === 1 ? '2' : null,
                'links' => $page === 1 ? ['next' => '?page=2'] : [],
            ], headers: $page === 1 ? ['Link' => '<?page=2>; rel=next'] : []);
        }]);
        $paginator = new $class(new PaginationConnectorStub($manager), $request);

        for ($attempt = 0; $attempt < $mappingFailures; ++$attempt) {
            $caught = null;
            try {
                $paginator->current();
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }
            $this->assertSame($failure, $caught);
            $this->assertSame(0, $paginator->totalResults());
        }

        $first = $paginator->current();
        $this->assertSame($first, $paginator->current());
        $this->assertSame(0, $paginator->key());
        $this->assertSame(1, $paginator->totalResults());
        $this->assertSame($mappingFailures + 1, $mappingCalls);
        $this->assertSame(array_fill(0, $mappingFailures + 1, $queries[0]), $requestedQueries);

        $paginator->next();
        $second = $paginator->current();
        $this->assertSame($second, $paginator->current());
        $this->assertSame([2], $second->json('data'));
        $this->assertSame(1, $paginator->key());
        $this->assertSame(2, $paginator->totalResults());
        $this->assertSame([1, 2], iterator_to_array($paginator->items(), false));
        $this->assertSame(2, $paginator->totalResults());
        $this->assertSame($mappingFailures + 4, $mappingCalls);
        $this->assertSame([...array_fill(0, $mappingFailures, $queries[0]), ...$queries, ...$queries], $requestedQueries);
    }

    /**
     * Provide paginator strategies with successful and failed first-page mapping.
     */
    public static function currentPageLoads(): iterable
    {
        foreach ([
            'paged' => [PagedPaginatorStub::class, ['page=1', 'page=2']],
            'cursor' => [CursorPaginatorStub::class, ['', 'cursor=2']],
            'link' => [LinkPaginatorStub::class, ['page=1', 'page=2']],
            'body link' => [BodyLinkPaginatorStub::class, ['page=1', 'page=2']],
        ] as $name => [$class, $queries]) {
            yield $name => [$class, $queries, 0];
            yield $name . ' mapping retry' => [$class, $queries, 4];
        }
    }

    public function testPagedPaginatorIteratesItemsAndResetsEveryStateOnRewind(): void
    {
        $manager = $this->manager();
        $manager->fake([
            PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
                $page = (int) $pendingRequest->request()->queryParameters()['page'];

                return MockResponse::make([
                    'data' => [($page * 2) - 1, $page * 2],
                    'page' => $page,
                    'pages' => 3,
                ]);
            },
        ]);
        $request = (new PagedRequestStub)->withHeader('X-Paginated', 'yes');
        $paginator = new PagedPaginatorStub(new PaginationConnectorStub($manager), $request);

        $this->assertSame([1, 2, 3, 4, 5, 6], iterator_to_array($paginator->items(), false));
        $this->assertSame(6, $paginator->totalResults());
        $this->assertSame([1, 2, 3, 4, 5, 6], $paginator->collect()->all());
        $this->assertSame(6, $paginator->totalResults());
        $this->assertSame(['X-Paginated' => 'yes'], $paginator->request()->headers());
        $this->assertSame([], $request->queryParameters());
    }

    public function testStartPageMaximumPagesAndCountUsePageSemantics(): void
    {
        $manager = $this->manager();
        $manager->fake([
            PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
                $page = (int) $pendingRequest->request()->queryParameters()['page'];

                return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 5]);
            },
        ]);
        $paginator = (new PagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))
            ->startPage(3)
            ->maxPages(2);

        $responses = iterator_to_array($paginator);

        $this->assertSame([0, 1], array_keys($responses));
        $this->assertSame([3, 4], array_map(
            static fn (Response $response): int => (int) $response->json('page'),
            array_values($responses),
        ));
        $this->assertSame(2, count($paginator));
    }

    #[DataProvider('startPageProvider')]
    public function testIteratorAndPoolPositionsAreIndependentOfTheRemoteStartPage(int $startPage): void
    {
        $requestedPages = [];
        $manager = $this->manager();
        $manager->fake([
            PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$requestedPages): MockResponse {
                $page = (int) $pendingRequest->request()->queryParameters()['page'];
                $requestedPages[] = $page;

                return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 10]);
            },
        ]);
        $paginator = (new PagedPaginatorStub(
            new PaginationConnectorStub($manager),
            new PagedRequestStub,
        ))->startPage($startPage)->maxPages(2);

        $responses = iterator_to_array($paginator);
        $pooledResponses = $paginator->pool();
        $repeatedResponses = iterator_to_array($paginator);

        $expectedPages = [$startPage, $startPage + 1];
        $this->assertSame([0, 1], array_keys($responses));
        $this->assertSame($expectedPages, array_map(
            static fn (Response $response): int => (int) $response->json('page'),
            array_values($responses),
        ));
        $this->assertSame([0, 1], array_keys($pooledResponses));
        $this->assertSame($expectedPages, array_map(
            static fn (Response $response): int => (int) $response->json('page'),
            array_values($pooledResponses),
        ));
        $this->assertSame([0, 1], array_keys($repeatedResponses));
        $this->assertSame([...$expectedPages, ...$expectedPages, ...$expectedPages], $requestedPages);
    }

    /**
     * Provide remote start pages.
     */
    public static function startPageProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'one' => [1];
        yield 'five' => [5];
    }

    #[DataProvider('pageLimitProvider')]
    public function testPageLimitsApplyEquallyToIterationAndPooling(int $maxPages, array $expectedPages): void
    {
        $requestCount = 0;
        $manager = $this->manager();
        $manager->fake([
            PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$requestCount): MockResponse {
                ++$requestCount;
                $page = (int) $pendingRequest->request()->queryParameters()['page'];

                return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 5]);
            },
        ]);
        $paginator = (new PagedPaginatorStub(
            new PaginationConnectorStub($manager),
            new PagedRequestStub,
        ))->startPage(0)->maxPages($maxPages);

        $responses = iterator_to_array($paginator);
        $pooledResponses = $paginator->pool();

        $this->assertSame(array_keys($expectedPages), array_keys($responses));
        $this->assertSame($expectedPages, array_map(
            static fn (Response $response): int => (int) $response->json('page'),
            array_values($responses),
        ));
        $this->assertSame(array_keys($expectedPages), array_keys($pooledResponses));
        $this->assertSame($expectedPages, array_map(
            static fn (Response $response): int => (int) $response->json('page'),
            array_values($pooledResponses),
        ));
        $this->assertSame(count($expectedPages) * 2, $requestCount);
    }

    /**
     * Provide page limits and their expected remote pages.
     */
    public static function pageLimitProvider(): iterable
    {
        yield 'negative' => [-1, []];
        yield 'zero' => [0, []];
        yield 'one' => [1, [0]];
        yield 'multiple' => [3, [0, 1, 2]];
    }

    public function testOffsetAndCursorPaginatorsUseTheirExpectedParameters(): void
    {
        $offsets = [];
        $cursors = [];
        $manager = $this->manager();
        $manager->fake([
            OffsetRequestStub::class => static function (PendingRequest $pendingRequest) use (&$offsets): MockResponse {
                $query = $pendingRequest->request()->queryParameters();
                $offsets[] = $query;

                return MockResponse::make([
                    'data' => [(int) $query['offset'] + 1, (int) $query['offset'] + 2],
                    'offset' => $query['offset'],
                    'total' => 4,
                ]);
            },
            CursorRequestStub::class => static function (PendingRequest $pendingRequest) use (&$cursors): MockResponse {
                $cursor = $pendingRequest->request()->queryParameters()['cursor'] ?? null;
                $cursors[] = $cursor;

                return MockResponse::make($cursor === null
                    ? ['data' => [1, 2], 'next' => 'cursor-2']
                    : ['data' => [3, 4], 'next' => null]);
            },
        ]);
        $connector = new PaginationConnectorStub($manager);
        $offset = (new OffsetPaginatorStub($connector, new OffsetRequestStub))->perPageLimit(2);
        $cursor = (new CursorPaginatorStub($connector, new CursorRequestStub))->perPageLimit(2);

        $this->assertSame([1, 2, 3, 4], iterator_to_array($offset->items(), false));
        $this->assertSame([['limit' => 2, 'offset' => 0], ['limit' => 2, 'offset' => 2]], $offsets);
        $this->assertSame([1, 2, 3, 4], iterator_to_array($cursor->items(), false));
        $this->assertSame([null, 'cursor-2'], $cursors);
    }

    #[DataProvider('scalarCursorProvider')]
    public function testCursorValuesRetainTheirKindsUntilQueryEncoding(int|bool $next, string $encoded): void
    {
        $manager = $this->manager();
        $cursors = [];
        $queries = [];
        $manager->fake([
            CursorRequestStub::class => static function (PendingRequest $pendingRequest) use (&$cursors, &$queries, $next): MockResponse {
                $cursors[] = $pendingRequest->queryParameters()['cursor'] ?? null;
                $queries[] = $pendingRequest->uri()->getQuery();

                return MockResponse::make(count($cursors) === 1
                    ? ['data' => [1], 'next' => $next]
                    : ['data' => [2], 'next' => null]);
            },
        ]);
        $paginator = new class(new PaginationConnectorStub($manager), new CursorRequestStub) extends CursorPaginator {
            /**
             * Retain the provider's scalar cursor.
             */
            protected function getNextCursor(Response $response): bool|float|int|string|null
            {
                return $response->json('next');
            }

            /**
             * Stop at the provider's null marker.
             */
            protected function isLastPage(Response $response): bool
            {
                return $response->json('next') === null;
            }

            /**
             * Return this page's items.
             */
            protected function getPageItems(Response $response, Request $request): array
            {
                return $response->json('data');
            }
        };

        $this->assertSame([1, 2], iterator_to_array($paginator->items(), false));
        $this->assertSame([null, $next], $cursors);
        $this->assertSame(['', 'cursor=' . $encoded], $queries);
    }

    /**
     * Cover integer cursors and boolean values through the ordinary query encoder.
     */
    public static function scalarCursorProvider(): iterable
    {
        yield 'integer zero' => [0, '0'];
        yield 'boolean false' => [false, '0'];
    }

    #[DataProvider('responseChanges')]
    public function testItemsAreMappedOnceAfterTheCompleteResponsePipeline(bool $replace): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make([
            'data' => ['original'], 'page' => 1, 'pages' => 1,
        ])]);
        $manager->middleware()->onResponse(static function (Response $response) use ($replace): Response {
            if ($replace) {
                $response = Response::fromResponse($response, $response->pendingRequest(), $response->toPsrRequest());
            }

            return $response->decodeUsing(static fn (): array => [
                'data' => ['first', 'second'], 'page' => 1, 'pages' => 1,
            ]);
        });
        $paginator = new MappingPagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame(['first', 'second'], $paginator->collect()->all());
        $this->assertSame([1], $paginator->mappedPages);
        $this->assertSame(2, $paginator->totalResults());
    }

    /**
     * Provide supported response middleware changes.
     */
    public static function responseChanges(): array
    {
        return ['in place' => [false], 'replacement' => [true]];
    }

    public function testMappedItemsAreReleasedOnAdvanceAndRewind(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make([
            'data' => [1], 'page' => 1, 'pages' => 1,
        ])]);
        $paginator = new MappingPagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $references = [];
        $paginator->mapItems = static function () use (&$references): array {
            $item = (object) ['id' => 1];
            $references[] = WeakReference::create($item);

            return [$item];
        };

        $paginator->current();
        $this->assertNotNull($references[0]->get());
        $paginator->next();
        $this->assertNull($references[0]->get());
        $paginator->current();
        $this->assertNotNull($references[1]->get());
        $paginator->rewind();
        $this->assertNull($references[1]->get());
        $this->assertSame(0, $paginator->totalResults());
    }

    public function testADroppedPaginatorIsFreedWhileItsResponseIsKept(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make([
            'data' => [1], 'page' => 1, 'pages' => 2,
        ])]);
        $paginator = new PagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $reference = WeakReference::create($paginator);

        $response = $paginator->current();
        unset($paginator);

        $this->assertNull($reference->get());
        $this->assertSame([1], $response->json('data'));
    }

    public function testPooledMappingReleasesItemsBeforePageCountsAndCallbacks(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
            $page = $pendingRequest->queryParameters()['page'];

            return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 3]);
        }]);
        $paginator = new MappingPagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $references = [];
        $paginator->mapItems = static function (Response $response) use (&$references): array {
            usleep(1000);
            $item = (object) ['id' => $response->json('page')];
            $references[] = WeakReference::create($item);

            return [$item];
        };
        $paginator->resolvePages = function () use (&$references): int {
            $this->assertNull($references[0]->get());

            return 3;
        };
        $handled = [];

        $paginator->pool(responseHandler: function (Response $response, int $key) use (&$references, &$handled): void {
            foreach ($references as $reference) {
                $this->assertNull($reference->get());
            }
            $handled[] = $key;
        });

        sort($handled);
        $this->assertSame([0, 1, 2], $handled);
        sort($paginator->mappedPages);
        $this->assertSame([1, 2, 3], $paginator->mappedPages);
        $this->assertSame(3, $paginator->totalResults());
    }

    public function testFirstPageMappingFailureStopsBeforeSchedulingThePool(): void
    {
        $manager = $this->manager();
        $requested = 0;
        $manager->fake([PagedRequestStub::class => static function () use (&$requested): MockResponse {
            ++$requested;

            return MockResponse::make(['data' => [1], 'page' => 1, 'pages' => 3]);
        }]);
        $paginator = new MappingPagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $failure = new RuntimeException('Cannot map the first page.');
        $paginator->mapItems = static fn (): never => throw $failure;
        $handled = [];
        $caught = null;

        try {
            $paginator->pool(responseHandler: static function (Response $response, int $key) use (&$handled): void {
                $handled[] = $key;
            });
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertSame(1, $requested);
        $this->assertSame([], $handled);
        $this->assertSame(0, $paginator->totalResults());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFirstPageHandlerCancellationStopsBeforeSchedulingRemainingPages(bool $cleanupThrows): void
    {
        $manager = $this->manager();
        $requested = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$requested): MockResponse {
            $page = $pendingRequest->queryParameters()['page'];
            $requested[] = $page;

            return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 3]);
        }]);
        $paginator = new PagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $started = new Channel(1);
        $blocker = new Channel(1);
        $nativeCancellation = null;
        $cleanupException = new RuntimeException('Response handler cleanup failed.');
        $outcome = null;
        $runner = EngineCoroutine::create(static function () use ($paginator, $started, $blocker, $cleanupThrows, $cleanupException, &$nativeCancellation, &$outcome): void {
            try {
                $paginator->pool(responseHandler: static function () use ($started, $blocker, $cleanupThrows, $cleanupException, &$nativeCancellation): void {
                    $started->push(true);

                    try {
                        $blocker->pop(5);
                    } catch (CanceledException $exception) {
                        $nativeCancellation = $exception;
                        throw $exception;
                    } finally {
                        if ($cleanupThrows) {
                            throw $cleanupException;
                        }
                    }
                });
            } catch (Throwable $exception) {
                $outcome = $exception;
            }
        });

        try {
            $this->assertTrue($started->pop(5));
            $this->assertTrue(EngineCoroutine::cancelById($runner->getId(), throwException: true));
            EngineCoroutine::join([$runner->getId()], 5);
            $this->assertFalse(EngineCoroutine::exists($runner->getId()));
            $this->assertInstanceOf(CanceledException::class, $nativeCancellation);
            $this->assertSame($cleanupThrows ? $cleanupException : $nativeCancellation, $outcome);
            $this->assertSame([1], $requested);
        } finally {
            if (EngineCoroutine::exists($runner->getId())) {
                EngineCoroutine::cancelById($runner->getId(), throwException: true);
                EngineCoroutine::join([$runner->getId()], 5);
            }

            $started->close();
            $blocker->close();
        }
    }

    #[DataProvider('poolCallbackFailures')]
    public function testPoolCountsMappedPagesEvenWhenCallerHandlersFail(bool $mapperFails, int $failedKey): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
            $page = $pendingRequest->queryParameters()['page'];

            return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 3]);
        }]);
        $paginator = new MappingPagedPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);
        $failure = new RuntimeException('Page callback failed.');
        $paginator->mapItems = static function (Response $response) use ($mapperFails, $failedKey, $failure): array {
            if ($mapperFails && $response->json('page') === $failedKey + 1) {
                throw $failure;
            }

            return $response->json('data');
        };
        $handled = [];
        $caught = null;

        try {
            $paginator->pool(responseHandler: static function (Response $response, int $key) use (&$handled, $mapperFails, $failedKey, $failure): void {
                $handled[] = $key;
                if (! $mapperFails && $key === $failedKey) {
                    throw $failure;
                }
            });
        } catch (PoolException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PoolException::class, $caught);
        $this->assertSame([$failedKey => $failure], $caught->callbackFailures());
        $this->assertSame([], $caught->failures());
        $this->assertCount(3, $caught->responses());
        $this->assertSame($mapperFails ? 2 : 3, $paginator->totalResults());
        sort($handled);
        $this->assertSame($mapperFails ? [0, 2] : [0, 1, 2], $handled);
        sort($paginator->mappedPages);
        $this->assertSame([1, 2, 3], $paginator->mappedPages);
    }

    /**
     * Provide mapper and caller-handler failure positions.
     */
    public static function poolCallbackFailures(): array
    {
        return ['mapper' => [true, 1], 'first handler' => [false, 0], 'remaining handler' => [false, 1]];
    }

    #[DataProvider('renamedParameters')]
    public function testPaginationQueryNamesCanBeConfigured(string $class, array $expected): void
    {
        $manager = $this->manager();
        $queries = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries): MockResponse {
            $queries[] = $pendingRequest->queryParameters();

            return MockResponse::make(['data' => [count($queries)], 'next' => 'next-token']);
        }]);
        $paginator = (new $class(new PaginationConnectorStub($manager), new PagedRequestStub))
            ->perPageLimit(2)->maxPages(2);

        iterator_to_array($paginator);

        $this->assertSame($expected, $queries);
    }

    /**
     * Provide each configurable query parameter pair.
     */
    public static function renamedParameters(): array
    {
        return [
            [RenamedPagedPaginatorStub::class, [['number' => 1, 'size' => 2], ['number' => 2, 'size' => 2]]],
            [RenamedOffsetPaginatorStub::class, [['take' => 2, 'skip' => 0], ['take' => 2, 'skip' => 2]]],
            [RenamedCursorPaginatorStub::class, [['size' => 2], ['after' => 'next-token', 'size' => 2]]],
        ];
    }

    public function testBodyLinksReplaceTheUrlAndQueryAndResetOnRewind(): void
    {
        $manager = $this->manager();
        $urls = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$urls): MockResponse {
            $query = $pendingRequest->uri()->getQuery();
            $urls[] = (string) $pendingRequest->uri();
            $first = ! str_contains($query, 'cursor=');

            return MockResponse::make([
                'data' => [$first ? 1 : 2],
                'links' => $first ? ['next' => '/canonical/paged?cursor=a%2Fb&tag=one&tag=two&per_page=7'] : [],
            ]);
        }]);
        $request = (new PagedRequestStub)->withQueryString('old=value')->authenticate(new QueryAuthenticator('key', 'secret'));
        $paginator = (new BodyLinkPaginatorStub(new PaginationConnectorStub($manager), $request))->perPageLimit(2);

        $this->assertSame([1, 2], $paginator->collect()->all());
        $this->assertSame([1, 2], $paginator->collect()->all());
        $this->assertSame([
            'https://api.example.com/paged?old=value&page=1&per_page=2&key=secret',
            'https://api.example.com/canonical/paged?cursor=a%2Fb&tag=one&tag=two&per_page=7&key=secret',
            'https://api.example.com/paged?old=value&page=1&per_page=2&key=secret',
            'https://api.example.com/canonical/paged?cursor=a%2Fb&tag=one&tag=two&per_page=7&key=secret',
        ], $urls);
        $this->assertNull($request->url());
    }

    public function testBodyLinksSupportNumberedPoolingAndReleaseContinuationStateOnRewind(): void
    {
        $manager = $this->manager();
        $queries = [];
        $paths = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries, &$paths): MockResponse {
            $query = $pendingRequest->queryParameters();
            $queries[] = $query;
            $paths[] = $pendingRequest->uri()->getPath();

            return MockResponse::make(['data' => [$query['page']], 'links' => [
                'next' => '/canonical/paged?page=3&per_page=9', 'last' => '/canonical/paged?page=4&per_page=9',
            ]]);
        }]);
        $paginator = (new BodyLinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))->startPage(2)->perPageLimit(5);

        $this->assertCount(3, $paginator->pool());
        usort($queries, static fn (array $left, array $right): int => $left['page'] <=> $right['page']);
        $this->assertSame([['page' => 2, 'per_page' => 5], ['page' => 3, 'per_page' => 5], ['page' => 4, 'per_page' => 5]], $queries);
        $this->assertSame(['/paged', '/paged', '/paged'], $paths);
        $this->assertSame(3, $paginator->totalResults());

        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [2], 'links' => []])]);
        $this->assertSame([2], $paginator->collect()->all());
        $this->assertCount(1, $paginator->pool());
    }

    #[DataProvider('bodyLinkRelations')]
    public function testBodyLinksUseTheSharedTargetRestrictions(string $relation, string $target): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1], 'links' => [
            $relation => $target,
        ]])]);
        $paginator = new BodyLinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->expectException(PaginationException::class);
        $this->expectExceptionMessageIsOrContains('same scheme, host, and port');

        $paginator->current();
    }

    /**
     * Provide body relations that share continuation target validation.
     */
    public static function bodyLinkRelations(): iterable
    {
        yield 'next host' => ['next', 'https://other.example.com/paged?page=2'];
        yield 'last host' => ['last', 'https://other.example.com/paged?page=2'];
        yield 'next user information' => ['next', 'https://user:secret@api.example.com/paged?page=2'];
        yield 'last user information' => ['last', 'https://user:secret@api.example.com/paged?page=2'];
    }

    public function testCustomLinkRelationsSupportIterationAndPooling(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
            $page = (int) Query::parse($pendingRequest->uri()->getQuery())['page'];
            $next = $page + 1;

            return MockResponse::make(['data' => [$page]], headers: ['Link' => $page < 3
                ? "<?page={$next}>; rel=\"https://example.com/rel/continue\", <?page=3>; rel=FINISH, <https://other.example.com>; rel=next"
                : '<?page=3>; rel=finish']);
        }]);
        $paginator = new CustomRelationLinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame([1, 2, 3], $paginator->collect()->all());
        $this->assertCount(3, $paginator->pool());
        $this->assertSame(3, $paginator->totalResults());
    }

    public function testCustomLinkRelationsRetainDuplicateConflictDetection(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1]], headers: [
            'Link' => '<?page=2>; rel=finish, <?page=3>; rel=FINISH',
        ])]);
        $paginator = new CustomRelationLinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->expectException(PaginationException::class);
        $this->expectExceptionMessageIsOrContains('Conflicting [finish]');

        $paginator->current();
    }

    public function testLinkContinuationReplacesRawQueryAndPageSizeAndResetsOnRewind(): void
    {
        $manager = $this->manager();
        $queries = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries): MockResponse {
            $query = $pendingRequest->uri()->getQuery();
            $queries[] = $query;
            $first = ! str_contains($query, 'cursor=');

            return MockResponse::make(['data' => [$first ? 1 : 2]], headers: $first ? [
                'Link' => '<?cursor=a%2Fb&tag=one&tag=two&size=7>; rel=next',
            ] : []);
        }]);
        $request = (new PagedRequestStub)->withQueryString('old=value')
            ->withQueryParameters(['filter' => 'active'])
            ->authenticate(new QueryAuthenticator('key', 'secret'));
        $paginator = (new RenamedLinkPaginatorStub(new PaginationConnectorStub($manager), $request))->perPageLimit(2);

        $this->assertSame([1, 2], $paginator->collect()->all());
        $this->assertSame([1, 2], $paginator->collect()->all());
        $this->assertSame([
            'old=value&filter=active&number=1&size=2&key=secret',
            'cursor=a%2Fb&tag=one&tag=two&size=7&filter=active&key=secret',
            'old=value&filter=active&number=1&size=2&key=secret',
            'cursor=a%2Fb&tag=one&tag=two&size=7&filter=active&key=secret',
        ], $queries);
        $this->assertSame('old=value', $request->queryString());
    }

    #[DataProvider('validLinkHeaders')]
    public function testLinkHeadersNavigateOnlyEffectivePaginationRelations(array $headers, ?string $nextQuery, string $nextPath = '/paged'): void
    {
        $manager = $this->manager();
        $queries = [];
        $paths = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries, &$paths, $headers): MockResponse {
            $queries[] = $pendingRequest->uri()->getQuery();
            $paths[] = $pendingRequest->uri()->getPath();

            return MockResponse::make(['data' => [count($queries)]], headers: count($queries) === 1 ? ['Link' => $headers] : []);
        }]);
        $paginator = new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame($nextQuery === null ? [1] : [1, 2], $paginator->collect()->all());
        $this->assertSame($nextQuery === null ? ['page=1'] : ['page=1', $nextQuery], $queries);
        $this->assertSame($nextQuery === null ? ['/paged'] : ['/paged', $nextPath], $paths);
    }

    /**
     * Provide valid HTTP list syntax and effective relation combinations.
     */
    public static function validLinkHeaders(): array
    {
        return [
            'no header' => [[], null],
            'last only' => [['<?page=1>; rel=last'], null],
            'relative path' => [['<paged?page=2>; rel=next'], 'page=2'],
            'root relative' => [['</paged?page=2>; rel=next'], 'page=2'],
            'different path' => [['</canonical/paged?page=2>; rel=next'], 'page=2', '/canonical/paged'],
            'last different path' => [['</canonical/paged?page=1>; rel=last'], null],
            'case and default port' => [['<HTTPS://API.EXAMPLE.COM:443/paged?page=2>; REL=NEXT'], 'page=2'],
            'several fields' => [['<?page=2>; rel=next', '<?page=3>; rel=last'], 'page=2'],
            'first rel wins' => [['<?page=2>; rel=next; rel=last'], 'page=2'],
            'unquoted media type' => [['<?page=2>; rel=next; type=application/json'], 'page=2'],
            'multiple relations' => [['<?page=2>; rel="next last"'], 'page=2'],
            'equivalent duplicate targets' => [['<?page=2>; rel=next, <https://api.example.com/paged?page=2>; rel=next'], 'page=2'],
            'anchored and ordinary links' => [['<?page=9>; rel=next; anchor="/another", <?page=2>; rel=next'], 'page=2'],
            'unknown relations and absent values' => [['<?page=8>, <?page=7>; rel=, <?page=6>; rel="", <?page=5>; rel=prev, <?page=4>; rel=prev, <?page=2>; rel=next'], 'page=2'],
            'commas quotes escapes and whitespace' => [[' , <?cursor=a,b>; title="quoted \"text\"; with, commas"; unused; ; rel = "NeXt"; , , '], 'cursor=a,b'],
            'empty list elements' => [[' , , '], null],
        ];
    }

    #[DataProvider('invalidLinkHeaders')]
    public function testMalformedOrContradictoryPaginationLinksFail(string $header): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1]], headers: ['Link' => $header])]);
        $paginator = new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->expectException(PaginationException::class);

        $paginator->current();
    }

    /**
     * Provide structural errors and unusable pagination targets.
     */
    public static function invalidLinkHeaders(): array
    {
        return [
            'missing bracket' => ['?page=2; rel=next'],
            'unclosed target' => ['<?page=2; rel=next'],
            'unclosed quote' => ['<?page=2>; rel="next'],
            'missing comma' => ['<?page=2>; rel=next <?page=3>; rel=last'],
            'unexpected text' => ['<?page=2> trailing'],
            'conflicting next' => ['<?page=2>; rel=next, <?page=3>; rel=next'],
            'conflicting last' => ['<?page=2>; rel=last, <?page=3>; rel=last'],
            'different scheme' => ['<http://api.example.com/paged?page=2>; rel=next'],
            'different host' => ['<https://other.example.com/paged?page=2>; rel=next'],
            'different port' => ['<https://api.example.com:8443/paged?page=2>; rel=next'],
            'user information' => ['<https://user:secret@api.example.com/paged?page=2>; rel=next'],
        ];
    }

    public function testSequentialLinkPaginationDoesNotInterpretLastPageNumbers(): void
    {
        $manager = $this->manager();
        $queries = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries): MockResponse {
            $queries[] = $pendingRequest->uri()->getQuery();

            return MockResponse::make(['data' => [count($queries)]], headers: ['Link' => count($queries) === 1
                ? '<?page=opaque-cursor>; rel=next, <?page=0>; rel=last'
                : '<?page=older-cursor>; rel=last']);
        }]);
        $paginator = new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame([1, 2], $paginator->collect()->all());
        $this->assertSame(['page=1', 'page=opaque-cursor'], $queries);
    }

    #[DataProvider('invalidPooledLastLinks')]
    public function testLinkPoolRejectsInvalidOrContradictoryLastPageNumbers(string $header): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1]], headers: ['Link' => $header])]);
        $paginator = new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->expectException(PaginationException::class);

        $paginator->pool();
    }

    /**
     * Provide unusable or contradictory last pages for a pooled range.
     */
    public static function invalidPooledLastLinks(): array
    {
        return [
            'fractional last' => ['<?page=1.5>; rel=last'],
            'oversized last' => ['<?page=999999999999999999999999999999>; rel=last'],
            'repeated page number' => ['<?page=2&page=3>; rel=last'],
            'next at last page' => ['<?page=2>; rel=next, <?page=1>; rel=last'],
            'next beyond last page' => ['<?page=2>; rel=next, <?page=0>; rel=last'],
            'last after terminal page' => ['<?page=2>; rel=last'],
        ];
    }

    #[DataProvider('completedLastLinks')]
    public function testLinkPoolAcceptsACompletedPageAtOrBeyondTheLastPage(int $startPage, int $lastPage, array $items): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => $items], headers: [
            'Link' => "<?page={$lastPage}>; rel=last",
        ])]);
        $paginator = (new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))->startPage($startPage);

        $this->assertSame($items, $paginator->collect()->all());
        $this->assertCount(1, $paginator->pool());
        $this->assertSame(count($items), $paginator->totalResults());
    }

    /**
     * Provide zero-based, empty and shrinking completed collections.
     */
    public static function completedLastLinks(): array
    {
        return [
            'zero-based single page' => [0, 0, [1]],
            'empty collection' => [0, -1, []],
            'shrinking collection' => [5, 2, []],
        ];
    }

    public function testLinkPoolUsesConfiguredNumberedRequestsAndTheDeclaredLastPage(): void
    {
        $manager = $this->manager();
        $queries = [];
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$queries): MockResponse {
            $query = $pendingRequest->queryParameters();
            $queries[] = $query;

            return MockResponse::make(['data' => [$query['number']]], headers: [
                'Link' => '<?number=3&size=9>; rel=next, <?number=4&size=9>; rel=last',
            ]);
        }]);
        $paginator = (new RenamedLinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))
            ->startPage(2)->perPageLimit(5);

        $responses = $paginator->pool();

        $this->assertSame([0, 1, 2], array_keys($responses));
        usort($queries, static fn (array $first, array $second): int => $first['number'] <=> $second['number']);
        $this->assertSame([['number' => 2, 'size' => 5], ['number' => 3, 'size' => 5], ['number' => 4, 'size' => 5]], $queries);
        $this->assertSame(3, $paginator->totalResults());
    }

    #[DataProvider('unnumberedLastLinks')]
    public function testLinkPoolRejectsAnUnknownPageCount(string $header): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1]], headers: ['Link' => $header])]);
        $paginator = new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->expectException(PaginationException::class);
        $this->expectExceptionMessageIs('Pooled Link pagination requires a numbered last Link.');

        $paginator->pool();
    }

    /**
     * Provide next links without an independently addressable last page.
     */
    public static function unnumberedLastLinks(): array
    {
        return [['<?cursor=next>; rel=next'], ['<?cursor=next>; rel=next, <?cursor=last>; rel=last']];
    }

    public function testLinkPoolWithoutLinksFetchesOnlyTheStartingPage(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => MockResponse::make(['data' => [1]])]);
        $paginator = (new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))->startPage(5);

        $this->assertCount(1, $paginator->pool());
        $this->assertSame(1, $paginator->totalResults());
    }

    public function testLinkPaginationMayStartAtPageZero(): void
    {
        $manager = $this->manager();
        $manager->fake([PagedRequestStub::class => static function (PendingRequest $pendingRequest): MockResponse {
            $page = (int) $pendingRequest->queryParameters()['page'];

            return MockResponse::make(['data' => [$page]], headers: $page === 0 ? [
                'Link' => '<?page=1>; rel="next last"',
            ] : []);
        }]);
        $paginator = (new LinkPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))->startPage(0);

        $this->assertCount(2, $paginator->pool());
    }

    public function testBodyChecksumsCanIgnoreFieldsThatChangeOnEveryRequest(): void
    {
        $manager = $this->manager();
        $requested = 0;
        $manager->fake([PagedRequestStub::class => static function () use (&$requested): MockResponse {
            return MockResponse::make(['data' => [1], 'request_id' => ++$requested]);
        }]);
        $paginator = (new DataChecksumPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub))
            ->maxPages(6);
        $caught = null;

        try {
            iterator_to_array($paginator);
        } catch (PaginationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PaginationException::class, $caught);
        $this->assertSame(5, $requested);
    }

    #[DataProvider('continuationPaginators')]
    public function testEmptyPagesWithAdvancingContinuationReachLaterItems(string $class): void
    {
        $manager = $this->manager();
        $responses = [];

        for ($page = 1; $page <= 7; ++$page) {
            $responses[] = MockResponse::make(['data' => $page === 6 ? [99] : []], headers: $page < 7 ? [
                'Link' => '<?page=' . ($page + 1) . '>; rel=next',
                'X-Next-Cursor' => json_encode($page + 1),
            ] : []);
        }

        $fake = $manager->fake($responses);
        $paginator = new $class(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame([99], iterator_to_array($paginator->items()));
        $this->assertSame(1, $paginator->totalResults());
        $fake->assertSentCount(7);
    }

    #[DataProvider('continuationPaginators')]
    public function testRepeatedContentsAndContinuationStillDetectLoopsWithCustomBodyChecksums(string $class): void
    {
        $manager = $this->manager();
        $requested = 0;
        $manager->fake([PagedRequestStub::class => static function () use (&$requested): MockResponse {
            return MockResponse::make(['data' => [], 'request_id' => ++$requested], headers: [
                'Link' => '<?page=2>; rel=next',
                'X-Next-Cursor' => '2',
            ]);
        }]);
        $paginator = (new $class(new PaginationConnectorStub($manager), new PagedRequestStub))->maxPages(6);
        $caught = null;

        try {
            iterator_to_array($paginator);
        } catch (PaginationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PaginationException::class, $caught);
        $this->assertSame(2, $requested);
    }

    #[DataProvider('continuationPaginators')]
    public function testAlternatingContinuationsWithRepeatedContentsDetectLoops(string $class): void
    {
        $manager = $this->manager();
        $requested = 0;
        $manager->fake([PagedRequestStub::class => static function () use (&$requested): MockResponse {
            $next = ++$requested % 2 === 1 ? 2 : 3;

            return MockResponse::make(['data' => [], 'request_id' => $requested], headers: [
                'Link' => "<?page={$next}>; rel=next",
                'X-Next-Cursor' => (string) $next,
            ]);
        }]);
        $paginator = (new $class(new PaginationConnectorStub($manager), new PagedRequestStub))->maxPages(6);
        $caught = null;

        try {
            iterator_to_array($paginator);
        } catch (PaginationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PaginationException::class, $caught);
        $this->assertSame(3, $requested);
    }

    /**
     * Provide continuation strategies with customized body checksums.
     */
    public static function continuationPaginators(): iterable
    {
        yield 'link' => [DataChecksumLinkPaginatorStub::class];
        yield 'cursor header' => [HeaderCursorPaginatorStub::class];
    }

    #[DataProvider('cursorChecksumValues')]
    public function testCursorChecksumsDistinguishScalarKindsAndTerminalPages(array $cursors): void
    {
        $manager = $this->manager();
        $responses = array_map(static fn (mixed $cursor): MockResponse => MockResponse::make(
            ['data' => []],
            headers: ['X-Next-Cursor' => json_encode($cursor, JSON_PRESERVE_ZERO_FRACTION)],
        ), $cursors);
        $responses[] = MockResponse::make(['data' => []]);
        $fake = $manager->fake($responses);
        $paginator = new HeaderCursorPaginatorStub(new PaginationConnectorStub($manager), new PagedRequestStub);

        $this->assertSame([], iterator_to_array($paginator->items()));
        $fake->assertSentCount(count($responses));
    }

    /**
     * Provide cursor values that must not collide with each other or with termination.
     */
    public static function cursorChecksumValues(): iterable
    {
        yield 'scalar kinds' => [[0, false, 0.0, '0']];
        yield 'nonterminal null' => [[null]];
    }

    public function testLoopDetectionChecksTheResponseReturnedByRequestMiddleware(): void
    {
        $manager = $this->manager();
        $requested = 0;
        $manager->fake([NormalizedPagedRequestStub::class => static function () use (&$requested): MockResponse {
            return MockResponse::make(['data' => [1], 'request_id' => ++$requested]);
        }]);
        $paginator = (new NeverEndingPagedPaginatorStub(
            new PaginationConnectorStub($manager),
            new NormalizedPagedRequestStub,
        ))->maxPages(6);
        $caught = null;

        try {
            iterator_to_array($paginator);
        } catch (PaginationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PaginationException::class, $caught);
        $this->assertSame(5, $requested);
    }

    public function testPooledPaginationFetchesTheFirstPageThenBoundsRemainingWork(): void
    {
        $active = 0;
        $maximumActive = 0;
        $manager = $this->manager();
        $manager->fake([
            PagedRequestStub::class => static function (PendingRequest $pendingRequest) use (&$active, &$maximumActive): MockResponse {
                $page = (int) $pendingRequest->request()->queryParameters()['page'];
                ++$active;
                $maximumActive = max($maximumActive, $active);
                usleep((5 - $page) * 1000);
                --$active;

                return MockResponse::make(['data' => [$page], 'page' => $page, 'pages' => 5]);
            },
        ]);
        $handled = [];
        $paginator = (new PagedPaginatorStub(
            new PaginationConnectorStub($manager),
            new PagedRequestStub,
        ))->maxPages(4);

        $responses = $paginator->pool(
            concurrency: 2,
            responseHandler: static function (Response $response, int $key) use (&$handled): void {
                $handled[$key] = $response->json('page');
            },
        );

        ksort($handled);
        $this->assertSame([0, 1, 2, 3], array_keys($responses));
        $this->assertSame([1, 2, 3, 4], array_values($handled));
        $this->assertSame(2, $maximumActive);
        $this->assertSame(4, $paginator->totalResults());
    }

    public function testCursorPaginationCannotBePooledAndOffsetRequiresALimit(): void
    {
        $connector = new PaginationConnectorStub($this->manager());

        try {
            (new CursorPaginatorStub($connector, new CursorRequestStub))->pool();
            $this->fail('Cursor pagination was pooled.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(LogicException::class);

        (new OffsetPaginatorStub($connector, new OffsetRequestStub))->current();
    }

    /**
     * Create a Saloon manager.
     */
    protected function manager(): SaloonManager
    {
        $http = new Factory;
        $http->registerConnection('saloon');
        $config = new ConfigRepository(['saloon' => ['connection' => ['name' => 'saloon']]]);

        return new SaloonManager(
            new Sender($http, $config),
            Double::for(CacheFactory::class)->strict(),
            Double::for(RateLimiter::class, override: true)->strict()->instance(),
            $config,
            new Dispatcher,
        );
    }
}

class PaginationConnectorStub extends Connector
{
    /**
     * Create a connector that sends through the given manager.
     */
    public function __construct(protected SaloonManager $manager)
    {
    }

    /**
     * Resolve the base URL.
     */
    public function resolveBaseUrl(): string
    {
        return 'https://api.example.com';
    }

    /**
     * Send the request through the test manager.
     */
    public function send(Request $request, ?MockClient $mockClient = null): Response
    {
        return $this->manager->send($this, $request, $mockClient);
    }
}

class PagedRequestStub extends Request implements Paginatable
{
    protected Method $method = Method::GET;

    /**
     * Resolve the endpoint.
     */
    public function resolveEndpoint(): string
    {
        return '/paged';
    }
}

class NormalizedPagedRequestStub extends PagedRequestStub
{
    /**
     * Remove the per-request identifier from each response body.
     */
    public function boot(PendingRequest $pendingRequest): void
    {
        $pendingRequest->middleware()->onResponse(static fn (Response $response): Response => Response::fromResponse(
            new HttpResponse(new PsrResponse($response->status(), [], json_encode(['data' => $response->json('data')]))),
            $response->pendingRequest(),
            $response->toPsrRequest(),
        ));
    }
}

class OffsetRequestStub extends Request implements Paginatable
{
    protected Method $method = Method::GET;

    /**
     * Resolve the endpoint.
     */
    public function resolveEndpoint(): string
    {
        return '/offset';
    }
}

class CursorRequestStub extends Request implements Paginatable
{
    protected Method $method = Method::GET;

    /**
     * Resolve the endpoint.
     */
    public function resolveEndpoint(): string
    {
        return '/cursor';
    }
}

class PagedPaginatorStub extends PagedPaginator
{
    /**
     * Determine if the response is the last page.
     */
    protected function isLastPage(Response $response): bool
    {
        return $response->json('page') >= $response->json('pages');
    }

    /**
     * Get the items from one page.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }

    /**
     * Get the total number of pages.
     */
    protected function getTotalPages(Response $response): int
    {
        return (int) $response->json('pages');
    }
}

class NeverEndingPagedPaginatorStub extends PagedPaginator
{
    /**
     * Keep requesting pages.
     */
    protected function isLastPage(Response $response): bool
    {
        return false;
    }

    /**
     * Get the items from one page.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }
}

class DataChecksumPaginatorStub extends NeverEndingPagedPaginatorStub
{
    /**
     * Compare pages by their items only.
     */
    protected function getBodyChecksum(Response $response): string
    {
        return hash('xxh128', json_encode($response->json('data')));
    }
}

class MappingPagedPaginatorStub extends PagedPaginatorStub
{
    public array $mappedPages = [];

    public ?Closure $mapItems = null;

    public ?Closure $resolvePages = null;

    /**
     * Track mapping before returning or rejecting the page items.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        $this->mappedPages[] = $response->json('page');

        return $this->mapItems !== null ? ($this->mapItems)($response) : parent::getPageItems($response, $request);
    }

    /**
     * Observe item lifetime when the pool resolves its page count.
     */
    protected function getTotalPages(Response $response): int
    {
        return $this->resolvePages !== null ? ($this->resolvePages)() : parent::getTotalPages($response);
    }
}

class RenamedPagedPaginatorStub extends NeverEndingPagedPaginatorStub
{
    protected string $pageName = 'number';

    protected string $perPageName = 'size';
}

class OffsetPaginatorStub extends OffsetPaginator
{
    /**
     * Determine if the response is the last page.
     */
    protected function isLastPage(Response $response): bool
    {
        return $response->json('offset') + count($response->json('data')) >= $response->json('total');
    }

    /**
     * Get the items from one page.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }

    /**
     * Get the total number of pages.
     */
    protected function getTotalPages(Response $response): int
    {
        return (int) ceil($response->json('total') / $this->perPageLimit);
    }
}

class CursorPaginatorStub extends CursorPaginator
{
    /**
     * Get the next cursor.
     */
    protected function getNextCursor(Response $response): int|string
    {
        return $response->json('next');
    }

    /**
     * Determine if the response is the last page.
     */
    protected function isLastPage(Response $response): bool
    {
        return $response->json('next') === null;
    }

    /**
     * Get the items from one page.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }
}

class HeaderCursorPaginatorStub extends CursorPaginator
{
    /**
     * Read a typed cursor, rejecting calls for a terminal response.
     */
    protected function getNextCursor(Response $response): bool|float|int|string|null
    {
        return json_decode($response->header('X-Next-Cursor'), flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Determine whether the next cursor header is absent.
     */
    protected function isLastPage(Response $response): bool
    {
        return $response->header('X-Next-Cursor') === '';
    }

    /**
     * Get the items from one page.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }

    /**
     * Ignore request metadata when comparing page bodies.
     */
    protected function getBodyChecksum(Response $response): string
    {
        return hash('xxh128', json_encode($response->json('data')));
    }
}

class RenamedOffsetPaginatorStub extends OffsetPaginatorStub
{
    protected string $limitName = 'take';

    protected string $offsetName = 'skip';

    /**
     * Keep requesting pages until the configured test limit.
     */
    protected function isLastPage(Response $response): bool
    {
        return false;
    }
}

class RenamedCursorPaginatorStub extends CursorPaginatorStub
{
    protected string $cursorName = 'after';

    protected string $perPageName = 'size';
}

class BodyLinkPaginatorStub extends LinkPaginator
{
    /**
     * Resolve the URLs supplied by the response body.
     */
    protected function getLinks(Response $response, UriInterface $currentUri): array
    {
        $links = [];

        foreach ($response->json('links') as $relation => $target) {
            $links[$relation] = $this->resolveLink($target, $currentUri);
        }

        return $links;
    }

    /**
     * Map the items carried by the test API.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }
}

class LinkPaginatorStub extends LinkHeaderPaginator
{
    /**
     * Map the items carried by the test API.
     */
    protected function getPageItems(Response $response, Request $request): array
    {
        return $response->json('data');
    }
}

class DataChecksumLinkPaginatorStub extends LinkPaginatorStub
{
    /**
     * Ignore request metadata when comparing page bodies.
     */
    protected function getBodyChecksum(Response $response): string
    {
        return hash('xxh128', json_encode($response->json('data')));
    }
}

class RenamedLinkPaginatorStub extends LinkPaginatorStub
{
    protected string $pageName = 'number';

    protected string $perPageName = 'size';
}

class CustomRelationLinkPaginatorStub extends LinkPaginatorStub
{
    protected string $nextRelation = 'https://example.com/REL/Continue';

    protected string $lastRelation = 'Finish';
}
