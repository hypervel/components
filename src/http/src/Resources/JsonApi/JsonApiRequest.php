<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi;

use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Override;

use function array_key_exists;
use function array_keys;
use function array_map;
use function explode;
use function implode;
use function is_null;
use function is_string;
use function max;
use function str_contains;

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
     */
    public function sparseFields(string $key): array
    {
        $this->cachedSparseFields ??= (new Collection($this->array('fields')))
            ->transform(fn ($fieldsets) => ! is_string($fieldsets) || $fieldsets === '' ? [] : explode(',', $fieldsets))
            ->all();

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
            $included = is_string($included = $this->input('include')) ? $included : '';

            $this->cachedSparseIncluded = (new Collection($included === '' ? [] : explode(',', $included)))
                ->transform(function ($item) {
                    $with = null;

                    if (str_contains($item, '.')) {
                        [$relation, $with] = explode('.', $item, 2);
                    } else {
                        $relation = $item;
                    }

                    return ['relation' => $relation, 'with' => $with];
                })->mapToGroups(fn ($item) => [$item['relation'] => $item['with']])
                ->toArray();
        }

        if (is_null($key)) {
            // Numeric include names become int keys; relation names are strings.
            return array_map(strval(...), array_keys($this->cachedSparseIncluded));
        }

        return transform($this->cachedSparseIncluded[$key] ?? null, function ($value) {
            return Collection::wrap($value)
                ->transform(function ($item) {
                    if (! is_string($item) || $item === '') {
                        return null;
                    }

                    $item = implode('.', Arr::take(explode('.', $item), max(0, JsonApiResource::$maxRelationshipDepth - 1)));

                    return $item !== '' ? $item : null;
                })->filter(static fn ($item) => $item !== null)->all();
        }) ?? [];
    }
}
