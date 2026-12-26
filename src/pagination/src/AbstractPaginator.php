<?php

declare(strict_types=1);

namespace Hypervel\Pagination;

use ArrayIterator;
use Closure;
use Hypervel\Contracts\Support\CanBeEscapedWhenCastToString;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Tappable;
use Hypervel\Support\Traits\TransformsToResourceCollection;
use Stringable;
use Traversable;

use function array_key_exists;
use function array_replace;
use function call_user_func;
use function count;
use function is_array;
use function is_null;
use function range;
use function rawurlencode;
use function str_contains;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 * @template-covariant TCollection of Collection = Collection<array-key, mixed> the stored collection, kept as given
 *
 * @mixin Collection<TKey, TValue>
 */
abstract class AbstractPaginator implements CanBeEscapedWhenCastToString, Htmlable, Stringable
{
    use ForwardsCalls;
    use Tappable;
    use TransformsToResourceCollection;

    /**
     * Render the paginator using the given view.
     *
     * @param array<string, mixed> $data
     */
    abstract public function render(?string $view = null, array $data = []): Htmlable;

    /**
     * Determine if there are more items in the data source.
     */
    abstract public function hasMorePages(): bool;

    /**
     * All of the items being paginated.
     *
     * @var Collection<TKey, TValue>
     */
    protected Collection $items;

    /**
     * The number of items to be shown per page.
     */
    protected int $perPage;

    /**
     * The current page being "viewed".
     */
    protected int $currentPage;

    /**
     * The base path to assign to all URLs.
     */
    protected string $path = '/';

    /**
     * The query parameters to add to all URLs.
     *
     * @var array<array-key, mixed>
     */
    protected array $query = [];

    /**
     * The URL fragment to add to all URLs.
     */
    protected ?string $fragment = null;

    /**
     * The query string variable used to store the page.
     */
    protected string $pageName = 'page';

    /**
     * Indicates that the paginator's string representation should be escaped when __toString is invoked.
     */
    protected bool $escapeWhenCastingToString = false;

    /**
     * The number of links to display on each side of current page link.
     */
    public int $onEachSide = 3;

    /**
     * The paginator options.
     *
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * The current path resolver callback.
     */
    protected static ?Closure $currentPathResolver = null;

    /**
     * The current page resolver callback.
     */
    protected static ?Closure $currentPageResolver = null;

    /**
     * The query string resolver callback.
     */
    protected static ?Closure $queryStringResolver = null;

    /**
     * The view factory resolver callback.
     */
    protected static ?Closure $viewFactoryResolver = null;

    /**
     * The default pagination view name.
     */
    protected const string DEFAULT_VIEW = 'pagination::tailwind';

    /**
     * The default simple pagination view name.
     */
    protected const string DEFAULT_SIMPLE_VIEW = 'pagination::simple-tailwind';

    /**
     * The default pagination view.
     */
    public static string $defaultView = self::DEFAULT_VIEW;

    /**
     * The default "simple" pagination view.
     */
    public static string $defaultSimpleView = self::DEFAULT_SIMPLE_VIEW;

    /**
     * Determine if the given value is a valid page number.
     */
    protected function isValidPageNumber(int $page): bool
    {
        return $page >= 1;
    }

    /**
     * Get the URL for the previous page.
     */
    public function previousPageUrl(): ?string
    {
        if ($this->currentPage() > 1) {
            return $this->url($this->currentPage() - 1);
        }

        return null;
    }

    /**
     * Create a range of pagination URLs.
     *
     * @return array<int, string>
     */
    public function getUrlRange(int $start, int $end): array
    {
        $urls = [];

        // A supplied page key must keep its position. Subclasses may also customize each URL.
        if ((static::class !== LengthAwarePaginator::class && static::class !== Paginator::class)
            || array_key_exists($this->pageName, $this->query)) {
            foreach (range($start, $end) as $page) {
                $urls[$page] = $this->url($page);
            }

            return $urls;
        }

        $query = $this->query === [] ? '' : Arr::query($this->query);
        $prefix = $this->urlPrefix() . ($query === '' ? '' : $query . '&') . rawurlencode($this->pageName) . '=';
        $fragment = $this->buildFragment();

        foreach (range($start, $end) as $page) {
            $urls[$page] = $prefix . ($page <= 0 ? 1 : $page) . $fragment;
        }

        return $urls;
    }

    /**
     * Get the URL for a given page number.
     */
    public function url(int $page): string
    {
        if ($page <= 0) {
            $page = 1;
        }

        // If we have any extra query string key / value pairs that need to be added
        // onto the URL, we will put them in query string form and then attach it
        // to the URL. This allows for extra information like sortings storage.
        $query = $this->query === []
            ? rawurlencode($this->pageName) . '=' . $page
            : Arr::query(array_replace($this->query, [$this->pageName => $page]));

        return $this->urlPrefix() . $query . $this->buildFragment();
    }

    /**
     * Get the path and query separator for a page URL.
     */
    private function urlPrefix(): string
    {
        $path = $this->path();

        // @phpstan-ignore argument.type (a paginator's path is a string)
        return $path . (str_contains($path, '?') ? '&' : '?');
    }

    /**
     * Get / set the URL fragment to be appended to URLs.
     *
     * @return ($fragment is null ? null|string : $this)
     */
    public function fragment(?string $fragment = null): static|string|null
    {
        if (is_null($fragment)) {
            return $this->fragment;
        }

        $this->fragment = $fragment;

        return $this;
    }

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
    ): static {
        if (is_null($key)) {
            return $this;
        }

        if (is_array($key)) {
            return $this->appendArray($key);
        }

        return $this->addQuery($key, $value);
    }

    /**
     * Add an array of query string values.
     *
     * @param array<array-key, mixed> $keys
     * @return $this
     */
    protected function appendArray(array $keys): static
    {
        foreach ($keys as $key => $value) {
            $this->addQuery($key, $value);
        }

        return $this;
    }

    /**
     * Add all current query string values to the paginator.
     *
     * @return $this
     */
    public function withQueryString(): static
    {
        if (isset(static::$queryStringResolver)) {
            return $this->appends(call_user_func(static::$queryStringResolver));
        }

        return $this;
    }

    /**
     * Add a query string value to the paginator.
     *
     * @return $this
     */
    protected function addQuery(int|string $key, mixed $value): static
    {
        if ((string) $key !== $this->pageName) {
            $this->query[$key] = $value;
        }

        return $this;
    }

    /**
     * Build the full fragment portion of a URL.
     */
    protected function buildFragment(): string
    {
        return $this->fragment !== null && $this->fragment !== '' ? '#' . $this->fragment : '';
    }

    /**
     * Load a set of relationships onto the mixed relationship collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param array<array-key, array<array-key, array|(callable(Relation<*, *, *>): mixed)|string>|string> $relations
     * @phpstan-param morph-eager-loads<TRelations> $relations
     * @return $this
     */
    public function loadMorph(string $relation, array $relations): static
    {
        /* @phpstan-ignore method.notFound (loadMorph exists on Eloquent Collection, not base Collection) */
        $this->getCollection()->loadMorph($relation, $relations);

        return $this;
    }

    /**
     * Load a set of relationship counts onto the mixed relationship collection.
     *
     * @phpstan-template TRelations of array
     *
     * @param array<array-key, array<array-key, array{}|(callable(Builder<*>): mixed)|string>|string> $relations
     * @phpstan-param morph-aggregates<TRelations> $relations
     * @return $this
     */
    public function loadMorphCount(string $relation, array $relations): static
    {
        /* @phpstan-ignore method.notFound (loadMorphCount exists on Eloquent Collection, not base Collection) */
        $this->getCollection()->loadMorphCount($relation, $relations);

        return $this;
    }

    /**
     * Get the slice of items being paginated.
     *
     * @return array<TKey, TValue>
     */
    public function items(): array
    {
        return $this->items->all();
    }

    /**
     * Get the number of the first item in the slice.
     */
    public function firstItem(): ?int
    {
        return count($this->items) > 0 ? ($this->currentPage - 1) * $this->perPage + 1 : null;
    }

    /**
     * Get the number of the last item in the slice.
     */
    public function lastItem(): ?int
    {
        return count($this->items) > 0 ? $this->firstItem() + $this->count() - 1 : null;
    }

    /**
     * Transform each item in the slice of items using a callback.
     *
     * @template TMapValue
     *
     * @param callable(TValue, TKey): TMapValue $callback
     * @return $this
     *
     * @phpstan-this-out static<TKey, TMapValue, Collection<TKey, TMapValue>>
     */
    public function through(callable $callback): static
    {
        $this->items->transform($callback);

        return $this;
    }

    /**
     * Get the number of items shown per page.
     */
    public function perPage(): int
    {
        return $this->perPage;
    }

    /**
     * Determine if there are enough items to split into multiple pages.
     */
    public function hasPages(): bool
    {
        return $this->currentPage() !== 1 || $this->hasMorePages();
    }

    /**
     * Determine if the paginator is on the first page.
     */
    public function onFirstPage(): bool
    {
        return $this->currentPage() <= 1;
    }

    /**
     * Determine if the paginator is on the last page.
     */
    public function onLastPage(): bool
    {
        return ! $this->hasMorePages();
    }

    /**
     * Get the current page.
     */
    public function currentPage(): int
    {
        return $this->currentPage;
    }

    /**
     * Get the query string variable used to store the page.
     */
    public function getPageName(): string
    {
        return $this->pageName;
    }

    /**
     * Set the query string variable used to store the page.
     *
     * @return $this
     */
    public function setPageName(string $name): static
    {
        $this->pageName = $name;

        return $this;
    }

    /**
     * Set the base path to assign to all URLs.
     *
     * @return $this
     */
    public function withPath(string $path): static
    {
        return $this->setPath($path);
    }

    /**
     * Set the base path to assign to all URLs.
     *
     * @return $this
     */
    public function setPath(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    /**
     * Set the number of links to display on each side of current page link.
     *
     * @return $this
     */
    public function onEachSide(int $count): static
    {
        $this->onEachSide = $count;

        return $this;
    }

    /**
     * Get the base path for paginator generated URLs.
     */
    public function path(): ?string
    {
        return $this->path;
    }

    /**
     * Resolve the current request path or return the default value.
     */
    public static function resolveCurrentPath(string $default = '/'): string
    {
        if (isset(static::$currentPathResolver)) {
            return call_user_func(static::$currentPathResolver);
        }

        return $default;
    }

    /**
     * Set the current request path resolver callback.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every subsequent paginator's path lookup.
     */
    #[BootOnly]
    public static function currentPathResolver(Closure $resolver): void
    {
        static::$currentPathResolver = $resolver;
    }

    /**
     * Resolve the current page or return the default value.
     */
    public static function resolveCurrentPage(string $pageName = 'page', int $default = 1): int
    {
        if (isset(static::$currentPageResolver)) {
            return (int) call_user_func(static::$currentPageResolver, $pageName);
        }

        return $default;
    }

    /**
     * Set the current page resolver callback.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every subsequent paginator's page lookup.
     */
    #[BootOnly]
    public static function currentPageResolver(Closure $resolver): void
    {
        static::$currentPageResolver = $resolver;
    }

    /**
     * Resolve the query string or return the default value.
     *
     * @param null|array<array-key, mixed>|string $default
     * @return null|array<array-key, mixed>|string
     */
    public static function resolveQueryString(string|array|null $default = null): string|array|null
    {
        if (isset(static::$queryStringResolver)) {
            return (static::$queryStringResolver)();
        }

        return $default;
    }

    /**
     * Set with query string resolver callback.
     *
     * The resolver persists in a static property for the worker lifetime and
     * runs on every subsequent paginator's query-string lookup.
     */
    #[BootOnly]
    public static function queryStringResolver(Closure $resolver): void
    {
        static::$queryStringResolver = $resolver;
    }

    /**
     * Get an instance of the view factory from the resolver.
     */
    public static function viewFactory(): Factory
    {
        // @phpstan-ignore argument.type (the pagination service provider sets the view factory resolver)
        return call_user_func(static::$viewFactoryResolver);
    }

    /**
     * Set the view factory resolver callback.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every subsequent paginator render.
     */
    #[BootOnly]
    public static function viewFactoryResolver(Closure $resolver): void
    {
        static::$viewFactoryResolver = $resolver;
    }

    /**
     * Set the default pagination view.
     *
     * The view name persists in a static property for the worker lifetime
     * and applies to every subsequent paginator render.
     */
    #[BootOnly]
    public static function defaultView(string $view): void
    {
        static::$defaultView = $view;
    }

    /**
     * Set the default "simple" pagination view.
     *
     * The view name persists in a static property for the worker lifetime
     * and applies to every subsequent simple-paginator render.
     */
    #[BootOnly]
    public static function defaultSimpleView(string $view): void
    {
        static::$defaultSimpleView = $view;
    }

    /**
     * Indicate that Tailwind styling should be used for generated links.
     *
     * Sets the default view names in static properties for the worker
     * lifetime; applies to every subsequent paginator render.
     */
    #[BootOnly]
    public static function useTailwind(): void
    {
        static::defaultView(self::DEFAULT_VIEW);
        static::defaultSimpleView(self::DEFAULT_SIMPLE_VIEW);
    }

    // Hypervel ships only Tailwind pagination views, so Bootstrap selectors are intentionally omitted.

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushResolvedResources();
        static::$currentPathResolver = null;
        static::$currentPageResolver = null;
        static::$queryStringResolver = null;
        static::$viewFactoryResolver = null;
        static::$defaultView = self::DEFAULT_VIEW;
        static::$defaultSimpleView = self::DEFAULT_SIMPLE_VIEW;
    }

    /**
     * Get an iterator for the items.
     *
     * @return ArrayIterator<TKey, TValue>
     */
    public function getIterator(): Traversable
    {
        return $this->items->getIterator();
    }

    /**
     * Determine if the list of items is empty.
     */
    public function isEmpty(): bool
    {
        return $this->items->isEmpty();
    }

    /**
     * Determine if the list of items is not empty.
     */
    public function isNotEmpty(): bool
    {
        return $this->items->isNotEmpty();
    }

    /**
     * Get the number of items for the current page.
     *
     * @return int<0, max>
     */
    public function count(): int
    {
        return $this->items->count();
    }

    /**
     * Get the paginator's underlying collection.
     *
     * @return Collection<TKey, TValue>&TCollection
     */
    public function getCollection(): Collection
    {
        // @phpstan-ignore return.type (the items are the collection type the paginator was given)
        return $this->items;
    }

    /**
     * Set the paginator's underlying collection.
     *
     * @template TSetKey of array-key
     * @template TSetValue
     * @template TSetCollection of Collection
     *
     * @param Collection<TSetKey, TSetValue>&TSetCollection $collection
     * @return $this
     *
     * @phpstan-this-out static<TSetKey, TSetValue, TSetCollection>
     */
    public function setCollection(Collection $collection): static
    {
        // @phpstan-ignore assign.propertyType (the items are the collection type the paginator was given)
        $this->items = $collection;

        return $this;
    }

    /**
     * Get the paginator options.
     *
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * Determine if the given item exists.
     *
     * @param TKey $offset
     */
    public function offsetExists($offset): bool
    {
        return $this->items->has($offset);
    }

    /**
     * Get the item at the given offset.
     *
     * @param TKey $offset
     * @return null|TValue
     */
    public function offsetGet($offset): mixed
    {
        return $this->items->get($offset);
    }

    /**
     * Set the item at the given offset.
     *
     * @param null|TKey $offset
     * @param TValue $value
     */
    public function offsetSet($offset, $value): void
    {
        $this->items->put($offset, $value);
    }

    /**
     * Unset the item at the given key.
     *
     * @param TKey $offset
     */
    public function offsetUnset($offset): void
    {
        $this->items->forget($offset);
    }

    /**
     * Render the contents of the paginator to HTML.
     */
    public function toHtml(): string
    {
        $rendered = $this->render();

        return $rendered instanceof Stringable
            ? (string) $rendered
            : $rendered->toHtml();
    }

    /**
     * Make dynamic calls into the collection.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->getCollection(), $method, $parameters);
    }

    /**
     * Render the contents of the paginator when casting to a string.
     */
    public function __toString(): string
    {
        $rendered = $this->render();
        $renderedString = $rendered instanceof Stringable
            ? (string) $rendered
            : $rendered->toHtml();

        return $this->escapeWhenCastingToString
            ? e($renderedString)
            : $renderedString;
    }

    /**
     * Indicate that the paginator's string representation should be escaped when __toString is invoked.
     *
     * @return $this
     */
    public function escapeWhenCastingToString(bool $escape = true): static
    {
        $this->escapeWhenCastingToString = $escape;

        return $this;
    }
}
