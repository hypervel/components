<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use function array_key_exists;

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
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    public function many(array $keys): array
    {
        $results = [];

        foreach ($keys as $key) {
            if (! array_key_exists($key, $results)) {
                $results[$key] = $this->get($key);
            }
        }

        return $results;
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
