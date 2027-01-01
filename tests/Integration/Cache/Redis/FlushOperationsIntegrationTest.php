<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Testbench\Attributes\WithConfig;
use RedisClusterException;
use RedisException;

use function array_fill_keys;
use function array_keys;
use function array_values;

final class FlushOperationsIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testInvalidationUsesTheUnionOfRequestedTags(): void
    {
        $cache = $this->cache();
        $cache->put('purple', 'purple', 60, tags: ['red', 'blue']);
        $cache->put('orange', 'orange', 60, tags: ['red', 'yellow']);
        $cache->put('green', 'green', 60, tags: ['blue', 'yellow']);
        $cache->put('red', 'red', 60, tags: ['red']);
        $cache->put('blue', 'blue', 60, tags: ['blue']);
        $cache->put('yellow', 'yellow', 60, tags: ['yellow']);
        $cache->put('plain', 'plain', 60);
        $keys = ['purple', 'orange', 'green', 'red', 'blue', 'yellow', 'plain'];
        $cache->invalidateTags(['missing']);
        $this->assertSame($keys, array_values($cache->getMany($keys)));
        $cache->invalidateTags(['red']);
        $this->assertSame([null, null, 'green', null, 'blue', 'yellow', 'plain'], array_values($cache->getMany($keys)));
        $cache->invalidateTags(['blue', 'yellow']);
        $this->assertSame([null, null, null, null, null, null, 'plain'], array_values($cache->getMany($keys)));
    }

    #[WithConfig('database.redis.options.prefix', 'scan-prefix:')]
    #[WithConfig('database.redis.options.scan_prefix', true)]
    public function testInvalidationScansEveryBucketWithoutPrefixingFields(): void
    {
        $cache = $this->cache();
        $values = [];
        for ($index = 0; $index < 1001; ++$index) {
            $values["item.{$index}"] = "value.{$index}";
        }
        $cache->putMany($values, 60, tags: ['bulk']);
        $this->assertSame($values, $cache->getMany(array_keys($values)));
        $cache->invalidateTags(['bulk']);
        $this->assertSame(array_fill_keys(array_keys($values), null), $cache->getMany(array_keys($values)));
        $this->assertSame(0, $this->store()->flushStaleTags()['hashes_scanned']);
    }

    #[WithConfig('cache.stores.redis.prefix', '{errors}:')]
    public function testScanFailureIsReportedAfterPartialInvalidation(): void
    {
        $cache = $this->cache();
        $cache->put('first', 'one', null, tags: ['first']);
        $cache->put('last', 'two', null, tags: ['last']);
        $this->redis()->set($this->indexBucket('first') . 'f:broken', 'wrong type');

        try {
            $cache->invalidateTags(['first', 'broken', 'last']);
            $this->fail('A failed scan cannot count as an empty tag.');
        } catch (RedisException|RedisClusterException $failure) {
            $this->assertStringContainsString('WRONGTYPE', $failure->getMessage());
        }

        $this->assertNull($cache->get('first'));
        $this->assertSame('two', $cache->get('last'));
    }
}
