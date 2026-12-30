<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;

final class ForeverStorageCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Forever Storage (No Expiration)';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        // Forever without tags
        $context->cache->put($context->prefixed('forever:key1'), 'permanent', ttl: null);
        $ttl = $context->redis->ttl($context->cachePrefix . $context->prefixed('forever:key1'));
        $result->assert(
            $ttl === -1,
            'put() with a null TTL stores without expiration'
        );

        $foreverTag = $context->prefixed('permanent');
        $foreverKey = $context->prefixed('forever:tagged');
        $context->cache->tags([$foreverTag])->put($foreverKey, 'also permanent', ttl: null);

        if ($context->isAnyMode()) {
            // Any mode: key is stored without namespace modification
            $keyTtl = $context->redis->ttl($context->cachePrefix . $foreverKey);
            $result->assert(
                $keyTtl === -1,
                'Tagged key has no expiration'
            );
            $this->testAnyModeHashTtl($context, $result, $foreverTag, $foreverKey);
        } else {
            // All mode: key is namespaced with xxh128 of tag IDs
            $namespacedKey = $context->namespacedKey([$foreverTag], $foreverKey);
            $keyTtl = $context->redis->ttl($context->cachePrefix . $namespacedKey);
            $result->assert(
                $keyTtl === -1,
                'Tagged key has no expiration'
            );
            $this->testAllMode($context, $result, $foreverTag, $namespacedKey);
        }

        return $result;
    }

    /**
     * Test hash-field expiration in any-tag mode.
     */
    private function testAnyModeHashTtl(DoctorContext $context, CheckResult $result, string $tag, string $key): void
    {
        // Verify hash field also has no expiration
        $fieldTtl = $context->hashFieldTtl($context->tagHashKey($tag), $key);
        $result->assert(
            $fieldTtl === -1,
            'Tag hash field has no expiration (any mode)'
        );
    }

    /**
     * Test forever storage metadata in all-tags mode.
     */
    private function testAllMode(
        DoctorContext $context,
        CheckResult $result,
        string $tag,
        string $namespacedKey,
    ): void {
        // Verify sorted set score is -1 for forever items
        $tagSetKey = $context->tagHashKey($tag);
        $score = $context->redis->zScore($tagSetKey, $namespacedKey);

        $result->assert(
            $score === -1.0,
            'Tag sorted set entry has score -1 (all mode)'
        );
    }
}
