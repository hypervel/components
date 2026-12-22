<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Database\Eloquent\Attributes\UseResourceCollection;
use Hypervel\Http\Resources\Exceptions\ResourceClassNotFoundException;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Http\Resources\Json\ResourceCollection;
use LogicException;
use ReflectionClass;
use Throwable;

use function class_exists;
use function class_parents;
use function is_object;
use function method_exists;
use function sprintf;

trait TransformsToResourceCollection
{
    /**
     * The resource class named by each class's UseResource attribute, or false when it has none.
     *
     * @var array<class-string, class-string<JsonResource>|false>
     */
    protected static array $resolvedResourceClasses = [];

    /**
     * The resource collection class named by each class's UseResourceCollection attribute, or false when it has none.
     *
     * @var array<class-string, class-string<ResourceCollection>|false>
     */
    protected static array $resolvedResourceCollectionClasses = [];

    /**
     * Create a new resource collection instance for the given resource.
     *
     * @param null|class-string<JsonResource> $resourceClass
     *
     * @throws Throwable
     */
    public function toResourceCollection(?string $resourceClass = null): ResourceCollection
    {
        if ($resourceClass === null) {
            return $this->guessResourceCollection();
        }

        return $resourceClass::collection($this);
    }

    /**
     * Guess the resource collection for the items.
     *
     * @throws Throwable
     */
    protected function guessResourceCollection(): ResourceCollection
    {
        if ($this->isEmpty()) {
            return new ResourceCollection($this);
        }

        $model = $this->first();

        if (! is_object($model)) {
            throw new LogicException('Resource collection guesser expects the collection to contain objects.');
        }

        $className = $model::class;

        if (! method_exists($className, 'guessResourceName')) {
            throw new LogicException(sprintf('Expected class %s to implement guessResourceName method. Make sure the model uses the TransformsToResource trait.', $className));
        }

        if ($resourceCollection = $this->newResourceCollectionFromAttributes($className)) {
            return $resourceCollection;
        }

        $resourceClasses = $className::guessResourceName();

        foreach ($resourceClasses as $resourceClass) {
            $resourceCollection = $resourceClass . 'Collection';

            if (class_exists($resourceCollection)) {
                /** @var class-string<ResourceCollection> $resourceCollection */
                return new $resourceCollection($this);
            }
        }

        foreach ($resourceClasses as $resourceClass) {
            if (class_exists($resourceClass)) {
                return $resourceClass::collection($this);
            }
        }

        foreach (class_parents($className) as $parentClass) {
            if ($resourceCollection = $this->newResourceCollectionFromAttributes($parentClass)) {
                return $resourceCollection;
            }
        }

        throw ResourceClassNotFoundException::forModel($model);
    }

    /**
     * Create a new resource collection from the attributes declared on the given class.
     *
     * @param class-string $class
     */
    protected function newResourceCollectionFromAttributes(string $class): ?ResourceCollection
    {
        $useResourceCollection = $this->resolveResourceCollectionFromAttribute($class);

        if ($useResourceCollection !== null && class_exists($useResourceCollection)) {
            return new $useResourceCollection($this);
        }

        $useResource = $this->resolveResourceFromAttribute($class);

        if ($useResource !== null && class_exists($useResource)) {
            return $useResource::collection($this);
        }

        return null;
    }

    /**
     * Get the resource class from the class attribute.
     *
     * @param class-string $class
     * @return null|class-string<JsonResource>
     */
    protected function resolveResourceFromAttribute(string $class): ?string
    {
        if (! isset(static::$resolvedResourceClasses[$class])) {
            if (! class_exists($class)) {
                return null;
            }

            $attributes = (new ReflectionClass($class))->getAttributes(UseResource::class);

            static::$resolvedResourceClasses[$class] = $attributes !== []
                ? $attributes[0]->newInstance()->class
                : false;
        }

        return static::$resolvedResourceClasses[$class] ?: null;
    }

    /**
     * Get the resource collection class from the class attribute.
     *
     * @param class-string $class
     * @return null|class-string<ResourceCollection>
     */
    protected function resolveResourceCollectionFromAttribute(string $class): ?string
    {
        if (! isset(static::$resolvedResourceCollectionClasses[$class])) {
            if (! class_exists($class)) {
                return null;
            }

            $attributes = (new ReflectionClass($class))->getAttributes(UseResourceCollection::class);

            static::$resolvedResourceCollectionClasses[$class] = $attributes !== []
                ? $attributes[0]->newInstance()->class
                : false;
        }

        return static::$resolvedResourceCollectionClasses[$class] ?: null;
    }

    /**
     * Flush the cached resource class attribute lookups.
     */
    protected static function flushResolvedResources(): void
    {
        static::$resolvedResourceClasses = [];
        static::$resolvedResourceCollectionClasses = [];
    }
}
