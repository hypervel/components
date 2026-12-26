<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi;

use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Override;

use function array_key_exists;
use function array_keys;
use function array_map;
use function explode;
use function implode;
use function is_null;
use function is_string;
use function max;

class JsonApiRequest extends Request
{
    /**
     * Cached sparse fieldset.
     *
     * @var null|array<array-key, list<string>>
     */
    protected ?array $cachedSparseFields = null;

    /**
     * Cached sparse included.
     *
     * @var null|array<array-key, list<null|string>>
     */
    protected ?array $cachedSparseIncluded = null;

    /**
     * Initialize the request with a new set of field and relationship selections.
     *
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $request
     * @param array<string, mixed> $attributes
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     */
    #[Override]
    public function initialize(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], mixed $content = null): void
    {
        parent::initialize($query, $request, $attributes, $cookies, $files, $server, $content);

        $this->cachedSparseFields = $this->cachedSparseIncluded = null;
    }

    /**
     * Discard selections before duplicate() replaces the cloned request's input.
     */
    #[Override]
    public function __clone(): void
    {
        parent::__clone();

        $this->cachedSparseFields = $this->cachedSparseIncluded = null;
    }

    /**
     * Get the request's included fields.
     *
     * @return list<string>
     *
     * @phpstan-assert !null $this->cachedSparseFields
     */
    public function sparseFields(string $key): array
    {
        $this->cachedSparseFields ??= array_map(
            static fn ($fields) => is_string($fields) && $fields !== '' ? explode(',', $fields) : [],
            $this->array('fields')
        );

        return $this->cachedSparseFields[$key] ?? [];
    }

    /**
     * Determine if a sparse fieldset was provided for the given resource type.
     */
    public function hasSparseFieldset(string $key): bool
    {
        if (is_null($this->cachedSparseFields)) {
            $this->sparseFields($key);
        }

        return array_key_exists($key, $this->cachedSparseFields);
    }

    /**
     * Get the request's included relationships.
     *
     * @return null|array<int, string>
     */
    public function sparseIncluded(?string $key = null): ?array
    {
        if (is_null($this->cachedSparseIncluded)) {
            $included = $this->input('include');
            $this->cachedSparseIncluded = [];

            if (is_string($included) && $included !== '') {
                foreach (explode(',', $included) as $item) {
                    $path = explode('.', $item, 2);
                    $this->cachedSparseIncluded[$path[0]][] = $path[1] ?? null;
                }
            }
        }

        if (is_null($key)) {
            // Numeric include names become int keys; relation names are strings.
            return array_map(strval(...), array_keys($this->cachedSparseIncluded));
        }

        $nested = [];
        $depth = max(0, JsonApiResource::$maxRelationshipDepth - 1);

        foreach ($this->cachedSparseIncluded[$key] ?? [] as $index => $item) {
            if ($item === null || $item === '') {
                continue;
            }

            $path = implode('.', Arr::take(explode('.', $item), $depth));

            if ($path !== '') {
                $nested[$index] = $path;
            }
        }

        return $nested;
    }
}
