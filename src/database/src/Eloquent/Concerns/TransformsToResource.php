<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Http\Resources\Exceptions\ResourceClassNotFoundException;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Support\Str;
use ReflectionClass;

use function class_exists;
use function is_string;
use function sprintf;

/**
 * Provides the ability to transform a model to a JSON resource.
 */
trait TransformsToResource
{
    /**
     * Create a new resource object for the given resource.
     *
     * @param null|class-string<JsonResource> $resourceClass
     */
    public function toResource(?string $resourceClass = null): JsonResource
    {
        if ($resourceClass === null) {
            return $this->guessResource();
        }

        return $resourceClass::make($this);
    }

    /**
     * Guess the resource class for the model.
     *
     * @throws ResourceClassNotFoundException
     */
    protected function guessResource(): JsonResource
    {
        $resourceClass = $this->resolveResourceFromAttribute(static::class);

        if ($resourceClass !== null && class_exists($resourceClass)) {
            return $resourceClass::make($this);
        }

        foreach (static::guessResourceName() as $resourceClass) {
            if (is_string($resourceClass) && class_exists($resourceClass)) {
                return $resourceClass::make($this);
            }
        }

        throw ResourceClassNotFoundException::forModel($this);
    }

    /**
     * Guess the resource class name for the model.
     *
     * @return array<int, class-string<JsonResource>>
     */
    public static function guessResourceName(): array
    {
        $modelClass = static::class;

        if (! Str::contains($modelClass, '\Models\\')) {
            return [];
        }

        $relativeNamespace = Str::after($modelClass, '\Models\\');

        $relativeNamespace = Str::contains($relativeNamespace, '\\')
            ? Str::beforeLast($relativeNamespace, '\\' . class_basename($modelClass))
            : '';

        $potentialResource = sprintf(
            '%s\Http\Resources\%s%s',
            Str::before($modelClass, '\Models'),
            $relativeNamespace !== '' ? $relativeNamespace . '\\' : '',
            class_basename($modelClass)
        );

        return [$potentialResource . 'Resource', $potentialResource];
    }

    /**
     * Get the resource class from the UseResource attribute.
     *
     * @param class-string $class
     * @return null|class-string<JsonResource>
     */
    protected function resolveResourceFromAttribute(string $class): ?string
    {
        if (! class_exists($class)) {
            return null;
        }

        $attributes = (new ReflectionClass($class))->getAttributes(UseResource::class);

        return $attributes !== []
            ? $attributes[0]->newInstance()->class
            : null;
    }
}
