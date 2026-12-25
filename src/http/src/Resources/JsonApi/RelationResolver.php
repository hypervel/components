<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use InvalidArgumentException;

use function class_exists;
use function is_string;

/**
 * @internal
 */
class RelationResolver
{
    /**
     * The relation resolver.
     *
     * @var Closure(mixed):(null|AnonymousResourceCollection|Collection<array-key, JsonApiResource|Model>|JsonApiResource|Model)
     */
    public Closure $relationResolver;

    /**
     * The relation resource class.
     *
     * @var null|class-string<JsonApiResource>
     */
    public ?string $relationResourceClass = null;

    /**
     * Construct a new resource relationship resolver.
     *
     * @param null|class-string<JsonApiResource>|Closure(mixed):(null|AnonymousResourceCollection|Collection<array-key, JsonApiResource|Model>|JsonApiResource|Model) $resolver
     *
     * @throws InvalidArgumentException
     */
    public function __construct(public string $relationName, Closure|string|null $resolver = null)
    {
        // Capture only the name. Binding this closure to the resolver would keep both alive until cycle collection.
        $this->relationResolver = $resolver instanceof Closure
            ? $resolver
            : static fn ($resource) => $resource->getRelation($relationName);

        if (is_string($resolver)) {
            self::validateResourceClass($relationName, $resolver);
            $this->relationResourceClass = $resolver;
        }
    }

    /**
     * Check that the configured resource class exists.
     *
     * @throws InvalidArgumentException
     */
    public static function validateResourceClass(string $relationName, string $resourceClass): void
    {
        if (! class_exists($resourceClass)) {
            throw new InvalidArgumentException(
                "Resource class [{$resourceClass}] for relationship [{$relationName}] does not exist."
            );
        }
    }

    /**
     * Resolve the relation for a resource.
     *
     * @return null|Collection<array-key, JsonApiResource|Model>|JsonApiResource|Model
     */
    public function handle(mixed $resource): Collection|JsonApiResource|Model|null
    {
        $resolved = ($this->relationResolver)($resource);

        // Preserve supplied resources; rebuilding them from models loses constructor state.
        if ($resolved instanceof AnonymousResourceCollection) {
            // @phpstan-ignore assign.propertyType (a JSON:API collection collects JSON:API resources)
            $this->relationResourceClass ??= $resolved->collects;

            return $resolved->collection;
        }

        if ($resolved instanceof JsonApiResource) {
            $this->relationResourceClass ??= $resolved::class;

            return $resolved;
        }

        return $resolved;
    }

    /**
     * Get the resource class.
     *
     * @return null|class-string<JsonApiResource>
     */
    public function resourceClass(): ?string
    {
        return $this->relationResourceClass;
    }
}
