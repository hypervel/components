<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Support\CarbonImmutable;

use function array_key_exists;
use function bin2hex;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function random_bytes;

/**
 * Arrays survive stores that restrict which classes can be unserialized.
 *
 * @internal
 * @phpstan-type RefreshableEntry array{__hypervel_cache_swr: true, created: int, generation: string, value: mixed}
 */
final class StoredValue
{
    public const array NULL_SENTINEL = ['__hypervel_cache_null_sentinel' => true];

    /**
     * @return RefreshableEntry
     */
    public static function refreshable(mixed $value): array
    {
        return [
            '__hypervel_cache_swr' => true,
            'created' => CarbonImmutable::now()->getTimestamp(),
            'generation' => bin2hex(random_bytes(8)),
            'value' => $value,
        ];
    }

    /**
     * @phpstan-assert-if-true RefreshableEntry $value
     */
    public static function isRefreshable(mixed $value): bool
    {
        return is_array($value)
            && ($value['__hypervel_cache_swr'] ?? null) === true
            && count($value) === 4
            && is_int($value['created'] ?? null)
            && is_string($value['generation'] ?? null)
            && array_key_exists('value', $value);
    }

    public static function unwrap(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! isset($value['__hypervel_cache_swr'])) {
            return $value === self::NULL_SENTINEL ? null : $value;
        }

        return self::isRefreshable($value) ? $value['value'] : $value;
    }
}
