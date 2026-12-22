<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Benchmark;

use Hypervel\Cache\Redis\Console\Concerns\CleansUpRedisData;
use Hypervel\Cache\Redis\Exceptions\BenchmarkMemoryException;
use Hypervel\Cache\RedisStore;
use Hypervel\Console\Command;
use Hypervel\Contracts\Cache\Factory as CacheContract;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\SystemInfo;
use RuntimeException;
use Symfony\Component\Console\Helper\ProgressBar;

use function memory_get_usage;

/**
 * Context object that bundles shared state for benchmark scenarios.
 */
class BenchmarkContext
{
    use CleansUpRedisData;

    /**
     * Key prefix for benchmark-generated cache entries.
     * Matches the pattern used by DoctorContext (_doctor:test:).
     */
    public const string KEY_PREFIX = '_bench:';

    /**
     * Memory usage threshold (percentage) before throwing exception.
     */
    private int $memoryThreshold = 85;

    private ?Repository $store = null;

    /**
     * Create a new benchmark context instance.
     */
    public function __construct(
        public readonly string $storeName,
        public readonly int $items,
        public readonly int $tagsPerItem,
        public readonly int $heavyTags,
        public readonly Command $command,
        private readonly CacheContract $cacheManager,
    ) {
    }

    /**
     * Get the cache repository for this context.
     */
    public function getStore(): Repository
    {
        // Each suite switches tag modes. Repository also clones the underlying store.
        return $this->store ??= clone $this->cacheManager->store($this->storeName);
    }

    /**
     * Get the underlying store instance.
     */
    public function getStoreInstance(): RedisStore
    {
        $store = $this->getStore()->getStore();

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(
                'Benchmark requires a Redis store, but got: ' . $store::class
            );
        }

        return $store;
    }

    /**
     * Get the cache prefix.
     */
    public function getCachePrefix(): string
    {
        return $this->getStoreInstance()->getPrefix();
    }

    /**
     * Get a value prefixed with the benchmark prefix.
     *
     * Used for both cache keys and tag names to ensure complete isolation
     * from production data and safe cleanup.
     */
    public function prefixed(string $value): string
    {
        return self::KEY_PREFIX . $value;
    }

    /**
     * Create a progress bar using the command's output style.
     */
    public function createProgressBar(int $max): ProgressBar
    {
        return $this->command->getOutput()->createProgressBar($max);
    }

    /**
     * Write a line to output.
     */
    public function line(string $message): void
    {
        $this->command->line($message);
    }

    /**
     * Write a blank line to output.
     */
    public function newLine(int $count = 1): void
    {
        $this->command->newLine($count);
    }

    /**
     * Check memory usage and throw exception if approaching limit.
     *
     * @throws BenchmarkMemoryException
     */
    public function checkMemoryUsage(): void
    {
        $currentUsage = memory_get_usage(true);
        $memoryLimit = (new SystemInfo)->getMemoryLimitBytes();

        if ($memoryLimit === -1) {
            return;
        }

        $usagePercent = (int) (($currentUsage / $memoryLimit) * 100);

        if ($usagePercent >= $this->memoryThreshold) {
            throw new BenchmarkMemoryException($currentUsage, $memoryLimit, $usagePercent);
        }
    }

    /**
     * Perform cleanup of benchmark data.
     *
     * This method uses mode-aware patterns to ensure complete cleanup:
     * 1. Flush all tagged items via $store->tags()->flush()
     * 2. Clean remaining benchmark values and tag storage across both modes
     * 3. Remove benchmark entries from the any-mode tag registry
     */
    public function cleanup(): void
    {
        $store = $this->getStore();
        $storeInstance = $this->getStoreInstance();

        // Build list of all benchmark tags (all prefixed with _bench:)
        $tags = [
            $this->prefixed('deep:tag'),
            $this->prefixed('read:tag'),
            $this->prefixed('bulk:tag'),
            $this->prefixed('cleanup:main'),
            $this->prefixed('cleanup:shared:1'),
            $this->prefixed('cleanup:shared:2'),
            $this->prefixed('cleanup:shared:3'),
        ];

        for ($i = 0; $i < $this->tagsPerItem; ++$i) {
            $tags[] = $this->prefixed("tag:{$i}");
        }

        for ($i = 0; $i < $this->heavyTags; ++$i) {
            $tags[] = $this->prefixed("heavy:tag:{$i}");
        }

        // 1. This is a fast pass through the public tag API; the physical patterns and registry sweep below guarantee cleanup.
        $store->tags($tags)->flush();

        $context = $storeInstance->getContext();
        $context->withConnection(function (RedisConnection $connection) use ($context): void {
            foreach ([...$this->getCacheValuePatterns(self::KEY_PREFIX), ...$this->getTagStoragePatterns(self::KEY_PREFIX)] as $pattern) {
                $connection->flushByPattern($pattern);
            }

            $this->cleanTagRegistry($context, $connection, self::KEY_PREFIX);
        });
    }
}
