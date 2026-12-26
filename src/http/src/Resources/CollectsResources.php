<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources;

use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Pagination\AbstractCursorPaginator;
use Hypervel\Pagination\AbstractPaginator;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use LogicException;
use ReflectionClass;
use ReflectionException;
use Traversable;

use function class_exists;
use function is_a;
use function is_array;
use function sprintf;
use function str_ends_with;

trait CollectsResources
{
    /**
     * The resource collections checked for the unsupported Collects attribute.
     *
     * @var array<class-string, true>
     */
    protected static array $checkedResourceCollections = [];

    /**
     * Map the given collection resource into its individual resources.
     */
    protected function collectResource(mixed $resource): mixed
    {
        if ($resource instanceof MissingValue) {
            return $resource;
        }

        if (is_array($resource)) {
            $resource = new Collection($resource);
        }

        $collects = $this->collects();

        $collection = $this->collection = $collects && ! $resource->first() instanceof $collects
            ? $resource->mapInto($collects)
            : $resource->toBase();

        return ($resource instanceof AbstractPaginator || $resource instanceof AbstractCursorPaginator)
            ? $resource->setCollection($collection)
            : $collection;
    }

    /**
     * Get the resource that this resource collects.
     *
     * @return null|class-string<JsonResource>
     *
     * @throws LogicException
     */
    protected function collects(): ?string
    {
        if (! isset(static::$checkedResourceCollections[static::class])) {
            if ((new ReflectionClass($this))->getAttributes('Hypervel\Http\Resources\Attributes\Collects') !== []) {
                throw new LogicException(sprintf(
                    'The #[Collects] attribute on [%s] is not supported in Hypervel. Declare the collection\'s $collects property instead.',
                    static::class,
                ));
            }

            static::$checkedResourceCollections[static::class] = true;
        }

        $collects = null;

        if ($this->collects) {
            $collects = $this->collects;
        } elseif (str_ends_with(class_basename($this), 'Collection')
            && (class_exists($class = Str::replaceLast('Collection', '', $this::class))
             || class_exists($class = Str::replaceLast('Collection', 'Resource', $this::class)))) {
            $collects = $class;
        }

        if (! $collects || is_a($collects, JsonResource::class, true)) {
            return $collects;
        }

        throw new LogicException('Resource collections must collect instances of ' . JsonResource::class . '.');
    }

    /**
     * Get the JSON serialization options that should be applied to the resource response.
     *
     * @throws ReflectionException
     */
    public function jsonOptions(): int
    {
        $collects = $this->collects();

        if (! $collects) {
            return 0;
        }

        return (new ReflectionClass($collects))
            ->newInstanceWithoutConstructor()
            ->jsonOptions();
    }

    /**
     * Get an iterator for the resource collection.
     *
     * @return Traversable<array-key, mixed>
     */
    public function getIterator(): Traversable
    {
        // @phpstan-ignore method.nonObject (only a collection of a missing value has no items, and it is never serialized)
        return $this->collection->getIterator();
    }
}
