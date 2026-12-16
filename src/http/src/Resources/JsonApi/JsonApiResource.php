<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi;

use BadMethodCallException;
use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Collection;
use JsonSerializable;
use Override;

use function array_filter;
use function is_int;
use function is_string;
use function property_exists;
use function sprintf;

class JsonApiResource extends JsonResource
{
    use Concerns\ResolvesJsonApiElements;
    use Concerns\ResolvesJsonApiRequest;

    /**
     * The "data" wrapper that should be applied.
     */
    public static ?string $wrap = 'data';

    /**
     * The resource's "version" for JSON:API.
     *
     * @var array{version?: string, ext?: array<int, string>, profile?: array<int, string>, meta?: array<string, mixed>}
     */
    public static array $jsonApiInformation = [];

    /**
     * The resource's "links" for JSON:API.
     *
     * @var array<string, mixed>
     */
    protected array $jsonApiLinks = [];

    /**
     * The resource's "meta" for JSON:API.
     *
     * @var array<string, mixed>
     */
    protected array $jsonApiMeta = [];

    /**
     * The included resources resolved for this response.
     *
     * @var null|list<array<string, mixed>>
     */
    protected ?array $includedResources = null;

    /**
     * Set the JSON:API version for the request.
     *
     * The configuration persists in a static property for the worker lifetime
     * and applies to every JSON:API response across all coroutines.
     *
     * @param array<int, string> $ext
     * @param array<int, string> $profile
     * @param array<string, mixed> $meta
     */
    #[BootOnly]
    public static function configure(?string $version = null, array $ext = [], array $profile = [], array $meta = []): void
    {
        static::$jsonApiInformation = array_filter([
            'version' => $version,
            'ext' => $ext,
            'profile' => $profile,
            'meta' => $meta,
        ]);
    }

    /**
     * Get the resource's ID.
     */
    public function toId(Request $request): ?string
    {
        return null;
    }

    /**
     * Get the resource's type.
     */
    public function toType(Request $request): ?string
    {
        return null;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<array-key, mixed>|Arrayable|JsonSerializable
     */
    #[Override]
    public function toAttributes(Request $request): array|Arrayable|JsonSerializable
    {
        if (property_exists($this, 'attributes')) {
            return $this->attributes;
        }

        return $this->toArray($request);
    }

    /**
     * Transform the resource into its default attributes.
     *
     * @return array<array-key, mixed>|Arrayable|JsonSerializable
     */
    #[Override]
    public function toArray(Request $request): array|Arrayable|JsonSerializable
    {
        $relationshipNames = (new Collection($this->toRelationships($request)))
            ->map(fn ($value, $key) => is_int($key) && is_string($value) ? $value : (string) $key)
            ->all();
        $excluded = ['id', 'type', ...$relationshipNames];

        if ($this->resource instanceof Model) {
            // Filter before traversing relations without changing the shared model's visibility.
            return (clone $this->resource)->makeHidden($excluded)->toArray();
        }

        return (new Collection(parent::toArray($request)))
            ->except($excluded)
            ->all();
    }

    /**
     * Get the resource's relationships.
     *
     * @return array<array-key, null|Closure|string>|Arrayable
     */
    public function toRelationships(Request $request): Arrayable|array
    {
        if (property_exists($this, 'relationships')) {
            return $this->relationships;
        }

        return [];
    }

    /**
     * Get the resource's links.
     *
     * @return array<string, mixed>
     */
    public function toLinks(Request $request): array
    {
        return $this->jsonApiLinks;
    }

    /**
     * Get the resource's meta information.
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        return $this->jsonApiMeta;
    }

    /**
     * Get metadata for this resource's relationship identifier.
     *
     * @return array<array-key, mixed>
     */
    public function toIdentifierMeta(Request $request): array
    {
        return [];
    }

    /**
     * Get any additional data that should be returned with the resource array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function with(Request $request): array
    {
        $jsonApiRequest = $this->resolveJsonApiRequestFrom($request);

        $included = $this->includedResources ??= static::resolveIncludedResources(new Collection([$this]), $jsonApiRequest, $this->jsonOptions());

        return [
            ...($included !== [] || ($this->usesRequestQueryString && $jsonApiRequest->has('include'))) ? ['included' => $included] : [],
            ...($implementation = static::$jsonApiInformation)
                ? ['jsonapi' => $implementation]
                : [],
        ];
    }

    /**
     * Resolve the resource to an array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function resolve(?Request $request = null): array
    {
        return [
            'data' => $this->resolveResourceData($this->resolveJsonApiRequestFrom($request ?? $this->resolveRequestFromContainer())),
        ];
    }

    /**
     * Resolve the resource data to an array.
     *
     * @return array<string, mixed>|Arrayable|JsonSerializable
     */
    #[Override]
    public function resolveResourceData(Request $request): array|Arrayable|JsonSerializable
    {
        return $this->resolveResourceObject($this->resolveJsonApiRequestFrom($request));
    }

    /**
     * Customize the outgoing response for the resource.
     */
    #[Override]
    public function withResponse(Request $request, JsonResponse $response): void
    {
        $response->header('Content-Type', 'application/vnd.api+json');
    }

    /**
     * Create an HTTP response that represents the object.
     */
    #[Override]
    public function toResponse(Request $request): JsonResponse
    {
        $request = $this->resolveJsonApiRequestFrom($request);

        // Merge duplicate linkage before the primary resource is serialized.
        $this->includedResources ??= static::resolveIncludedResources(new Collection([$this]), $request, $this->jsonOptions());

        return parent::toResponse($request);
    }

    /**
     * Resolve the HTTP request instance from container.
     */
    #[Override]
    protected function resolveRequestFromContainer(): JsonApiRequest
    {
        return $this->resolveJsonApiRequestFrom(parent::resolveRequestFromContainer());
    }

    /**
     * Create a new resource collection instance.
     */
    #[Override]
    protected static function newCollection(mixed $resource): AnonymousResourceCollection
    {
        return new AnonymousResourceCollection($resource, static::class);
    }

    /**
     * Set the string that should wrap the outer-most resource array.
     *
     * @throws BadMethodCallException
     */
    #[Override]
    #[Unsupported]
    public static function wrap(string $value): never
    {
        throw new BadMethodCallException(sprintf('Using %s() method is not allowed.', __METHOD__));
    }

    /**
     * Disable wrapping of the outer-most resource array.
     *
     * @throws BadMethodCallException
     */
    #[Override]
    #[Unsupported]
    public static function withoutWrapping(): never
    {
        throw new BadMethodCallException(sprintf('Using %s() method is not allowed.', __METHOD__));
    }

    /**
     * Flush all static state.
     */
    #[Override]
    public static function flushState(): void
    {
        parent::flushState();

        static::$jsonApiInformation = [];
        static::$loadsRelationshipsByDefault = [];
        static::$maxRelationshipDepth = static::DEFAULT_MAX_RELATIONSHIP_DEPTH;
    }
}
