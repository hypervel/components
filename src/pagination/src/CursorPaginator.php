<?php

declare(strict_types=1);

namespace Hypervel\Pagination;

use ArrayAccess;
use Countable;
use Hypervel\Contracts\Pagination\CursorPaginator as PaginatorContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\Collection;
use IteratorAggregate;
use JsonException;
use JsonSerializable;

use function array_merge;
use function is_null;
use function json_encode;
use function rtrim;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 * @template-covariant TCollection of Collection = Collection<array-key, mixed>
 *
 * @extends AbstractCursorPaginator<TKey, TValue, TCollection>
 *
 * @implements Arrayable<array<string, mixed>>
 * @implements ArrayAccess<TKey, TValue>
 * @implements IteratorAggregate<TKey, TValue>
 * @implements PaginatorContract<TKey, TValue>
 */
class CursorPaginator extends AbstractCursorPaginator implements Arrayable, ArrayAccess, Countable, IteratorAggregate, Jsonable, JsonSerializable, PaginatorContract
{
    /**
     * Indicates whether the page was built with any rows, whatever its items are changed to later.
     */
    private bool $builtWithRows;

    /**
     * Create a new paginator instance.
     *
     * The items are renumbered, so their keys do not decide TKey.
     *
     * @param null|Arrayable<array<array-key, TValue>>|Collection<array-key, TValue>|iterable<array-key, TValue> $items
     * @param array<string, mixed> $options (path, query, fragment, cursorName, parameters)
     */
    public function __construct(mixed $items, int $perPage, ?Cursor $cursor = null, array $options = [])
    {
        $this->options = $options;

        foreach ($options as $key => $value) {
            $this->{$key} = $value;
        }

        $this->perPage = $perPage;
        $this->cursor = $cursor;
        $this->path = $this->path !== '/' ? rtrim($this->path, '/') : $this->path;

        $this->setItems($items);
        $this->capturePageCursors();
    }

    /**
     * Set the items for the paginator.
     *
     * @param null|Arrayable<array<array-key, TValue>>|Collection<array-key, TValue>|iterable<array-key, TValue> $items
     */
    protected function setItems(mixed $items): void
    {
        $this->items = $items instanceof Collection ? $items : new Collection($items);

        $this->hasMore = $this->items->count() > $this->perPage;

        $this->items = $this->items->slice(0, $this->perPage);

        $this->builtWithRows = $this->items->isNotEmpty();

        if (! is_null($this->cursor) && $this->cursor->pointsToPreviousItems()) {
            $this->items = $this->items->reverse();
        }

        $this->items = $this->items->values();
    }

    /**
     * Render the paginator using the given view.
     *
     * @param array<string, mixed> $data
     */
    public function links(?string $view = null, array $data = []): Htmlable
    {
        return $this->render($view, $data);
    }

    /**
     * Render the paginator using the given view.
     *
     * @param array<string, mixed> $data
     */
    public function render(?string $view = null, array $data = []): Htmlable
    {
        // @phpstan-ignore argument.type (the application chooses the view at runtime)
        return static::viewFactory()->make($view ?: Paginator::$defaultSimpleView, array_merge($data, [
            'paginator' => $this,
        ]));
    }

    /**
     * Determine if there are more items in the data source.
     */
    public function hasMorePages(): bool
    {
        // A page reached by going back is followed by the row its cursor came from.
        // An empty one has no row to build the link forward from.
        return $this->cursor?->pointsToPreviousItems() === true
            ? $this->builtWithRows
            : $this->hasMore;
    }

    /**
     * Determine if there are enough items to split into multiple pages.
     */
    public function hasPages(): bool
    {
        return ! $this->onFirstPage() || $this->hasMorePages();
    }

    /**
     * Determine if the paginator is on the first page.
     */
    public function onFirstPage(): bool
    {
        return is_null($this->cursor) || ($this->cursor->pointsToPreviousItems() && ! $this->hasMore);
    }

    /**
     * Determine if the paginator is on the last page.
     */
    public function onLastPage(): bool
    {
        return ! $this->hasMorePages();
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->cursorMetadata(['data' => $this->items->toArray()]);
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Convert the object to its JSON representation.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Convert the object to pretty print formatted JSON.
     *
     * @throws JsonException
     */
    public function toPrettyJson(int $options = 0): string
    {
        return $this->toJson(JSON_PRETTY_PRINT | $options);
    }
}
