<?php

declare(strict_types=1);

namespace Hypervel\Pagination;

use ArrayAccess;
use ArrayIterator;
use Closure;
use DateTimeInterface;
use Exception;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Tappable;
use Hypervel\Support\Traits\TransformsToResourceCollection;
use Stringable;
use Traversable;

use function array_replace;
use function call_user_func;
use function is_array;
use function is_float;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;

/**
 * @template TKey of array-key
 *
 * @template-covariant TValue
 * @template-covariant TCollection of Collection = Collection<array-key, mixed> the stored collection, kept as given
 *
 * @mixin Collection<TKey, TValue>
 */
abstract class AbstractCursorPaginator implements Htmlable, Stringable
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
     * Indicates whether there are more items in the data source.
     */
    protected bool $hasMore;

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
     * The cursor string variable used to store the page.
     */
    protected string $cursorName = 'cursor';

    /**
     * The current cursor.
     */
    protected ?Cursor $cursor = null;

    /** @var null|array{?Cursor, ?Cursor} */
    private ?array $pageCursors = null;

    /**
     * The paginator parameters for the cursor.
     *
     * @var array<int, string>
     */
    protected array $parameters = [];

    /**
     * The paginator options.
     *
     * @var array<string, mixed>
     */
    protected array $options;

    /**
     * The current cursor resolver callback.
     */
    protected static ?Closure $currentCursorResolver = null;

    /**
     * Get the URL for a given cursor.
     */
    public function url(?Cursor $cursor): string
    {
        return $this->encodedUrl($cursor?->encode());
    }

    /**
     * Build a URL from an already encoded cursor.
     */
    private function encodedUrl(?string $encoded): string
    {
        // If we have any extra query string key / value pairs that need to be added
        // onto the URL, we will put them in query string form and then attach it
        // to the URL. This allows for extra information like sortings storage.
        $parameters = $encoded === null ? [] : [$this->cursorName => $encoded];

        if ($this->query !== []) {
            $parameters = array_replace($this->query, $parameters);
        }

        $path = $this->path();

        // @phpstan-ignore argument.type (a paginator's path is a string)
        return $path . (str_contains($path, '?') ? '&' : '?') . Arr::query($parameters) . $this->buildFragment();
    }

    /**
     * Add cursor metadata to a response without transforming its items again.
     *
     * @internal
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function cursorMetadata(array $data = []): array
    {
        $direct = static::class === CursorPaginator::class;
        $data['path'] = $this->path();
        $data['per_page'] = $this->perPage();

        $next = $this->nextCursor()?->encode();
        $data['next_cursor'] = $next;
        $data['next_page_url'] = $direct ? ($next === null ? null : $this->encodedUrl($next)) : $this->nextPageUrl();

        $previous = $this->previousCursor()?->encode();
        $data['prev_cursor'] = $previous;
        $data['prev_page_url'] = $direct ? ($previous === null ? null : $this->encodedUrl($previous)) : $this->previousPageUrl();

        return $data;
    }

    /**
     * Get the URL for the previous page.
     */
    public function previousPageUrl(): ?string
    {
        if (is_null($previousCursor = $this->previousCursor())) {
            return null;
        }

        return $this->url($previousCursor);
    }

    /**
     * The URL for the next page, or null.
     */
    public function nextPageUrl(): ?string
    {
        if (is_null($nextCursor = $this->nextCursor())) {
            return null;
        }

        return $this->url($nextCursor);
    }

    /**
     * Fix the page boundaries from the rows the page was built with.
     *
     * Items can later be converted or edited in place, which may hide or reformat
     * a cursor key. A page without cursor parameters has no keys to read.
     */
    protected function capturePageCursors(): void
    {
        if ($this->parameters !== []) {
            $this->pageCursors = [$this->previousCursor(), $this->nextCursor()];
        }
    }

    /**
     * Get the "cursor" that points to the previous set of items.
     */
    public function previousCursor(): ?Cursor
    {
        if ($this->pageCursors !== null) {
            return $this->pageCursors[0];
        }

        if (is_null($this->cursor)
            || ($this->cursor->pointsToPreviousItems() && ! $this->hasMore)) {
            return null;
        }

        if ($this->items->isEmpty()) {
            return null;
        }

        return $this->getCursorForItem($this->items->first(), false);
    }

    /**
     * Get the "cursor" that points to the next set of items.
     */
    public function nextCursor(): ?Cursor
    {
        if ($this->pageCursors !== null) {
            return $this->pageCursors[1];
        }

        if ((is_null($this->cursor) && ! $this->hasMore)
            || (! is_null($this->cursor) && $this->cursor->pointsToNextItems() && ! $this->hasMore)) {
            return null;
        }

        if ($this->items->isEmpty()) {
            return null;
        }

        return $this->getCursorForItem($this->items->last(), true);
    }

    /**
     * Get a cursor instance for the given item.
     *
     * @param array<array-key, mixed>|object $item
     */
    public function getCursorForItem(array|object $item, bool $isNext = true): Cursor
    {
        return new Cursor($this->getParametersForItem($item), $isNext);
    }

    /**
     * Get the cursor parameters for a given object.
     *
     * @param array<array-key, mixed>|object $item
     * @return array<array-key, mixed>
     *
     * @throws Exception
     */
    public function getParametersForItem(array|object $item): array
    {
        if ($item instanceof JsonResource) {
            $item = $item->resource;
        }

        $parameters = [];

        foreach ($this->parameters as $parameterName) {
            if ($parameterName === '' || isset($parameters[$parameterName])) {
                continue;
            }

            $parameter = $item instanceof Model ? $this->getPivotParameterForItem($item, $parameterName) : null;

            if ($parameter === null) {
                if ($item instanceof ArrayAccess || is_array($item)) {
                    $value = $item[$parameterName] ?? $item[Str::afterLast($parameterName, '.')] ?? null;
                } elseif (is_object($item)) {
                    $value = $item->{$parameterName} ?? $item->{Str::afterLast($parameterName, '.')} ?? null;
                } else {
                    throw new Exception('Only arrays and objects are supported when cursor paginating items.');
                }

                $parameter = $value instanceof DateTimeInterface
                    ? $this->storedDateParameter($item, $parameterName)
                    : $this->ensureParameterIsPrimitive($value);

                if ($parameter === null) {
                    throw new Exception("Unable to locate a value for the cursor pagination parameter [{$parameterName}].");
                }
            }

            $parameters[$parameterName] = $parameter instanceof Arrayable ? $parameter->toArray() : $parameter;
        }

        return $parameters;
    }

    /**
     * Get the cursor parameter value from a pivot model if applicable.
     *
     * @throws Exception
     */
    protected function getPivotParameterForItem(Model $item, string $parameterName): mixed
    {
        $table = Str::beforeLast($parameterName, '.');

        foreach ($item->getRelations() as $relation) {
            if ($relation instanceof Pivot && $relation->getTable() === $table) {
                $value = $relation->getAttribute(Str::afterLast($parameterName, '.'));

                $parameter = $value instanceof DateTimeInterface
                    ? $this->storedDateParameter($relation, $parameterName)
                    : $this->ensureParameterIsPrimitive($value);

                if ($parameter === null) {
                    throw new Exception("Unable to locate a value for the cursor pagination parameter [{$parameterName}].");
                }

                return $parameter;
            }
        }

        return null;
    }

    /**
     * Get the stored column value of a date order key.
     *
     * The next page compares against what the database holds. A date object
     * cannot say how its column stores it, and converting it to text can lose
     * precision or the offset, so rows would be repeated or skipped.
     *
     * @param array<array-key, mixed>|object $item
     *
     * @throws Exception
     */
    private function storedDateParameter(array|object $item, string $parameterName): string|int|float
    {
        if ($item instanceof Model) {
            $attributes = $item->getAttributes();
            $stored = $attributes[$parameterName] ?? $attributes[Str::afterLast($parameterName, '.')] ?? null;

            if (is_string($stored) || is_int($stored) || is_float($stored)) {
                return $stored;
            }
        }

        throw new Exception(
            "The cursor pagination parameter [{$parameterName}] is a date object with no stored column value. "
            . 'Keep the stored value in each row, or transform the page with through() after it is built.'
        );
    }

    /**
     * Ensure the parameter is a primitive type.
     *
     * This can resolve issues that arise the developer uses a value object for an attribute.
     */
    protected function ensureParameterIsPrimitive(mixed $parameter): mixed
    {
        return is_object($parameter) && method_exists($parameter, '__toString')
            ? (string) $parameter
            : $parameter;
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
        if (! is_null($query = Paginator::resolveQueryString())) {
            return $this->appends($query);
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
        if ((string) $key !== $this->cursorName) {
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
     * Transform each item in the slice of items using a callback.
     *
     * @template TThroughValue
     *
     * @param callable(TValue, TKey): TThroughValue $callback
     * @return $this
     *
     * @phpstan-this-out static<TKey, TThroughValue, Collection<TKey, TThroughValue>>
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
     * Get the current cursor being paginated.
     */
    public function cursor(): ?Cursor
    {
        return $this->cursor;
    }

    /**
     * Get the query string variable used to store the cursor.
     */
    public function getCursorName(): string
    {
        return $this->cursorName;
    }

    /**
     * Set the query string variable used to store the cursor.
     *
     * @return $this
     */
    public function setCursorName(string $name): static
    {
        $this->cursorName = $name;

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
     * Get the base path for paginator generated URLs.
     */
    public function path(): ?string
    {
        return $this->path;
    }

    /**
     * Resolve the current cursor or return the default value.
     */
    public static function resolveCurrentCursor(string $cursorName = 'cursor', ?Cursor $default = null): ?Cursor
    {
        if (isset(static::$currentCursorResolver)) {
            return call_user_func(static::$currentCursorResolver, $cursorName);
        }

        return $default;
    }

    /**
     * Set the current cursor resolver callback.
     *
     * The resolver persists in a static property for the worker lifetime and
     * runs on every subsequent cursor-paginator's cursor lookup.
     */
    #[BootOnly]
    public static function currentCursorResolver(Closure $resolver): void
    {
        static::$currentCursorResolver = $resolver;
    }

    /**
     * Get an instance of the view factory from the resolver.
     */
    public static function viewFactory(): Factory
    {
        return Paginator::viewFactory();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushResolvedResources();
        static::$currentCursorResolver = null;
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
        $this->getCollection()->put($offset, $value);
    }

    /**
     * Unset the item at the given key.
     *
     * @param TKey $offset
     */
    public function offsetUnset($offset): void
    {
        $this->getCollection()->forget($offset);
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

        return $rendered instanceof Stringable
            ? (string) $rendered
            : $rendered->toHtml();
    }
}
