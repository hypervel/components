<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources;

use Hypervel\Http\Resources\Attributes\Collects;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Pagination\AbstractCursorPaginator;
use Hypervel\Pagination\AbstractPaginator;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use LogicException;
use ReflectionClass;
use ReflectionException;
use Traversable;

use function array_key_exists;
use function class_exists;
use function get_class;
use function is_a;
use function is_array;
use function str_ends_with;

trait CollectsResources
{
    /**
     * The cached Collects attribute values.
     *
     * @var array<class-string, class-string|false>
     */
    protected static array $cachedCollectsAttributes = [];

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

        $this->collection = $collects && ! $resource->first() instanceof $collects
            ? $resource->mapInto($collects)
            : $resource->toBase();

        return ($resource instanceof AbstractPaginator || $resource instanceof AbstractCursorPaginator)
            ? $resource->setCollection($this->collection)
            : $this->collection;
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
        $collects = null;

        if (! array_key_exists(static::class, static::$cachedCollectsAttributes)) {
            $attribute = (new ReflectionClass($this))->getAttributes(Collects::class);

            static::$cachedCollectsAttributes[static::class] = $attribute !== []
                ? $attribute[0]->newInstance()->class
                : false;
        }

        if (static::$cachedCollectsAttributes[static::class]) {
            $collects = static::$cachedCollectsAttributes[static::class];
        } elseif ($this->collects) {
            $collects = $this->collects;
        } elseif (str_ends_with(class_basename($this), 'Collection')
            && (class_exists($class = Str::replaceLast('Collection', '', get_class($this)))
             || class_exists($class = Str::replaceLast('Collection', 'Resource', get_class($this))))) {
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
        return $this->collection->getIterator();
    }
}
