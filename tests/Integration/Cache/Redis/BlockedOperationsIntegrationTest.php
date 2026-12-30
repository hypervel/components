<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use BadMethodCallException;
use Hypervel\Cache\TagMode;
use Hypervel\Support\Facades\Cache;

use function iterator_to_array;

class BlockedOperationsIntegrationTest extends RedisCacheIntegrationTestCase
{
    protected function setUpInCoroutine(): void
    {
        $this->setTagMode(TagMode::Any);
    }

    public function testGetViaTagsThrowsException(): void
    {
        Cache::tags(['blocked_tag'])->put('blocked_key', 'value', 60);

        $this->assertSame('value', Cache::get('blocked_key'));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot get items via tags in any mode');

        Cache::tags(['blocked_tag'])->get('blocked_key');
    }

    public function testGetViaTagsThrowsEvenWithADefault(): void
    {
        Cache::tags(['blocked_tag'])->put('blocked_key', 'value', 60);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot get items via tags in any mode');

        Cache::tags(['blocked_tag'])->get('blocked_key', 'default_value');
    }

    public function testManyViaTagsThrowsException(): void
    {
        Cache::tags(['blocked_tag'])->put('key1', 'value1', 60);
        Cache::tags(['blocked_tag'])->put('key2', 'value2', 60);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot get items via tags in any mode');

        Cache::tags(['blocked_tag'])->many(['key1', 'key2']);
    }

    public function testHasViaTagsThrowsException(): void
    {
        Cache::tags(['blocked_tag'])->put('blocked_key', 'value', 60);

        $this->assertTrue(Cache::has('blocked_key'));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot check existence via tags in any mode');

        Cache::tags(['blocked_tag'])->has('blocked_key');
    }

    public function testMissingViaTagsThrowsException(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot check existence via tags in any mode');

        Cache::tags(['blocked_tag'])->missing('nonexistent_key');
    }

    public function testPullViaTagsThrowsException(): void
    {
        Cache::tags(['blocked_tag'])->put('blocked_key', 'value', 60);

        $this->assertSame('value', Cache::get('blocked_key'));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot pull items via tags in any mode');

        Cache::tags(['blocked_tag'])->pull('blocked_key');
    }

    public function testForgetViaTagsThrowsException(): void
    {
        Cache::tags(['blocked_tag'])->put('blocked_key', 'value', 60);

        $this->assertSame('value', Cache::get('blocked_key'));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('Cannot forget items via tags in any mode');

        Cache::tags(['blocked_tag'])->forget('blocked_key');
    }

    public function testPlainForgetRemovesTaggedItems(): void
    {
        Cache::tags(['correct_tag'])->put('correct_key', 'correct_value', 60);

        Cache::forget('correct_key');
        $this->assertNull(Cache::get('correct_key'));
    }

    public function testFlushRemovesOnlyItemsWithTheTag(): void
    {
        Cache::tags(['flush_tag'])->put('key1', 'value1', 60);
        Cache::tags(['flush_tag'])->put('key2', 'value2', 60);
        Cache::tags(['other_tag'])->put('key3', 'value3', 60);

        Cache::tags(['flush_tag'])->flush();

        $this->assertNull(Cache::get('key1'));
        $this->assertNull(Cache::get('key2'));
        $this->assertSame('value3', Cache::get('key3'));
    }

    public function testItemsMethodWorksForQueryingTaggedItems(): void
    {
        Cache::tags(['query_tag'])->put('item1', 'value1', 60);
        Cache::tags(['query_tag'])->put('item2', 'value2', 60);

        $items = iterator_to_array(Cache::tags(['query_tag'])->items());

        $this->assertCount(2, $items);
        $this->assertArrayHasKey('item1', $items);
        $this->assertArrayHasKey('item2', $items);
        $this->assertSame('value1', $items['item1']);
        $this->assertSame('value2', $items['item2']);
    }

    public function testAllModeAllowsGetViaTags(): void
    {
        $this->setTagMode(TagMode::All);

        Cache::tags(['allowed_tag'])->put('allowed_key', 'allowed_value', 60);

        $this->assertSame('allowed_value', Cache::tags(['allowed_tag'])->get('allowed_key'));
    }

    public function testAllModeAllowsHasViaTags(): void
    {
        $this->setTagMode(TagMode::All);

        Cache::tags(['allowed_tag'])->put('allowed_key', 'allowed_value', 60);

        $this->assertTrue(Cache::tags(['allowed_tag'])->has('allowed_key'));
    }

    public function testAllModeAllowsForgetViaTags(): void
    {
        $this->setTagMode(TagMode::All);

        Cache::tags(['allowed_tag'])->put('allowed_key', 'allowed_value', 60);

        Cache::tags(['allowed_tag'])->forget('allowed_key');
        $this->assertNull(Cache::tags(['allowed_tag'])->get('allowed_key'));
    }

    public function testAllModeAllowsPullViaTags(): void
    {
        $this->setTagMode(TagMode::All);

        Cache::tags(['allowed_tag'])->put('allowed_key', 'allowed_value', 60);

        $this->assertSame('allowed_value', Cache::tags(['allowed_tag'])->pull('allowed_key'));
        $this->assertNull(Cache::tags(['allowed_tag'])->get('allowed_key'));
    }
}
