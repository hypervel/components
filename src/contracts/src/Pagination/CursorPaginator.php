<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Pagination;

use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Pagination\Cursor;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 */
interface CursorPaginator
{
    /**
     * Get the URL for a given cursor.
     */
    public function url(?Cursor $cursor): string;

    /**
     * Add a set of query string values to the paginator.
     *
     * @param null|array<array-key, mixed>|int|string $key
     * @param null|array<array-key, mixed>|bool|float|int|string $value
     * @return $this
     */
    public function appends(
        array|int|string|null $key,
        array|bool|float|int|string|null $value = null,
    ): static;

    /**
     * Get / set the URL fragment to be appended to URLs.
     *
     * @return ($fragment is null ? null|string : $this)
     */
    public function fragment(?string $fragment = null): static|string|null;

    /**
     * Add all current query string values to the paginator.
     *
     * @return $this
     */
    public function withQueryString(): static;

    /**
     * Get the URL for the previous page, or null.
     */
    public function previousPageUrl(): ?string;

    /**
     * The URL for the next page, or null.
     */
    public function nextPageUrl(): ?string;

    /**
     * Get all of the items being paginated.
     *
     * @return array<TKey, TValue>
     */
    public function items(): array;

    /**
     * Transform each item in the slice of items using a callback.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return $this
     *
     * @phpstan-this-out static<TKey, TMapValue>
     */
    public function through(callable $callback): static;

    /**
     * Get the "cursor" of the previous set of items.
     */
    public function previousCursor(): ?Cursor;

    /**
     * Get the "cursor" of the next set of items.
     */
    public function nextCursor(): ?Cursor;

    /**
     * Determine how many items are being shown per page.
     */
    public function perPage(): int;

    /**
     * Get the current cursor being paginated.
     */
    public function cursor(): ?Cursor;

    /**
     * Get the query string variable used to store the cursor.
     */
    public function getCursorName(): string;

    /**
     * Set the query string variable used to store the cursor.
     *
     * @return $this
     */
    public function setCursorName(string $name): static;

    /**
     * Determine if there are enough items to split into multiple pages.
     */
    public function hasPages(): bool;

    /**
     * Determine if there are more items in the data source.
     */
    public function hasMorePages(): bool;

    /**
     * Determine if the paginator is on the first page.
     */
    public function onFirstPage(): bool;

    /**
     * Determine if the paginator is on the last page.
     */
    public function onLastPage(): bool;

    /**
     * Set the base path to assign to all URLs.
     *
     * @return $this
     */
    public function withPath(string $path): static;

    /**
     * Get the base path for paginator generated URLs.
     */
    public function path(): ?string;

    /**
     * Get the paginator options.
     *
     * @return array<string, mixed>
     */
    public function getOptions(): array;

    /**
     * Determine if the list of items is empty or not.
     */
    public function isEmpty(): bool;

    /**
     * Determine if the list of items is not empty.
     */
    public function isNotEmpty(): bool;

    /**
     * Render the paginator using the given view.
     *
     * @param array<string, mixed> $data
     */
    public function links(?string $view = null, array $data = []): Htmlable;

    /**
     * Render the paginator using a given view.
     *
     * @param array<string, mixed> $data
     */
    public function render(?string $view = null, array $data = []): Htmlable;
}
