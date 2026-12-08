<?php

declare(strict_types=1);

namespace Hypervel\Data\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Data\Contracts\BaseData as BaseDataContract;
use Hypervel\Data\CursorPaginatedDataCollection;
use Hypervel\Data\DataCollection;
use Hypervel\Data\PaginatedDataCollection;
use Hypervel\Data\Support\Creation\CreationContext;
use Hypervel\Data\Support\Creation\CreationContextFactory;
use Hypervel\Data\Support\Creation\DataCreator;
use Hypervel\Http\Request;
use Hypervel\Pagination\AbstractCursorPaginator;
use Hypervel\Pagination\AbstractPaginator;
use Hypervel\Support\Collection;
use Hypervel\Support\Enumerable;
use Hypervel\Support\LazyCollection;

use function count;

/**
 * @phpstan-require-implements BaseDataContract
 */
trait BaseData
{
    use RequestCastableData;

    /**
     * Create an optional data object.
     */
    public static function optional(mixed ...$payloads): ?static
    {
        if (count($payloads) === 0) {
            return null;
        }

        foreach ($payloads as $payload) {
            if ($payload !== null) {
                return static::from(...$payloads);
            }
        }

        return null;
    }

    /**
     * Create a data object.
     */
    public static function from(mixed ...$payloads): static
    {
        return static::factory()->from(...$payloads);
    }

    /**
     * Collect data objects.
     */
    public static function collect(mixed $items, ?string $into = null): array|DataCollection|PaginatedDataCollection|CursorPaginatedDataCollection|Enumerable|AbstractPaginator|PaginatorContract|AbstractCursorPaginator|CursorPaginatorContract|LazyCollection|Collection
    {
        return static::factory()->collect($items, $into);
    }

    // REMOVED: Deprecated collection() and Enumerable forwarding; use collect() and toCollection().
    /**
     * Create a fresh data construction factory, optionally with another creation's options.
     */
    public static function factory(?CreationContext $creationContext = null): CreationContextFactory
    {
        /** @var CreationContextFactory<static> $factory */
        $factory = Container::getInstance()
            ->make(DataCreator::class)
            ->factory(static::class, $creationContext);

        return $factory;
    }

    /**
     * Get the class-owned data normalizers.
     */
    public static function normalizers(): array
    {
        return [];
    }

    /**
     * Prepare one normalized payload before its properties are read.
     */
    public static function prepareForPipeline(array $properties): array
    {
        return $properties;
    }

    // REMOVED: Configurable pipelines; use named factories, prepareForPipeline(), and factory hooks.

    /**
     * Create a data object from the current request.
     */
    public static function newInstance(Request $request): static
    {
        return static::from($request);
    }
}
