<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;

use function in_array;

/**
 * Verifies Redis hash structures are created correctly.
 *
 * This check is any mode only (all mode uses sorted sets instead).
 */
final class HashStructuresCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Redis Hash Structures Verification';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        if ($context->isAllMode()) {
            $result->assert(
                true,
                'Hash structures check skipped (all mode uses sorted sets)'
            );

            return $result;
        }

        // Create tagged item
        $context->cache->tags([$context->prefixed('verify')])->put($context->prefixed('hash:item'), 'value', 120);

        $tagKey = $context->tagHashKey($context->prefixed('verify'));

        // Verify hash exists
        $result->assert(
            $context->redis->exists($tagKey) === 1,
            'Tag hash is created'
        );

        // Verify field exists
        $result->assert(
            $context->redis->hExists($tagKey, $context->prefixed('hash:item')) === true,
            'Cache key is added as hash field'
        );

        // Verify field value
        $value = $context->redis->hGet($tagKey, $context->prefixed('hash:item'));
        $result->assert(
            in_array($value, [1, '1'], true),
            'Hash field contains the membership marker'
        );

        // Verify field has expiration
        $ttl = $context->redis->httl($tagKey, [$context->prefixed('hash:item')]);
        $result->assert(
            $ttl[0] > 0 && $ttl[0] <= 120,
            'Hash field has expiration matching cache TTL'
        );

        // Verify cache key itself exists
        $result->assert(
            $context->redis->exists($context->cachePrefix . $context->prefixed('hash:item')) === 1,
            'Cache key exists in Redis'
        );

        // Verify cache key TTL
        $keyTtl = $context->redis->ttl($context->cachePrefix . $context->prefixed('hash:item'));
        $result->assert(
            $keyTtl > 0 && $keyTtl <= 120,
            'Cache key has correct TTL'
        );

        return $result;
    }
}
