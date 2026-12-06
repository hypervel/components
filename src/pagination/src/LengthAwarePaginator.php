<?php

declare(strict_types=1);

namespace Hypervel\Pagination;

use ArrayAccess;
use Countable;
use Hypervel\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\View\View;
use Hypervel\Support\Collection;
use IteratorAggregate;
use JsonException;
use JsonSerializable;

use function array_filter;
use function array_merge;
use function ceil;
use function function_exists;
use function is_array;
use function json_encode;
use function max;
use function rtrim;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 * @template-covariant TCollection of Collection = Collection<array-key, mixed>
 *
 * @extends AbstractPaginator<TKey, TValue, TCollection>
 *
 * @implements Arrayable<array<string, mixed>>
 * @implements ArrayAccess<TKey, TValue>
 * @implements IteratorAggregate<TKey, TValue>
 * @implements LengthAwarePaginatorContract<TKey, TValue>
 */
class LengthAwarePaginator extends AbstractPaginator implements Arrayable, ArrayAccess, Countable, IteratorAggregate, Jsonable, JsonSerializable, LengthAwarePaginatorContract
{
    /**
     * The total number of items before slicing.
     */
    protected int $total;

    /**
     * The last available page.
     */
    protected int $lastPage;

    /**
     * Create a new paginator instance.
     *
     * @param null|Arrayable<array<TKey, TValue>>|Collection<TKey, TValue>|iterable<TKey, TValue> $items
     * @param array<string, mixed> $options (path, query, fragment, pageName)
     */
    public function __construct(mixed $items, int $total, int $perPage, ?int $currentPage = null, array $options = [])
    {
        $this->options = $options;

        foreach ($options as $key => $value) {
            $this->{$key} = $value;
        }

        $this->total = $total;
        $this->perPage = $perPage;
        $this->lastPage = max((int) ceil($total / max($this->perPage, 1)), 1);
        $this->path = $this->path !== '/' ? rtrim($this->path, '/') : $this->path;
        $this->currentPage = $this->setCurrentPage($currentPage, $this->pageName);
        $this->items = $items instanceof Collection ? $items : new Collection($items);
    }

    /**
     * Get the current page for the request.
     */
    protected function setCurrentPage(?int $currentPage, string $pageName): int
    {
        $currentPage = $currentPage ?? static::resolveCurrentPage($pageName);

        return $this->isValidPageNumber($currentPage) ? (int) $currentPage : 1;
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
        // Laravel's View contract omits Htmlable, but factory-created views fulfill both contracts.
        /** @var Htmlable&View */
        return static::viewFactory()->make($view ?: static::$defaultView, array_merge($data, [
            'paginator' => $this,
            'elements' => $this->elements(),
        ]));
    }

    /**
     * Get the paginator links as a collection (for JSON responses).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function linkCollection(): Collection
    {
        // Plain loops instead of Laravel's nested collections, since every paginated response builds these.
        $groups = [];
        foreach ($this->elements() as $item) {
            if (! is_array($item)) {
                $groups[] = [['url' => null, 'label' => '...', 'active' => false]];
                continue;
            }

            $links = [];
            foreach ($item as $page => $url) {
                $links[$page] = [
                    'url' => $url,
                    'label' => (string) $page,
                    'page' => $page,
                    'active' => $this->currentPage() === $page,
                ];
            }
            $groups[] = $links;
        }

        /** @var Collection<int, array<string, mixed>> */
        return (new Collection(array_merge(...$groups)))->prepend([
            'url' => $this->previousPageUrl(),
            'label' => function_exists('__') ? __('pagination.previous') : 'Previous',
            'page' => $this->currentPage() > 1 ? $this->currentPage() - 1 : null,
            'active' => false,
        ])->push([
            'url' => $this->nextPageUrl(),
            'label' => function_exists('__') ? __('pagination.next') : 'Next',
            'page' => $this->hasMorePages() ? $this->currentPage() + 1 : null,
            'active' => false,
        ]);
    }

    /**
     * Get the array of elements to pass to the view.
     *
     * @return array<int, mixed>
     */
    protected function elements(): array
    {
        $window = UrlWindow::make($this);

        return array_filter([
            $window['first'],
            is_array($window['slider']) ? '...' : null,
            $window['slider'],
            is_array($window['last']) ? '...' : null,
            $window['last'],
        ]);
    }

    /**
     * Get the total number of items being paginated.
     */
    public function total(): int
    {
        return $this->total;
    }

    /**
     * Determine if there are more items in the data source.
     */
    public function hasMorePages(): bool
    {
        return $this->currentPage() < $this->lastPage();
    }

    /**
     * Get the URL for the next page.
     */
    public function nextPageUrl(): ?string
    {
        if ($this->hasMorePages()) {
            return $this->url($this->currentPage() + 1);
        }

        return null;
    }

    /**
     * Get the last page.
     */
    public function lastPage(): int
    {
        return $this->lastPage;
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'current_page' => $this->currentPage(),
            'current_page_url' => $this->url($this->currentPage()),
            'data' => $this->items->toArray(),
            'first_page_url' => $this->url(1),
            'from' => $this->firstItem(),
            'last_page' => $this->lastPage(),
            'last_page_url' => $this->url($this->lastPage()),
            'links' => $this->linkCollection()->all(),
            'next_page_url' => $this->nextPageUrl(),
            'path' => $this->path(),
            'per_page' => $this->perPage(),
            'prev_page_url' => $this->previousPageUrl(),
            'to' => $this->lastItem(),
            'total' => $this->total(),
        ];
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
