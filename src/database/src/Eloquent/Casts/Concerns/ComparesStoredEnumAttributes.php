<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Casts\Concerns;

use BackedEnum;
use Hypervel\Database\Eloquent\Casts\ArrayObject;
use Hypervel\Database\Eloquent\Casts\Json;
use JsonException;
use UnitEnum;

use function constant;
use function count;
use function current;
use function defined;
use function Hypervel\Support\enum_try_from;
use function is_array;
use function is_int;
use function is_string;
use function key;
use function next;
use function reset;

/**
 * @internal
 */
trait ComparesStoredEnumAttributes
{
    /**
     * Determine whether the stored raw JSON attribute matches the given enum values in order.
     *
     * @param class-string<UnitEnum> $enumClass
     * @param array<array-key, mixed>|ArrayObject<array-key, mixed> $values
     */
    protected function matchesCurrentAttribute(string $enumClass, mixed $rawAttribute, array|ArrayObject $values): bool
    {
        try {
            $current = Json::decode($rawAttribute);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($current) || count($current) !== count($values)) {
            return false;
        }

        reset($current);

        foreach ($values as $itemKey => $item) {
            if (key($current) !== $itemKey) {
                return false;
            }

            $currentValue = current($current);

            if ($item instanceof $enumClass) {
                if ($item instanceof BackedEnum) {
                    if ($currentValue !== $item->value && enum_try_from($item::class, $currentValue) !== $item) {
                        return false;
                    }
                } elseif (
                    $currentValue !== $item->name
                    && (! is_string($currentValue) || ! defined($enumClass . '::' . $currentValue) || constant($enumClass . '::' . $currentValue) !== $item)
                ) {
                    return false;
                }
            } elseif (! ((is_int($item) || is_string($item)) && $currentValue === $item)) {
                return false;
            }

            next($current);
        }

        return true;
    }
}
