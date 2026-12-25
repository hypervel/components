<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;

use function array_merge;
use function array_slice;
use function array_unique;
use function count;
use function implode;
use function str_starts_with;

/**
 * Verifies that cleanup properly removes all test data.
 *
 * This check runs after cleanup to ensure no test keys remain in Redis.
 */
final class CleanupVerificationCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Cleanup Verification';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        $testPrefix = $context->getTestPrefix();
        $storeContext = $context->store->getContext();
        [$remainingKeys, $registryOrphans] = $storeContext->withConnection(
            fn (RedisConnection $connection): array => [
                $this->findTestKeys($context, $connection, $testPrefix),
                $this->findRegistryOrphans($storeContext, $connection, $testPrefix),
            ],
        );

        $result->assert(
            empty($remainingKeys),
            empty($remainingKeys)
                ? 'All test data cleaned up successfully'
                : 'Cleanup incomplete - ' . count($remainingKeys) . ' test key(s) remain: ' . implode(', ', array_slice($remainingKeys, 0, 5))
        );

        $result->assert(
            $registryOrphans === [],
            $registryOrphans === []
                ? 'Tag registry has no test entries'
                : 'Tag registry has orphaned test entries: ' . implode(', ', $registryOrphans)
        );

        return $result;
    }

    /**
     * Find any remaining test keys in Redis.
     *
     * @return array<string>
     */
    private function findTestKeys(DoctorContext $context, RedisConnection $connection, string $testPrefix): array
    {
        $remainingKeys = [];

        // Get patterns to check (includes both mode patterns for comprehensive verification)
        $patterns = array_merge(
            $context->getCacheValuePatterns($testPrefix),
            $context->getTagStoragePatterns($testPrefix),
        );

        foreach ($patterns as $pattern) {
            foreach ($connection->safeScan($pattern, 100) as $key) {
                $remainingKeys[] = $key;
            }
        }

        return array_unique($remainingKeys);
    }

    /**
     * Find any test entries remaining in the tag registry.
     *
     * @return array<string>
     */
    private function findRegistryOrphans(StoreContext $context, RedisConnection $connection, string $testPrefix): array
    {
        $orphans = [];
        foreach ($context->registeredTags($connection) as $tags) {
            foreach ($tags as $tag) {
                if (str_starts_with($tag, $testPrefix)) {
                    $orphans[] = $tag;
                    if (count($orphans) === 5) {
                        return $orphans;
                    }
                }
            }
        }

        return $orphans;
    }
}
