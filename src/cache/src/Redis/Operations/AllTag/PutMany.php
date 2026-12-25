<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AllTag;

use Hypervel\Cache\Redis\Support\Serialization;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Redis;

use function array_keys;
use function in_array;
use function max;

/**
 * Store multiple items in the cache with all tag tracking.
 *
 * Combines SETEX for each cache value with ZADD operations for all keys and
 * tags in a single pipeline for efficiency.
 */
class PutMany
{
    /**
     * Create a new put-many operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
        private readonly Serialization $serialization,
    ) {
    }

    /**
     * Execute the putMany operation with tag tracking.
     *
     * @param array<array-key, mixed> $values Key-value pairs (keys already namespaced)
     * @param int $seconds TTL in seconds; values below one are stored for one second
     * @param array<int, string> $tagIds Array of tag identifiers
     * @param string $namespace The namespace prefix for keys (for building namespaced keys)
     * @return bool True if all operations successful
     */
    public function execute(array $values, int $seconds, array $tagIds, string $namespace): bool
    {
        if (empty($values)) {
            return true;
        }

        $seconds = max(1, $seconds);

        if ($this->context->isCluster()) {
            return $this->executeCluster($values, $seconds, $tagIds, $namespace);
        }

        return $this->executePipeline($values, $seconds, $tagIds, $namespace);
    }

    /**
     * Execute using pipeline for standard Redis (non-cluster).
     *
     * Uses variadic ZADD to batch all cache keys into a single command per tag,
     * reducing the total number of Redis commands from O(keys × tags) to O(tags + keys).
     *
     * @param array<array-key, mixed> $values
     * @param array<int, string> $tagIds
     */
    private function executePipeline(array $values, int $seconds, array $tagIds, string $namespace): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tagIds, $namespace): bool {
            $prefix = $this->context->prefix();

            // Prepare all data up front
            $preparedEntries = [];
            foreach ($values as $key => $value) {
                $namespacedKey = $namespace . $key;
                $preparedEntries[$namespacedKey] = $this->serialization->serialize($connection, $value);
            }

            $results = $this->context->pipeline($connection, function (Redis $pipeline) use ($prefix, $preparedEntries, $seconds, $tagIds): void {
                // Publish values first so Prune cannot discard fresh memberships.
                // Unlike SET NX, unconditional SETEX needs no
                // conditional membership publication; keep these writes in one pipeline.
                foreach ($preparedEntries as $namespacedKey => $serialized) {
                    $pipeline->setex($prefix . $namespacedKey, $seconds, $serialized);
                }

                foreach ($tagIds as $tagId) {
                    $zaddArguments ??= $this->zaddArguments(array_keys($preparedEntries), $seconds);
                    // @phpstan-ignore argument.type (each pair starts with an integer score)
                    $pipeline->zadd($prefix . $tagId, ...$zaddArguments);
                }
            });

            return $results !== false && ! in_array(false, $results, true);
        });
    }

    /**
     * Execute using sequential commands for Redis Cluster.
     *
     * Uses variadic ZADD to batch all cache keys into a single command per tag.
     * This is safe in cluster mode because variadic ZADD targets one sorted set key,
     * which resides in a single slot.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, string> $tagIds
     */
    private function executeCluster(array $values, int $seconds, array $tagIds, string $namespace): bool
    {
        return $this->context->withConnection(function (RedisConnection $connection) use ($values, $seconds, $tagIds, $namespace): bool {
            $prefix = $this->context->prefix();

            // Prepare all data up front
            $preparedEntries = [];
            foreach ($values as $key => $value) {
                $namespacedKey = $namespace . $key;
                $preparedEntries[$namespacedKey] = $this->serialization->serialize($connection, $value);
            }

            // Publish values before their memberships so concurrent pruning
            // can repair cross-slot races without losing fresh metadata.
            $allSucceeded = true;
            $namespacedKeys = [];

            foreach ($preparedEntries as $namespacedKey => $serialized) {
                if ($connection->setex($prefix . $namespacedKey, $seconds, $serialized)) {
                    $namespacedKeys[] = $namespacedKey;
                } else {
                    $allSucceeded = false;
                }
            }

            if ($namespacedKeys === []) {
                return false;
            }

            foreach ($tagIds as $tagId) {
                $zaddArguments ??= $this->zaddArguments($namespacedKeys, $seconds);
                if ($connection->zadd($prefix . $tagId, ...$zaddArguments) === false) {
                    $allSucceeded = false;
                }
            }

            return $allSucceeded;
        });
    }

    /**
     * Build the score and member pairs once for all tags in the batch.
     *
     * @param list<string> $keys
     * @return list<int|string>
     */
    private function zaddArguments(array $keys, int $seconds): array
    {
        $score = $this->context->expirationScore($seconds);
        $arguments = [];

        foreach ($keys as $key) {
            $arguments[] = $score;
            $arguments[] = $key;
        }

        return $arguments;
    }
}
