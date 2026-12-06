<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\PaginationStrategy;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PaginationTest extends TestCase
{
    public function testEquivalentProtocolsHaveTheSameKeyWithoutChangingTheirStoredValues(): void
    {
        $first = Pagination::links()->nextLinkHeader('X-Next')->lastLinkHeader('X-Last')->stopWhen(null, false)->emptyOn(204, 201)->freeze('/sdk.php');
        $second = Pagination::links()->lastLinkHeader('x-last')->nextLinkHeader('x-next')->stopWhen(false, null, false)->emptyOn(201, 204, 201)->freeze('/sdk.php');

        $this->assertSame($first->key(), $second->key());
        $this->assertSame([null, false], $first->terminalValues);
        $this->assertSame([false, null, false], $second->terminalValues);
        $this->assertSame([201, 204], $first->emptyStatuses);
        $this->assertNotSame($first->key(), Pagination::links()->nextLinkHeader('X-Next')->lastLinkHeader('X-Last')->stopWhen(null, false)->freeze('/sdk.php')->key());
        $this->assertNotSame($first->key(), Pagination::links()->nextLinkHeader('X-Next')->lastLinkHeader('X-Last')->stopWhen(null, 0)->freeze('/sdk.php')->key());
        $this->assertNotSame($first->key(), Pagination::links()->nextLinkHeader('X-Next')->lastLinkHeader('X-Last')->stopWhen(null, false)->emptyOn(204, 201)->emptyItemsWhenMissing()->freeze('/sdk.php')->key());
    }

    public function testPageConfigurationRetainsLiteralPathsAndIndependentPageOrigin(): void
    {
        $segment = 'total.pages';
        $builder = Pagination::page(
            pageParameter: 'number',
            perPageParameter: 'size',
            items: ['data.items'],
            currentPage: 'meta.page',
            totalPages: ['meta', &$segment],
            firstPage: 0,
        )->perPageLimit(50);
        $configuration = $builder->freeze('/sdk/sdk.php');
        $segment = 'changed';
        $builder->totalPagesHeader('X-Pages')->perPageLimit(20);

        $this->assertSame(PaginationStrategy::Page, $configuration->strategy);
        $this->assertSame(['page' => 'number', 'perPage' => 'size'], $configuration->parameters);
        $this->assertSame(['data.items'], $configuration->items);
        $this->assertSame(['currentPage' => ['path' => ['meta', 'page']], 'totalPages' => ['path' => ['meta', 'total.pages']]], $configuration->fields);
        $this->assertSame(0, $configuration->firstPage);
        $this->assertSame(50, $configuration->perPageLimit);
    }

    public function testCursorPoliciesPreserveFalsyTokensAndCanRequireTheNextField(): void
    {
        $default = Pagination::cursor(perPageParameter: null, nextCursor: ['metadata', 'continue'])->freeze('/sdk/sdk.php');
        $custom = Pagination::cursor(nextCursor: 'next')->nextCursorHeader('X-Next')->stopWhen(null, false)->stopWhenMissing(false)->freeze('/sdk/sdk.php');
        $gated = Pagination::cursor(hasMore: 'meta.has_more')->nextCursorHeader('X-Next')->freeze('/sdk/sdk.php');

        $this->assertSame(['cursor' => 'cursor'], $default->parameters);
        $this->assertSame([null, ''], $default->terminalValues);
        $this->assertTrue($default->stopWhenMissing);
        $this->assertSame(['nextCursor' => ['header' => 'X-Next']], $custom->fields);
        $this->assertSame([null, false], $custom->terminalValues);
        $this->assertFalse($custom->stopWhenMissing);
        $this->assertSame(['hasMore' => ['path' => ['meta', 'has_more']], 'nextCursor' => ['header' => 'X-Next']], $gated->fields);
    }

    public function testBodyAndHeaderLinksDoNotRequireNumberedPageParameters(): void
    {
        $body = Pagination::links(items: 'items', nextLink: 'links.pages.next', lastLink: 'links.pages.last', pageParameter: null, perPageParameter: null)->freeze('/sdk/sdk.php');
        $headers = Pagination::links()->nextLinkHeader('X-Next')->lastLinkHeader('X-Last')->stopWhen(null, '')->freeze('/sdk/sdk.php');
        $linkHeader = Pagination::linkHeader(nextRelation: 'https://example.test/REL/Continue', lastRelation: 'FINISH')->freeze('/sdk/sdk.php');

        $this->assertSame([], $body->parameters);
        $this->assertSame(['nextLink' => ['path' => ['links', 'pages', 'next']], 'lastLink' => ['path' => ['links', 'pages', 'last']]], $body->fields);
        $this->assertSame([null], $body->terminalValues);
        $this->assertSame(['nextLink' => ['header' => 'X-Next'], 'lastLink' => ['header' => 'X-Last']], $headers->fields);
        $this->assertSame([null, ''], $headers->terminalValues);
        $this->assertSame(PaginationStrategy::LinkHeader, $linkHeader->strategy);
        $this->assertSame([], $linkHeader->fields);
        $this->assertSame('https://example.test/rel/continue', $linkHeader->nextRelation);
        $this->assertSame('finish', $linkHeader->lastRelation);
    }

    public function testCountsCanComeFromBodiesOrHeadersWithoutInventingPageSizes(): void
    {
        $body = Pagination::offset(offsetParameter: 'skip', limitParameter: 'take', totalResults: 'meta.total')->freeze('/sdk/sdk.php');
        $headers = Pagination::offset()->totalResultsHeader('X-Total')->freeze('/sdk/sdk.php');
        $pages = Pagination::page()->currentPageHeader('X-Page')->totalPagesHeader('X-Pages')->freeze('/sdk/sdk.php');

        $this->assertSame(PaginationStrategy::Offset, $body->strategy);
        $this->assertSame(['offset' => 'skip', 'limit' => 'take'], $body->parameters);
        $this->assertSame(['totalResults' => ['path' => ['meta', 'total']]], $body->fields);
        $this->assertNull($body->perPageLimit);
        $this->assertSame(['totalResults' => ['header' => 'X-Total']], $headers->fields);
        $this->assertSame(['currentPage' => ['header' => 'X-Page'], 'totalPages' => ['header' => 'X-Pages']], $pages->fields);
        $this->assertSame([], Pagination::page()->freeze('/sdk/sdk.php')->fields);
    }

    public function testBodyRelationIdentityPreservesLiteralPathsAndRelationCase(): void
    {
        $configuration = Pagination::linkRelations(
            items: 'items',
            links: ['page.links'],
            pageParameter: null,
            perPageParameter: null,
            nextRelation: 'Continue',
            lastRelation: 'Finish',
        )->freeze('/sdk.php');

        $this->assertSame(PaginationStrategy::Links, $configuration->strategy);
        $this->assertSame([], $configuration->parameters);
        $this->assertSame(['links' => ['path' => ['page.links']]], $configuration->fields);
        $this->assertSame('Continue', $configuration->nextRelation);
        $this->assertSame('Finish', $configuration->lastRelation);
        $this->assertNotSame($configuration->key(), Pagination::linkRelations(
            items: 'items',
            links: ['page.links'],
            pageParameter: null,
            perPageParameter: null,
            nextRelation: 'continue',
            lastRelation: 'Finish',
        )->freeze('/sdk.php')->key());
    }

    #[DataProvider('invalidPagination')]
    public function testInvalidPoliciesFailBeforeReadingSourceDocuments(Pagination $pagination, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage('/sdk/sdk.php');

        $pagination->freeze('/sdk/sdk.php');
    }

    /**
     * Supply contradictory strategies and invalid values or field paths.
     */
    public static function invalidPagination(): iterable
    {
        yield 'duplicate parameters' => [Pagination::page(pageParameter: 'page', perPageParameter: 'page'), 'nonempty and distinct'];
        yield 'empty parameter' => [Pagination::cursor(cursorParameter: '', nextCursor: 'next'), 'nonempty and distinct'];
        yield 'negative first page' => [Pagination::page(firstPage: -1), 'nonnegative first page'];
        yield 'zero limit' => [Pagination::offset()->perPageLimit(0), 'positive page size'];
        yield 'empty non-success' => [Pagination::linkHeader()->emptyOn(304), 'successful 2xx'];
        yield 'empty interim' => [Pagination::linkHeader()->emptyOn(199), 'successful 2xx'];
        yield 'unmapped limit' => [Pagination::page(perPageParameter: null)->perPageLimit(20), 'requires a per-page or limit parameter'];
        yield 'wrong strategy field' => [Pagination::offset()->totalPagesHeader('X-Pages'), 'does not apply'];
        yield 'invalid header' => [Pagination::page()->totalPagesHeader("X-Pages\r\n"), 'Invalid pagination header'];
        yield 'invalid item path' => [Pagination::page(items: ['key' => 'items']), 'list of literal segments'];
        yield 'invalid count path' => [Pagination::page(totalPages: [false]), 'integers or strings'];
        yield 'missing next cursor' => [Pagination::cursor(), 'requires a [nextCursor]'];
        yield 'missing next link' => [Pagination::links(), 'requires a [nextLink]'];
        yield 'unused current page' => [Pagination::page(currentPage: 'page'), 'requires a total-pages field'];
        yield 'wrong terminal strategy' => [Pagination::page()->stopWhen(null), 'apply only to cursors'];
        yield 'wrong absence strategy' => [Pagination::linkHeader()->stopWhenMissing(false), 'apply only to cursors'];
        yield 'nonfinite terminal value' => [Pagination::cursor(nextCursor: 'next')->stopWhen(INF), 'must be finite'];
        yield 'duplicate relations' => [Pagination::linkHeader(nextRelation: 'next', lastRelation: 'NEXT'), 'must be distinct'];
        yield 'empty relation' => [Pagination::linkHeader(nextRelation: ''), 'must be distinct'];
        yield 'whitespace relation' => [Pagination::linkHeader(nextRelation: 'next page'), 'without whitespace'];
        yield 'duplicate body relations' => [Pagination::linkRelations(nextRelation: 'more', lastRelation: 'more'), 'must be distinct'];
        yield 'body relation with header override' => [Pagination::linkRelations()->nextLinkHeader('X-Next'), 'cannot be combined with nextLink or lastLink fields'];
        yield 'body relation with terminal values' => [Pagination::linkRelations()->stopWhen(''), 'apply only to cursors'];
        yield 'page relation with counts' => [Pagination::page(links: 'links', totalPages: 'total_pages'), 'cannot be combined with page-count fields'];
        yield 'empty page relation' => [Pagination::page(links: 'links', nextRelation: ''), 'must be nonempty'];
    }
}
