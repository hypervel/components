<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use UnitEnum;

use function Hypervel\Support\enum_value;
use function is_string;

/**
 * Fallback implementations for stores without native multi-key operations.
 *
 * Stores should provide native many() / putMany() implementations when their
 * backend supports batching. Do not use this on repository wrappers such as
 * TaggedCache, where Repository::many() preserves events, sentinels, defaults,
 * and wrapper-store raw reads.
 */
trait RetrievesMultipleKeys
{
    /**
     * Retrieve multiple items from the cache by key.
     * Items not found in the cache will have a null value.
     *
     * @param array<array-key, mixed> $keys
     */
    public function many(array $keys): array
    {
        $defaults = [];

        foreach ($keys as $key => $value) {
            if (is_string($key)) {
                $defaults[$key] = $value;
            } else {
                $defaults[$value instanceof UnitEnum ? enum_value($value) : $value] = null;
            }
        }

        $return = [];

        foreach ($defaults as $key => $default) {
            /* @phpstan-ignore arguments.count (some clients don't accept a default) */
            $return[$key] = $this->get((string) $key, $default);
        }

        return $return;
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, int $seconds): bool
    {
        $result = true;

        foreach ($values as $key => $value) {
            // Call put() first so every key is attempted even after an earlier write fails.
            $result = $this->put((string) $key, $value, $seconds) && $result;
        }

        return $result;
    }
}
