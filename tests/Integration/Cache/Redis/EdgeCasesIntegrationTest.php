<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use function array_fill_keys;
use function random_bytes;
use function str_repeat;

final class EdgeCasesIntegrationTest extends IndexedRedisCacheTestCase
{
    public function testLiteralKeysRoundTripAndInvalidateTogether(): void
    {
        $keys = [
            'key:with:colons', 'key-with-dashes', 'key_with_underscores', 'key.with.dots',
            'key@with#special$chars', 'key with spaces', 'key[with]brackets', 'key{with}braces',
            'key_中文_chinese', 'key_العربية_arabic', 'key_한글_korean', 'key_русский_russian', 'key_日本語_japanese',
            'SET', 'GET', 'DEL', 'FLUSHDB', 'EVAL', "key\twith\ttabs", '  key', 'key  ', 'key', str_repeat('a', 1000),
        ];
        $cache = $this->cache();
        foreach ($keys as $index => $key) {
            $cache->put($key, "value-{$index}", 60, tags: ['special']);
        }
        foreach ($keys as $index => $key) {
            $this->assertSame("value-{$index}", $cache->get($key));
        }

        $cache->invalidateTags(['special']);
        $this->assertSame(array_fill_keys($keys, null), $cache->getMany($keys));
    }

    public function testTagNamesAreLiteralEvenDuringCleanup(): void
    {
        $tags = [
            'tag:with:colons', 'tag-with-dashes', 'tag_with_underscores', 'tag.with.dots', 'tag@special',
            'user:123', 'namespace::class', str_repeat('tag', 100), "tag\0one", "tag\0two", 'tag*', 'tag?',
        ];

        $cache = $this->cache();
        foreach ($tags as $index => $tag) {
            $cache->put("item:{$index}", 'value', 60, tags: [$tag]);
        }

        $this->assertSame(0, $this->store()->flushStaleTags()['orphans_removed']);
        foreach ($tags as $index => $tag) {
            $key = "item:{$index}";
            $this->assertSame('value', $cache->get($key));
            $cache->invalidateTags([$tag]);
            $this->assertNull($cache->get($key));
        }
        $this->assertSame(0, $this->store()->flushStaleTags()['hashes_scanned']);
    }

    public function testBinaryPayloadsAndZeroValuesWithNumericTags(): void
    {
        $cache = $this->cache();
        $binary = random_bytes(256);
        $cache->putMany(['binary' => $binary, 'integer' => 0, 'float' => 0.0, 'string' => '0'], 60, tags: ['123', '456']);
        $this->assertSame($binary, $cache->get('binary'));
        $this->assertSame('0', $cache->get('integer'));
        $this->assertSame('0', $cache->get('float'));
        $this->assertSame('0', $cache->get('string'));
        $cache->invalidateTags(['123']);
        $this->assertNull($cache->get('binary'));
    }
}
