<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;

use function time;

/**
 * Tests memory leak prevention through tag reference expiration.
 *
 * Any mode: Hash fields auto-expire via HEXPIRE.
 * All mode: Sorted set entries cleaned via ZREMRANGEBYSCORE.
 *
 * Hypervel only supports lazy cleanup mode (orphans cleaned by scheduled command).
 */
final class MemoryLeakPreventionCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Memory Leak Prevention';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        if ($context->isAnyMode()) {
            $this->testAnyMode($context, $result);
        } else {
            $this->testAllMode($context, $result);
        }

        return $result;
    }

    /**
     * Test leak prevention in any-tag mode.
     */
    private function testAnyMode(DoctorContext $context, CheckResult $result): void
    {
        // Create item with short TTL
        $context->cache->tags([$context->prefixed('leak-test')])->put($context->prefixed('leak:short'), 'value', 3);

        $tagKey = $context->tagHashKey($context->prefixed('leak-test'));

        // Verify field has expiration
        $ttl = $context->hashFieldTtl($tagKey, $context->prefixed('leak:short'));
        $result->assert(
            $ttl > 0 && $ttl <= 3,
            'Hash field has TTL set (will auto-expire)'
        );

        // Test lazy cleanup after flush
        $context->cache->tags([$context->prefixed('alpha'), $context->prefixed('beta')])->put($context->prefixed('leak:shared'), 'value', 60);

        // Flush one tag
        $context->cache->tags([$context->prefixed('alpha')])->flush();

        // Alpha hash should be deleted
        $result->assert(
            $context->redis->exists($context->tagHashKey($context->prefixed('alpha'))) === 0,
            'Flushed tag hash is deleted'
        );

        // Hypervel uses lazy cleanup mode - orphans remain until prune command runs
        $result->assert(
            $context->redis->hExists($context->tagHashKey($context->prefixed('beta')), $context->prefixed('leak:shared')) === true,
            'Orphaned field exists in shared tag hash (lazy cleanup - will be cleaned by prune command)'
        );
    }

    /**
     * Test leak prevention in all-tags mode.
     */
    private function testAllMode(DoctorContext $context, CheckResult $result): void
    {
        // Create item with future TTL
        $leakTag = $context->prefixed('leak-test');
        $leakKey = $context->prefixed('leak:short');
        $context->cache->tags([$leakTag])->put($leakKey, 'value', 60);

        $tagSetKey = $context->tagHashKey($leakTag);

        // Compute the namespaced key using central source of truth
        $namespacedKey = $context->namespacedKey([$leakTag], $leakKey);

        // Verify ZSET entry exists with future timestamp score
        $score = $context->redis->zScore($tagSetKey, $namespacedKey);
        $result->assert(
            $score !== false && $score > time(),
            'ZSET entry has future timestamp score (will be cleaned when expired)'
        );

        // Test lazy cleanup after flush
        $alphaTag = $context->prefixed('alpha');
        $betaTag = $context->prefixed('beta');
        $sharedKey = $context->prefixed('leak:shared');
        $context->cache->tags([$alphaTag, $betaTag])->put($sharedKey, 'value', 60);

        // Compute namespaced key for shared item using central source of truth
        $sharedNamespacedKey = $context->namespacedKey([$alphaTag, $betaTag], $sharedKey);

        // Flush one tag
        $context->cache->tags([$alphaTag])->flush();

        // Alpha ZSET should be deleted
        $alphaSetKey = $context->tagHashKey($alphaTag);
        $result->assert(
            $context->redis->exists($alphaSetKey) === 0,
            'Flushed tag ZSET is deleted'
        );

        // All mode uses lazy cleanup - orphaned entry remains in beta ZSET until prune command runs
        $betaSetKey = $context->tagHashKey($betaTag);
        $orphanScore = $context->redis->zScore($betaSetKey, $sharedNamespacedKey);
        $result->assert(
            $orphanScore !== false,
            'Orphaned entry exists in shared tag ZSET (lazy cleanup - will be cleaned by prune command)'
        );
    }
}
