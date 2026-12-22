<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Str;

use function array_filter;
use function count;
use function Hypervel\Coroutine\parallel;

/**
 * Tests Redis atomicity under concurrent coroutine operations.
 */
final class ConcurrencyCheck implements CheckInterface
{
    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Real Concurrency (Coroutines)';
    }

    /**
     * Run the check and return results.
     */
    public function run(DoctorContext $context): CheckResult
    {
        $result = new CheckResult;

        // Check if we're in a coroutine context
        if (! Coroutine::inCoroutine()) {
            $result->assert(
                true,
                'Concurrency tests skipped (not in coroutine context)'
            );

            return $result;
        }

        $this->testAtomicAdd($context, $result);
        $this->testConcurrentFlush($context, $result);

        return $result;
    }

    /**
     * Test atomic add operations across concurrent coroutines.
     */
    private function testAtomicAdd(DoctorContext $context, CheckResult $result): void
    {
        $key = $context->prefixed('real-concurrent:add-' . Str::random(8));
        $tag = $context->prefixed('concurrent-test');
        $context->cache->forget($key);

        $results = parallel([
            fn (): bool => $context->cache->tags([$tag])->add($key, 'process-1', 60),
            fn (): bool => $context->cache->tags([$tag])->add($key, 'process-2', 60),
            fn (): bool => $context->cache->tags([$tag])->add($key, 'process-3', 60),
            fn (): bool => $context->cache->tags([$tag])->add($key, 'process-4', 60),
            fn (): bool => $context->cache->tags([$tag])->add($key, 'process-5', 60),
        ]);

        $successCount = count(array_filter($results, fn (bool $succeeded): bool => $succeeded === true));
        $result->assert(
            $successCount === 1,
            'Atomic add() - exactly 1 of 5 coroutines succeeded'
        );
    }

    /**
     * Test concurrent tag flush operations.
     */
    private function testConcurrentFlush(DoctorContext $context, CheckResult $result): void
    {
        $tag1 = $context->prefixed('concurrent-flush-a-' . Str::random(8));
        $tag2 = $context->prefixed('concurrent-flush-b-' . Str::random(8));

        // Create 5 items with both tags
        for ($itemIndex = 0; $itemIndex < 5; ++$itemIndex) {
            $context->cache->tags([$tag1, $tag2])->put(
                $context->prefixed("flush-item-{$itemIndex}"),
                "value-{$itemIndex}",
                60
            );
        }

        parallel([
            fn (): bool => $context->cache->tags([$tag1])->flush(),
            fn (): bool => $context->cache->tags([$tag2])->flush(),
        ]);

        $result->assert(
            $context->redis->exists($context->tagHashKey($tag1)) === 0
                && $context->redis->exists($context->tagHashKey($tag2)) === 0,
            'Concurrent flush removes both tag indexes'
        );
    }
}
