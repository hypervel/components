<?php

declare(strict_types=1);

namespace Hypervel\Tests\Pagination;

use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Collection;
use Hypervel\Testbench\TestCase;
use JsonException;

use function array_is_list;
use function array_map;
use function http_build_query;
use function json_encode;

class LengthAwarePaginatorTest extends TestCase
{
    private LengthAwarePaginator $p;

    private array $options;

    protected function setUp(): void
    {
        parent::setUp();

        $this->options = ['onEachSide' => 5];
        $this->p = new LengthAwarePaginator($array = ['item1', 'item2', 'item3', 'item4'], 4, 2, 2, $this->options);
    }

    protected function tearDown(): void
    {
        unset($this->p);

        parent::tearDown();
    }

    public function testLengthAwarePaginatorGetAndSetPageName(): void
    {
        $this->assertSame('page', $this->p->getPageName());

        $this->p->setPageName('p');
        $this->assertSame('p', $this->p->getPageName());
    }

    public function testLengthAwarePaginatorCanGiveMeRelevantPageInformation(): void
    {
        $this->assertEquals(2, $this->p->lastPage());
        $this->assertEquals(2, $this->p->currentPage());
        $this->assertTrue($this->p->hasPages());
        $this->assertFalse($this->p->hasMorePages());
        $this->assertEquals(['item1', 'item2', 'item3', 'item4'], $this->p->items());
    }

    public function testLengthAwarePaginatorSetCorrectInformationWithNoItems(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 2, 1);

        $this->assertEquals(1, $paginator->lastPage());
        $this->assertEquals(1, $paginator->currentPage());
        $this->assertFalse($paginator->hasPages());
        $this->assertFalse($paginator->hasMorePages());
        $this->assertEmpty($paginator->items());
    }

    public function testLengthAwarePaginatorDoesNotDivideByZeroWhenPerPageIsZero(): void
    {
        $paginator = new LengthAwarePaginator(['item1', 'item2', 'item3', 'item4'], 4, 0, 1);

        $this->assertSame(4, $paginator->lastPage());
        $this->assertSame(0, $paginator->perPage());
    }

    public function testLengthAwarePaginatorOnFirstAndLastPage(): void
    {
        $paginator = new LengthAwarePaginator(['1', '2', '3', '4'], 4, 2, 2);

        $this->assertTrue($paginator->onLastPage());
        $this->assertFalse($paginator->onFirstPage());

        $paginator = new LengthAwarePaginator(['1', '2', '3', '4'], 4, 2, 1);

        $this->assertFalse($paginator->onLastPage());
        $this->assertTrue($paginator->onFirstPage());
    }

    public function testLengthAwarePaginatorCanGenerateUrls(): void
    {
        $this->p->setPath('http://website.com');
        $this->p->setPageName('foo');

        $this->assertSame(
            'http://website.com',
            $this->p->path()
        );

        $this->assertSame(
            'http://website.com?foo=2',
            $this->p->url($this->p->currentPage())
        );

        $this->assertSame(
            'http://website.com?foo=1',
            $this->p->url($this->p->currentPage() - 1)
        );

        $this->assertSame(
            'http://website.com?foo=1',
            $this->p->url($this->p->currentPage() - 2)
        );
    }

    public function testUrlRangesMatchIndividualUrlsForCustomPageNamesAndFilters(): void
    {
        $paginator = (new LengthAwarePaginator([], 10, 1))->withPath('/items?sort=id')->fragment('0');

        foreach (['page [ä]&+~', '7', ''] as $name) {
            $paginator->setPageName($name);
            $expected = '/items?sort=id&' . http_build_query([$name => 1], '', '&', PHP_QUERY_RFC3986) . '#0';

            $this->assertSame($expected, $paginator->url(1));
            $this->assertSame([1 => $expected, 0 => $expected], $paginator->getUrlRange(1, 0));
        }

        $paginator->setPageName('page[]')->appends(['filter' => ['name' => 'a b'], 7 => 'seven']);
        $this->assertSame([
            2 => '/items?sort=id&filter%5Bname%5D=a%20b&7=seven&page%5B%5D=2#0',
            1 => '/items?sort=id&filter%5Bname%5D=a%20b&7=seven&page%5B%5D=1#0',
        ], $paginator->getUrlRange(2, 1));
    }

    public function testLengthAwarePaginatorCanGenerateUrlsWithQuery(): void
    {
        $this->p->setPath('http://website.com?sort_by=date');
        $this->p->setPageName('foo');

        $this->assertSame(
            'http://website.com?sort_by=date&foo=2',
            $this->p->url($this->p->currentPage())
        );
    }

    public function testLengthAwarePaginatorCanGenerateUrlsWithoutTrailingSlashes(): void
    {
        $this->p->setPath('http://website.com/test');
        $this->p->setPageName('foo');

        $this->assertSame(
            'http://website.com/test?foo=2',
            $this->p->url($this->p->currentPage())
        );

        $this->assertSame(
            'http://website.com/test?foo=1',
            $this->p->url($this->p->currentPage() - 1)
        );

        $this->assertSame(
            'http://website.com/test?foo=1',
            $this->p->url($this->p->currentPage() - 2)
        );
    }

    public function testLengthAwarePaginatorCorrectlyGenerateUrlsWithQueryAndSpaces(): void
    {
        $this->p->setPath('http://website.com?key=value%20with%20spaces');
        $this->p->setPageName('foo');

        $this->assertSame(
            'http://website.com?key=value%20with%20spaces&foo=2',
            $this->p->url($this->p->currentPage())
        );
    }

    public function testItRetrievesThePaginatorOptions(): void
    {
        $this->assertSame($this->options, $this->p->getOptions());
    }

    public function testNextPageUrl(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2);

        $this->assertSame('/?page=2', $paginator->nextPageUrl());

        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 5);

        $this->assertSame(null, $paginator->nextPageUrl());
    }

    public function testFirstItem(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);

        $this->assertSame(3, $paginator->firstItem());
        $this->assertSame(4, $paginator->lastItem());
    }

    public function testAppends(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);
        $paginator = $paginator->appends('keyword', 'Hypervel');
        $this->assertSame('/?keyword=Hypervel&page=1', $paginator->url(1));

        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);
        $paginator = $paginator->appends('frameworks', []);
        $this->assertSame('/?page=1', $paginator->url(1));

        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);
        $paginator = $paginator->appends('frameworks', ['Hypervel', 'Laravel']);
        $this->assertSame('/?frameworks%5B0%5D=Hypervel&frameworks%5B1%5D=Laravel&page=1', $paginator->url(1));

        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);
        $paginator = $paginator->appends('settings', ['id' => '1', 'name' => 'Hypervel']);
        $this->assertSame('/?settings%5Bid%5D=1&settings%5Bname%5D=Hypervel&page=1', $paginator->url(1));
    }

    public function testToArrayIncludesCurrentPageUrl(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);

        $this->assertSame('/?page=2', $paginator->toArray()['current_page_url']);
    }

    public function testCurrentPageUrlIncludesAppendedQueryParams(): void
    {
        $paginator = (new LengthAwarePaginator([1, 2], 10, 2, 2))
            ->appends('sort', 'votes')
            ->fragment('users');

        $this->assertSame('/?sort=votes&page=2#users', $paginator->toArray()['current_page_url']);
    }

    public function testToJson(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 2);

        $this->assertSame(json_encode($paginator->toArray()), $paginator->toJson());

        $paginator = new Paginator([1, 2], 2, 2);

        $this->assertSame(json_encode($paginator->toArray()), $paginator->toJson());
    }

    public function testTotal(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 50, 2, 1);

        $this->assertSame(50, $paginator->total());
    }

    public function testLinkCollection(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 4, 2, 1);

        $links = $paginator->linkCollection();

        $this->assertInstanceOf(Collection::class, $links);
        $this->assertGreaterThanOrEqual(3, $links->count()); // prev + pages + next

        // First link is "Previous"
        $first = $links->first();
        $this->assertNull($first['url']); // on first page, no previous
        $this->assertFalse($first['active']);

        // Last link is "Next"
        $last = $links->last();
        $this->assertSame('/?page=2', $last['url']);
        $this->assertFalse($last['active']);
    }

    public function testToPrettyJson(): void
    {
        $paginator = new LengthAwarePaginator(['item/1', 'item/2'], 2, 2, 1);
        $results = $paginator->toPrettyJson();
        $expected = $paginator->toJson(JSON_PRETTY_PRINT);

        $this->assertJsonStringEqualsJsonString($expected, $results);
        $this->assertSame($expected, $results);
        $this->assertStringContainsString("\n", $results);
        $this->assertStringContainsString('    ', $results);
    }

    public function testLinkCollectionKeepsWindowGroupsAndSeparatorsInOrder(): void
    {
        $paginator = (new LengthAwarePaginator([], 200, 2, 50))->onEachSide(1);
        $links = $paginator->linkCollection()->all();

        $this->assertTrue(array_is_list($links));
        $this->assertSame(
            [49, 1, 2, '...', 49, 50, 51, '...', 99, 100, 51],
            array_map(static fn (array $link) => $link['page'] ?? $link['label'], $links),
        );
        $this->assertSame(['url' => '/?page=50', 'label' => '50', 'page' => 50, 'active' => true], $links[5]);

        $page = $paginator->toArray();
        $this->assertSame($links, $page['links']);
        $this->assertSame('/?page=49', $page['prev_page_url']);
        $this->assertSame('/?page=51', $page['next_page_url']);
    }

    public function testCustomLinksDoNotReplaceThePaginatorsOwnPageUrls(): void
    {
        $paginator = new class([], 3, 1, 2) extends LengthAwarePaginator {
            /**
             * Use path segments for page numbers.
             */
            public function url(int $page): string
            {
                return "/items/{$page}";
            }

            /**
             * Return only the current page.
             */
            public function linkCollection(): Collection
            {
                return parent::linkCollection()->where('active', true)->values();
            }
        };

        $page = $paginator->toArray();
        $this->assertSame([['url' => '/items/2', 'label' => '2', 'page' => 2, 'active' => true]], $page['links']);
        $this->assertSame('/items/1', $page['prev_page_url']);
        $this->assertSame('/items/3', $page['next_page_url']);
    }

    public function testPreviousPageUrlReturnsNullOnFirstPage(): void
    {
        $paginator = new LengthAwarePaginator([1, 2], 10, 2, 1);

        $this->assertNull($paginator->previousPageUrl());
    }

    public function testFirstItemAndLastItemReturnNullWhenEmpty(): void
    {
        $paginator = new LengthAwarePaginator([], 0, 2, 1);

        $this->assertNull($paginator->firstItem());
        $this->assertNull($paginator->lastItem());
    }

    public function testExplicitZeroPageDoesNotConsultTheResolver(): void
    {
        Paginator::currentPageResolver(fn () => 9);

        $this->assertSame(1, (new LengthAwarePaginator([], 0, 1, 0))->currentPage());
        $this->assertSame(9, (new LengthAwarePaginator([], 0, 1))->currentPage());
    }

    public function testCurrentPageResolverReceivesTheDefaultPageName(): void
    {
        $resolvedPageName = null;
        Paginator::currentPageResolver(function (string $pageName) use (&$resolvedPageName): int {
            $resolvedPageName = $pageName;

            return 2;
        });

        $paginator = new LengthAwarePaginator(['first', 'second'], 2, 1);

        $this->assertSame('page', $resolvedPageName);
        $this->assertSame(2, $paginator->currentPage());
    }

    public function testCurrentPageResolverAndUrlsUseTheConfiguredPageName(): void
    {
        $resolvedPageName = null;
        Paginator::currentPageResolver(function (string $pageName) use (&$resolvedPageName): int {
            $resolvedPageName = $pageName;

            return 2;
        });

        $paginator = new LengthAwarePaginator(
            ['first', 'second'],
            2,
            1,
            options: ['pageName' => 'users'],
        );

        $this->assertSame('users', $resolvedPageName);
        $this->assertSame(2, $paginator->currentPage());
        $this->assertSame('/?users=2', $paginator->url($paginator->currentPage()));
    }

    public function testLengthAwarePaginatorJsonThrowsForInvalidUtf8(): void
    {
        $paginator = new LengthAwarePaginator(["\xB1\x31"], 1, 1);

        $this->expectException(JsonException::class);

        $paginator->toJson();
    }

    public function testLengthAwarePaginatorPrettyJsonPropagatesInvalidUtf8Failure(): void
    {
        $paginator = new LengthAwarePaginator(["\xB1\x31"], 1, 1);

        $this->expectException(JsonException::class);

        $paginator->toPrettyJson();
    }

    public function testLengthAwarePaginatorJsonHonorsInvalidUtf8Substitution(): void
    {
        $paginator = new LengthAwarePaginator(["\xB1\x31"], 1, 1);

        $this->assertStringContainsString('\ufffd1', $paginator->toJson(JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
