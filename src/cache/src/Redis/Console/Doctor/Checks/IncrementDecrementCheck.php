<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;

use function in_array;

/**
 * Tests increment and decrement operations with and without tags.
 *
 * Basic increment/decrement is mode-agnostic, but hash field TTL verification
 * is any mode specific.
 */
final class IncrementDecrementCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Increment/Decrement Operations';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        // Increment without tags
        $context->cache->put($context->prefixed('incr:counter1'), 0, 60);
        $incrementResult = $context->cache->increment($context->prefixed('incr:counter1'), 5);
        $result->assert(
            $incrementResult === 5 && in_array($context->cache->get($context->prefixed('incr:counter1')), [5, '5'], true),
            'increment() increases value'
        );

        // Decrement without tags
        $decrementResult = $context->cache->decrement($context->prefixed('incr:counter1'), 3);
        $result->assert(
            $decrementResult === 2 && in_array($context->cache->get($context->prefixed('incr:counter1')), [2, '2'], true),
            'decrement() decreases value'
        );

        // Increment with tags
        $counterTag = $context->prefixed('counters');
        $taggedKey = $context->prefixed('incr:tagged');
        $context->cache->tags([$counterTag])->put($taggedKey, 10, 60);
        $taggedResult = $context->cache->tags([$counterTag])->increment($taggedKey, 15);

        $value = $context->isAnyMode()
            ? $context->cache->get($taggedKey)
            : $context->cache->tags([$counterTag])->get($taggedKey);

        $result->assert(
            $taggedResult === 25 && in_array($value, [25, '25'], true),
            'increment() works with tags'
        );

        // Test increment on non-existent key (creates it)
        $context->cache->forget($context->prefixed('incr:new'));
        $newResult = $context->cache->tags([$context->prefixed('counters')])->increment($context->prefixed('incr:new'), 1);
        $result->assert(
            $newResult === 1,
            'increment() creates non-existent key'
        );

        if ($context->isAnyMode()) {
            $this->testAnyModeHashTtl($context, $result);
        } else {
            $this->testAllMode($context, $result);
        }

        return $result;
    }

    /**
     * Test tag expiration metadata in any-tag mode.
     */
    private function testAnyModeHashTtl(DoctorContext $context, CheckResult $result): void
    {
        // Verify hash field has no expiration for non-TTL key
        $ttl = $context->redis->httl($context->tagHashKey($context->prefixed('counters')), [$context->prefixed('incr:new')]);
        $result->assert(
            $ttl[0] === -1,
            'Tag entry for non-TTL key has no expiration (any mode)'
        );
    }

    /**
     * Test tag expiration metadata in all-tags mode.
     */
    private function testAllMode(DoctorContext $context, CheckResult $result): void
    {
        // Verify ZSET entry exists for incremented key
        $counterTag = $context->prefixed('counters');
        $incrementKey = $context->prefixed('incr:new');

        $tagSetKey = $context->tagHashKey($counterTag);

        // Compute namespaced key using central source of truth
        $namespacedKey = $context->namespacedKey([$counterTag], $incrementKey);

        // Verify ZSET entry exists
        // Note: increment on non-existent key creates with no TTL, so score should be -1
        $score = $context->redis->zScore($tagSetKey, $namespacedKey);
        $result->assert(
            $score !== false,
            'ZSET entry exists for incremented key (all mode)'
        );
    }
}
