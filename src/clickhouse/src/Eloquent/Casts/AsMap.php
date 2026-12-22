<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Eloquent\Casts;

use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute;
use Hypervel\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Hypervel\Database\Eloquent\Model;

use function is_array;

/**
 * @implements CastsAttributes<MapValue, array<array-key, mixed>|MapValue>
 */
class AsMap implements CastsAttributes, RequiresRetrievedAttribute, ComparesCastableAttributes, SerializesCastableAttributes
{
    /**
     * Expose assigned arrays and decoded Maps through the same value object.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?MapValue
    {
        return is_array($value) ? MapValue::fromArray($value) : $value;
    }

    /**
     * Retain a native Map instead of converting its entries to JSON storage text.
     *
     * @return array<array-key, null|MapValue>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return [$key => $this->get($model, $key, $value, $attributes)];
    }

    /**
     * Compare ordered entries without treating decoded type metadata as a change.
     */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        $first = $this->get($model, $key, $firstValue, []);
        $second = $this->get($model, $key, $secondValue, []);

        return $first === $second || ($first !== null && $second !== null && $first->equals($second));
    }

    /**
     * Project entries for model serialization without changing their storage form.
     *
     * @return null|array<array-key, mixed>
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $this->get($model, $key, $value, $attributes)?->toArray();
    }
}
