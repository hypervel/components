<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Http\Resources\Exceptions\ResourceClassNotFoundException;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Support\Str;
use ReflectionClass;

use function array_find;
use function class_exists;
use function class_parents;
use function is_string;
use function sprintf;

/**
 * Provides the ability to transform a model to a JSON resource.
 */
trait TransformsToResource
{
    /**
     * The guessed class, false for a miss, or true to ask a custom guesser on every call.
     *
     * @var array<class-string, bool|class-string<JsonResource>>
     */
    protected static array $guessedResources = [];

    /**
     * The resource class named by each class's UseResource attribute, or false when it has none.
     *
     * @var array<class-string, class-string<JsonResource>|false>
     */
    protected static array $resourceAttributes = [];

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

        // A custom guess can depend on the current request, so even a miss cannot be shared across requests.
        $resourceClass = static::$guessedResources[static::class] ??= static::inheritsModelMethods(
            ['guessResourceName'],
            [TransformsToResource::class]
        ) ? self::findGuessedResource() : true;

        if ($resourceClass === true) {
            $resourceClass = self::findGuessedResource();
        }

        if ($resourceClass !== false) {
            return $resourceClass::make($this);
        }

        foreach (class_parents(static::class) as $parentClass) {
            $resourceClass = $this->resolveResourceFromAttribute($parentClass);

            if ($resourceClass !== null && class_exists($resourceClass)) {
                return $resourceClass::make($this);
            }
        }

        throw ResourceClassNotFoundException::forModel($this);
    }

    /**
     * Find the first guessed resource class that exists.
     *
     * @return class-string<JsonResource>|false
     */
    private static function findGuessedResource(): string|false
    {
        // @phpstan-ignore return.type (An existing resource candidate must be a JsonResource class.)
        return array_find(
            static::guessResourceName(),
            static fn (mixed $resourceClass): bool => is_string($resourceClass) && class_exists($resourceClass)
        ) ?? false;
    }

    /**
     * Guess the resource class name for the model.
     *
     * @return array<int, string>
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
        if (! isset(static::$resourceAttributes[$class])) {
            if (! class_exists($class)) {
                return null;
            }

            $attributes = (new ReflectionClass($class))->getAttributes(UseResource::class);

            static::$resourceAttributes[$class] = $attributes !== []
                ? $attributes[0]->newInstance()->class
                : false;
        }

        return static::$resourceAttributes[$class] ?: null;
    }
}
