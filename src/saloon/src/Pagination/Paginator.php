<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Pagination;

use Countable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Saloon\Exceptions\PoolException;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\MapPaginatedResponseItems;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Pagination\Exceptions\PaginationException;
use Hypervel\Support\LazyCollection;
use InvalidArgumentException;
use Iterator;
use LogicException;
use Throwable;

use function array_key_first;
use function array_unique;
use function count;
use function hash;
use function in_array;
use function min;
use function sprintf;

/**
 * @template TItem
 * @implements Iterator<int, Response<mixed>>
 */
abstract class Paginator implements Countable, Iterator
{
    /**
     * The page number applied to the next request.
     */
    protected int $pageNumber = 1;

    /**
     * The zero-based iterator position.
     */
    protected int $currentPage = 0;

    /**
     * The first page number requested after rewind.
     */
    protected int $startPage = 1;

    /**
     * The optional maximum number of pages to request.
     */
    protected ?int $maxPages = null;

    /**
     * The optional result limit per page.
     */
    protected ?int $perPageLimit = null;

    /**
     * The current response.
     *
     * @var null|Response<mixed>
     */
    protected ?Response $currentResponse = null;

    /**
     * Whether the current page has been fetched and mapped.
     */
    protected bool $currentPageLoaded = false;

    /**
     * The items mapped from the final current response.
     *
     * @var array<array-key, TItem>
     */
    protected array $currentPageItems = [];

    /**
     * The total number of mapped results processed.
     */
    protected int $totalResults = 0;

    /**
     * Whether repeated response bodies should stop iteration.
     */
    protected bool $detectInfiniteLoop = true;

    /**
     * Whether page checksums include the provider's continuation, so a repeated checksum repeats an earlier request.
     */
    protected bool $checksumIncludesContinuation = false;

    /**
     * Whether the paginator is currently preparing pooled pages.
     */
    protected bool $pooling = false;

    /**
     * The latest response checksums, including continuation where available.
     *
     * @var array<int, string>
     */
    protected array $lastFiveBodyChecksums = [];

    /**
     * Create a paginator.
     *
     * @param Connector<mixed> $connector
     * @param Request<mixed> $request
     */
    public function __construct(
        protected Connector $connector,
        protected Request $request,
    ) {
        if (! $request instanceof Paginatable) {
            throw new InvalidArgumentException(sprintf(
                'The request must implement [%s] to be used with a paginator.',
                Paginatable::class,
            ));
        }

        $this->request = clone $request;
        $this->request->middleware()
            ->onResponse(static fn (Response $response): Response => $response->throw());
    }

    /**
     * Get the response for the current page.
     *
     * @return Response<mixed>
     */
    public function current(): Response
    {
        if ($this->currentPageLoaded && $this->currentResponse !== null) {
            return $this->currentResponse;
        }

        $request = $this->applyPagination(clone $this->request);

        $response = $this->connector->send($request);

        // Mapping may decode pagination controls that the checksum can then reuse.
        $items = $this->pageItems($response);

        // Checked here instead of in request middleware, where the callback would keep the paginator alive through
        // its own request and every response.
        if ($this->detectInfiniteLoop && ! $this->pooling) {
            $checksum = $this->getPageChecksum($response);
            $earlierChecksums = $this->lastFiveBodyChecksums;

            // Retrying a failed load replaces its checksum instead of adding another page.
            unset($earlierChecksums[$this->currentPage]);

            if ($this->checksumIncludesContinuation && in_array($checksum, $earlierChecksums, true)) {
                throw new PaginationException(
                    'Potential infinite loop detected! A page repeated an earlier page and its continuation. You can use the $detectInfiniteLoop property on your paginator to disable this check.',
                );
            }

            $this->lastFiveBodyChecksums[$this->currentPage] = $checksum;

            if (count($this->lastFiveBodyChecksums) >= 5) {
                if (count(array_unique($this->lastFiveBodyChecksums)) === 1) {
                    throw new PaginationException(
                        'Potential infinite loop detected! The last 5 pages were identical. You can use the $detectInfiniteLoop property on your paginator to disable this check.',
                    );
                }

                unset($this->lastFiveBodyChecksums[array_key_first($this->lastFiveBodyChecksums)]);
            }
        }

        // Keep the preceding response until mapping and loop detection succeed so a failed load retries the same page.
        $this->currentPageItems = $items;
        $this->currentResponse = $response;
        $this->totalResults += count($this->currentPageItems);
        $this->currentPageLoaded = true;

        return $this->currentResponse;
    }

    /**
     * Move to the next page.
     */
    public function next(): void
    {
        $this->currentPageLoaded = false;
        $this->currentPageItems = [];
        ++$this->pageNumber;
        ++$this->currentPage;
    }

    /**
     * Get the current iterator key.
     */
    public function key(): int
    {
        return $this->currentPage;
    }

    /**
     * Determine if another page should be requested.
     */
    public function valid(): bool
    {
        if ($this->maxPages !== null && $this->currentPage >= $this->maxPages) {
            return false;
        }

        return $this->currentResponse === null || ! $this->isLastPage($this->currentResponse);
    }

    /**
     * Reset all iterator state.
     */
    public function rewind(): void
    {
        $this->pageNumber = $this->startPage;
        $this->currentPage = 0;
        $this->currentResponse = null;
        $this->currentPageLoaded = false;
        $this->currentPageItems = [];
        $this->totalResults = 0;
        $this->lastFiveBodyChecksums = [];
        $this->onRewind();
    }

    /**
     * Process extra state when the paginator rewinds.
     */
    protected function onRewind(): void
    {
    }

    /**
     * Iterate over every response item.
     *
     * @return iterable<int, TItem>
     */
    public function items(): iterable
    {
        foreach ($this as $response) {
            foreach ($this->currentPageItems as $item) {
                yield $item;
            }
        }
    }

    /**
     * Create a lazy collection from page responses or response items.
     *
     * @return ($throughItems is true ? LazyCollection<int, TItem> : LazyCollection<int, Response<mixed>>)
     */
    public function collect(bool $throughItems = true): LazyCollection
    {
        return LazyCollection::make(function () use ($throughItems): iterable {
            return $throughItems ? yield from $this->items() : yield from $this;
        });
    }

    /**
     * Send every page through a bounded coroutine pool.
     *
     * @param null|callable(Response<mixed>, int): void $responseHandler
     * @param null|callable(Throwable, int): void $exceptionHandler
     * @return array<int, Response<mixed>>
     */
    public function pool(
        int $concurrency = 5,
        ?callable $responseHandler = null,
        ?callable $exceptionHandler = null,
    ): array {
        $this->rewind();

        if ($this->maxPages !== null && $this->maxPages <= 0) {
            return [];
        }

        $this->pooling = true;

        try {
            $firstKey = $this->key();
            $firstResponse = $this->current();
            $this->currentPageItems = [];
            $totalPages = $this->getTotalPages($firstResponse);
            $lastPage = $this->maxPages === null
                ? $totalPages
                : min($totalPages, $this->startPage + $this->maxPages - 1);
            $initialCallbackFailure = null;

            if ($responseHandler !== null) {
                try {
                    $responseHandler($firstResponse, $firstKey);
                } catch (Throwable $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $initialCallbackFailure = $exception;
                }
            }

            $remainingPool = $this->connector->pool(
                $this->remainingRequests($lastPage),
                $concurrency,
                function (Response $response, int $key) use ($responseHandler): void {
                    $this->totalResults += count($this->pageItems($response));

                    if ($responseHandler !== null) {
                        $responseHandler($response, $key);
                    }
                },
                $exceptionHandler,
            );

            try {
                $responses = [$firstKey => $firstResponse] + $remainingPool->send();
            } catch (PoolException $exception) {
                throw new PoolException(
                    $exception->orchestrationFailure(),
                    $exception->failures(),
                    $initialCallbackFailure === null
                        ? $exception->callbackFailures()
                        : [$firstKey => $initialCallbackFailure] + $exception->callbackFailures(),
                    [$firstKey => $firstResponse] + $exception->responses(),
                );
            }

            if ($initialCallbackFailure !== null) {
                throw new PoolException(
                    null,
                    [],
                    [$firstKey => $initialCallbackFailure],
                    $responses,
                );
            }

            return $responses;
        } finally {
            $this->pooling = false;
        }
    }

    /**
     * Get the total number of processed results.
     */
    public function totalResults(): int
    {
        return $this->totalResults;
    }

    /**
     * Set the maximum number of pages to request.
     *
     * @return $this
     */
    public function maxPages(?int $maxPages): static
    {
        $this->maxPages = $maxPages;

        return $this;
    }

    /**
     * Set the number of results requested per page.
     *
     * @return $this
     */
    public function perPageLimit(?int $perPageLimit): static
    {
        $this->perPageLimit = $perPageLimit;

        return $this;
    }

    /**
     * Get the cloned request used by this paginator.
     *
     * @return Request<mixed>
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Get the current zero-based page position.
     */
    public function currentPage(): int
    {
        return $this->currentPage;
    }

    /**
     * Set the first page number requested after rewind.
     *
     * @return $this
     */
    public function startPage(int $startPage): static
    {
        $this->startPage = $startPage;

        return $this;
    }

    /**
     * Count the number of pages yielded by the iterator.
     */
    public function count(): int
    {
        // Counting performs one real request per page. iterator_count() would
        // advance without loading each response through current().
        $count = 0;

        foreach ($this as $ignored) {
            ++$count;
        }

        return $count;
    }

    /**
     * Get the checksum used to detect repeated pages.
     *
     * @param Response<mixed> $response
     */
    protected function getPageChecksum(Response $response): string
    {
        return $this->getBodyChecksum($response);
    }

    /**
     * Get the checksum of the response body.
     *
     * @param Response<mixed> $response
     */
    protected function getBodyChecksum(Response $response): string
    {
        return hash('xxh128', $response->body());
    }

    /**
     * Resolve response items using the request override when present.
     *
     * @param Response<mixed> $response
     * @return array<array-key, TItem>
     */
    protected function pageItems(Response $response): array
    {
        $request = $response->request();

        if ($request instanceof MapPaginatedResponseItems) {
            /** @var MapPaginatedResponseItems<TItem>&Request<mixed> $request */
            return $request->mapPaginatedResponseItems($response);
        }

        return $this->getPageItems($response, $request);
    }

    /**
     * Yield independently addressable page requests after the first page.
     *
     * @return iterable<int, Request<mixed>>
     */
    protected function remainingRequests(int $lastPage): iterable
    {
        for ($page = $this->startPage + 1; $page <= $lastPage; ++$page) {
            $this->pageNumber = $page;

            // Build this request before yielding so a child cannot observe later generator state.
            yield $page - $this->startPage => $this->applyPagination(clone $this->request);
        }
    }

    /**
     * Get the total number of independently addressable pages.
     *
     * @param Response<mixed> $response
     */
    protected function getTotalPages(Response $response): int
    {
        throw new LogicException('Implement [getTotalPages] to use pooled pagination.');
    }

    /**
     * Apply pagination to a cloned request.
     *
     * @param Request<mixed> $request
     * @return Request<mixed>
     */
    abstract protected function applyPagination(Request $request): Request;

    /**
     * Determine if the response is the last page.
     *
     * @param Response<mixed> $response
     */
    abstract protected function isLastPage(Response $response): bool;

    /**
     * Get the items from one page.
     *
     * @param Response<mixed> $response
     * @param Request<mixed> $request
     * @return array<array-key, TItem>
     */
    abstract protected function getPageItems(Response $response, Request $request): array;
}
