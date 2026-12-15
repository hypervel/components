<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;

/**
 * Retrieve multiple items from the cache by key.
 */
class Many
{
    /**
     * Create a new many operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /**
     * Execute the many (mget) operation.
     *
     * @param list<string> $keys The cache keys to retrieve
     * @return array<array-key, mixed> Key-value pairs, with null for missing keys
     */
    public function execute(array $keys): array
    {
        if (empty($keys)) {
            return [];
        }

        [$values, $nativeSerializer] = $this->context->readMany($keys);
        $results = [];

        foreach ($values as $index => $value) {
            $results[$keys[$index]] = $this->serialization->unserialize($value, $nativeSerializer);
        }

        return $results;
    }
}
