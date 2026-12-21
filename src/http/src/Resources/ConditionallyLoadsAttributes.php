<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources;

use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Support\StrCache;
use LogicException;
use ReflectionClass;

use function array_all;
use function array_is_list;
use function array_key_exists;
use function array_merge;
use function array_slice;
use function array_values;
use function func_get_args;
use function func_num_args;
use function is_array;
use function is_null;
use function is_numeric;
use function sprintf;

trait ConditionallyLoadsAttributes
{
    /**
     * Indicates if numeric keys should be preserved.
     */
    protected bool $preserveKeys = false;

    /**
     * The default key preservation setting for each resource class.
     *
     * @var array<class-string, bool>
     */
    protected static array $preserveKeysDefaults = [];

    /**
     * Filter the given data, removing any optional values.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function filter(array $data): array
    {
        $index = -1;

        foreach ($data as $key => $value) {
            ++$index;

            if (is_array($value)) {
                $data[$key] = $this->filter($value);

                // JSON:API filters object members at the top level. Only nested arrays can be lists.
                if ($this instanceof JsonApiResource && ! array_is_list($data[$key])
                    && array_all($data[$key], static fn ($item, $key) => is_numeric($key))) {
                    $data[$key] = $this->reindexNumericKeys($data[$key]);
                }

                continue;
            }

            if ($value instanceof MergeValue && is_numeric($key)) {
                return $this->mergeData(
                    $data,
                    $index,
                    $this->filter($value->data),
                    array_is_list($value->data)
                );
            }

            if ($value instanceof self && is_null($value->resource)) {
                $data[$key] = null;
            }
        }

        return $this->removeMissingValues($data);
    }

    /**
     * Merge the given data in at the given index.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $merge
     * @return array<array-key, mixed>
     */
    protected function mergeData(array $data, int $index, array $merge, bool $numericKeys): array
    {
        if ($numericKeys) {
            return $this->removeMissingValues(array_merge(
                array_merge(array_slice($data, 0, $index, true), $merge),
                $this->filter(array_values(array_slice($data, $index + 1)))
            ));
        }

        return $this->removeMissingValues(array_slice($data, 0, $index, true)
                + $merge
                + $this->filter(array_slice($data, $index + 1, null, true)));
    }

    /**
     * Remove the missing values from the filtered data.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function removeMissingValues(array $data): array
    {
        $numericKeys = true;

        foreach ($data as $key => $value) {
            if (($value instanceof PotentiallyMissing && $value->isMissing())
                || ($value instanceof self
                && $value->resource instanceof PotentiallyMissing
                && $value->isMissing())) { /* @phpstan-ignore method.notFound (delegated to $this->resource via __call) */
                unset($data[$key]);
            } elseif ($numericKeys && ! is_numeric($key)) {
                $numericKeys = false;
            }
        }

        if (! $numericKeys || array_is_list($data) || $this instanceof JsonApiResource) {
            return $data;
        }

        return $this->reindexNumericKeys($data);
    }

    /**
     * Close gaps in a numeric array unless the resource preserves keys.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function reindexNumericKeys(array $data): array
    {
        // Reject #[PreserveKeys] even when filtering a resource outside a collection.
        self::preservesKeysByDefault();

        return $this->preserveKeys ? $data : array_values($data);
    }

    /**
     * Determine if the resource class preserves numeric keys by default.
     */
    private static function preservesKeysByDefault(): bool
    {
        if (! isset(static::$preserveKeysDefaults[static::class])) {
            $resource = new ReflectionClass(static::class);

            if ($resource->getAttributes('Hypervel\Http\Resources\Attributes\PreserveKeys') !== []) {
                throw new LogicException(sprintf(
                    'The #[PreserveKeys] attribute on [%s] is not supported in Hypervel. Declare the resource\'s $preserveKeys property instead.',
                    static::class,
                ));
            }

            static::$preserveKeysDefaults[static::class] = $resource->getProperty('preserveKeys')->getDefaultValue() === true;
        }

        return static::$preserveKeysDefaults[static::class];
    }

    /**
     * Retrieve a value if the given "condition" is truthy.
     *
     * @return MissingValue|mixed
     */
    protected function when(bool $condition, mixed $value, mixed $default = new MissingValue): mixed
    {
        if ($condition) {
            return value($value);
        }

        return func_num_args() === 3 ? value($default) : $default;
    }

    /**
     * Retrieve a value if the given "condition" is falsy.
     *
     * @return MissingValue|mixed
     */
    public function unless(bool $condition, mixed $value, mixed $default = new MissingValue): mixed
    {
        $arguments = func_num_args() === 2 ? [$value] : [$value, $default];

        return $this->when(! $condition, ...$arguments);
    }

    /**
     * Merge a value into the array.
     *
     * @return MergeValue|mixed
     */
    protected function merge(mixed $value): mixed
    {
        return $this->mergeWhen(true, $value);
    }

    /**
     * Merge a value if the given condition is truthy.
     *
     * @return MergeValue|mixed
     */
    protected function mergeWhen(bool $condition, mixed $value, mixed $default = new MissingValue): mixed
    {
        if ($condition) {
            return new MergeValue(value($value));
        }

        return func_num_args() === 3 ? new MergeValue(value($default)) : $default;
    }

    /**
     * Merge a value unless the given condition is truthy.
     *
     * @return MergeValue|mixed
     */
    protected function mergeUnless(bool $condition, mixed $value, mixed $default = new MissingValue): mixed
    {
        $arguments = func_num_args() === 2 ? [$value] : [$value, $default];

        return $this->mergeWhen(! $condition, ...$arguments);
    }

    /**
     * Merge the given attributes.
     *
     * @param array<int, string> $attributes
     */
    protected function attributes(array $attributes): MergeValue
    {
        /** @var array<array-key, mixed> $resourceAttributes */
        $resourceAttributes = $this->resource->toArray();

        return new MergeValue(
            Arr::only($resourceAttributes, $attributes)
        );
    }

    /**
     * Retrieve an attribute if it exists on the resource.
     *
     * @return MissingValue|mixed
     */
    public function whenHas(string $attribute, mixed $value = ResourceArgument::Omitted, mixed $default = new MissingValue): mixed
    {
        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        return $value === ResourceArgument::Omitted
            ? $this->resource->{$attribute}
            : value($value, $this->resource->{$attribute});
    }

    /**
     * Retrieve a model attribute if it is null.
     *
     * @return MissingValue|mixed
     */
    protected function whenNull(mixed $value, mixed $default = new MissingValue): mixed
    {
        $arguments = func_num_args() === 1 ? [$value] : [$value, $default];

        return $this->when(is_null($value), ...$arguments);
    }

    /**
     * Retrieve a model attribute if it is not null.
     *
     * @return MissingValue|mixed
     */
    protected function whenNotNull(mixed $value, mixed $default = new MissingValue): mixed
    {
        $arguments = func_num_args() === 1 ? [$value] : [$value, $default];

        return $this->when(! is_null($value), ...$arguments);
    }

    /**
     * Retrieve an accessor when it has been appended.
     *
     * @return MissingValue|mixed
     */
    protected function whenAppended(string $attribute, mixed $value = ResourceArgument::Omitted, mixed $default = new MissingValue): mixed
    {
        if ($this->resource->hasAppended($attribute)) {
            return $value === ResourceArgument::Omitted ? $this->resource->{$attribute} : value($value);
        }

        return value($default);
    }

    /**
     * Retrieve a relationship if it has been loaded.
     *
     * @return MissingValue|mixed
     */
    protected function whenLoaded(string $relationship, mixed $value = null, mixed $default = new MissingValue): mixed
    {
        if (! $this->resource->relationLoaded($relationship)) {
            return value($default);
        }

        $loadedValue = $this->resource->{$relationship};

        if (func_num_args() === 1) {
            return $loadedValue;
        }

        if ($loadedValue === null) {
            return null;
        }

        $value ??= value(...);

        return value($value, $loadedValue);
    }

    /**
     * Retrieve a relationship count if it exists.
     *
     * @return MissingValue|mixed
     */
    public function whenCounted(string $relationship, mixed $value = null, mixed $default = new MissingValue): mixed
    {
        $attribute = Str::finish(StrCache::snake($relationship), '_count');

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        $count = $this->resource->{$attribute};

        if (func_num_args() === 1) {
            return $count;
        }

        if ($count === null) {
            return null;
        }

        $value ??= value(...);

        return value($value, $count);
    }

    /**
     * Retrieve a relationship aggregated value if it exists.
     *
     * @return MissingValue|mixed
     */
    public function whenAggregated(string $relationship, string $column, string $aggregate, mixed $value = null, mixed $default = new MissingValue): mixed
    {
        $attribute = Str::finish(StrCache::snake($relationship) . '_' . $aggregate . '_', $column);

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        $aggregateValue = $this->resource->{$attribute};

        if (func_num_args() === 3) {
            return $aggregateValue;
        }

        if ($aggregateValue === null) {
            return null;
        }

        $value ??= value(...);

        return value($value, $aggregateValue);
    }

    /**
     * Retrieve a relationship existence check if it exists.
     *
     * @return MissingValue|mixed
     */
    public function whenExistsLoaded(string $relationship, mixed $value = ResourceArgument::Omitted, mixed $default = new MissingValue): mixed
    {
        $attribute = Str::finish(StrCache::snake($relationship), '_exists');

        if (! array_key_exists($attribute, $this->resource->getAttributes())) {
            return value($default);
        }

        $exists = $this->resource->{$attribute};

        if ($value === ResourceArgument::Omitted || $exists === null) {
            return $exists;
        }

        return value($value, $exists);
    }

    /**
     * Execute a callback if the given pivot table has been loaded.
     *
     * @return MissingValue|mixed
     */
    protected function whenPivotLoaded(string $table, mixed $value, mixed $default = new MissingValue): mixed
    {
        return $this->whenPivotLoadedAs('pivot', ...func_get_args());
    }

    /**
     * Execute a callback if the given pivot table with a custom accessor has been loaded.
     *
     * @return MissingValue|mixed
     */
    protected function whenPivotLoadedAs(string $accessor, string $table, mixed $value, mixed $default = new MissingValue): mixed
    {
        return $this->when(
            $this->hasPivotLoadedAs($accessor, $table),
            $value,
            $default,
        );
    }

    /**
     * Determine if the resource has the specified pivot table loaded.
     */
    protected function hasPivotLoaded(string $table): bool
    {
        return $this->hasPivotLoadedAs('pivot', $table);
    }

    /**
     * Determine if the resource has the specified pivot table loaded with a custom accessor.
     */
    protected function hasPivotLoadedAs(string $accessor, string $table): bool
    {
        return isset($this->resource->{$accessor})
            && ($this->resource->{$accessor} instanceof $table
                || $this->resource->{$accessor}->getTable() === $table);
    }

    /**
     * Transform the given value if it is present.
     */
    protected function transform(mixed $value, callable $callback, mixed $default = new MissingValue): mixed
    {
        return transform(
            $value,
            $callback,
            $default
        );
    }
}
