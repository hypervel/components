<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;

use function array_fill_keys;
use function array_keys;
use function Hypervel\Coroutine\parallel;
use function is_float;
use function is_int;

final class BasicOperationsIntegrationTest extends RedisCacheIntegrationTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('cache.serializable_classes', [stdClass::class]);
    }

    public function testConcurrentPermanentAddsHaveOneWinner(): void
    {
        $cache = $this->cache();
        [$first, $second] = parallel([
            fn (): bool => $cache->add('key', 'first', null),
            fn (): bool => $cache->add('key', 'second', null),
        ]);

        $this->assertNotSame($first, $second);
        $this->assertSame($first ? 'first' : 'second', $cache->get('key'));
        $this->assertSame(-1, $this->redis()->ttl($this->getCachePrefix() . 'key'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUntaggedOperations(bool $indexed): void
    {
        config(['cache.stores.redis.tags' => $indexed]);
        if ($indexed) {
            $this->skipIfHashFieldExpirationUnsupported();
        }

        $cache = $this->cache();
        $this->assertFalse($cache->has('key'));
        $cache->put('key', 'value', 60);
        $this->assertSame('value', $cache->get('key'));
        $this->assertTrue($cache->has('key'));
        $cache->forget('key');
        $this->assertFalse($cache->has('key'));
        $this->assertNull($cache->get('key'));

        $this->assertTrue($cache->add('counter', 10, 60));
        $this->assertFalse($cache->add('counter', 20, 60));
        $this->assertSame(10, $cache->integer('counter'));
        $this->assertSame(15, $cache->increment('counter', 5));
        $this->assertSame(15, $cache->integer('counter'));
        $this->assertSame(16, $cache->increment('counter'));
        $this->assertSame(7, $cache->increment('counter', -9));
        $this->assertSame(7, $cache->integer('counter'));
        $this->assertSame(6, $cache->increment('counter', -1));

        $cache->put('eternal', 'permanent', null);
        $this->assertSame('permanent', $cache->get('eternal'));
        if (! $indexed) {
            $this->assertSame(-1, $this->redis()->ttl($this->getCachePrefix() . 'eternal'));
        }

        $first = '{many-a}:key';
        $second = '{many-b}:key';
        if (! $indexed) {
            $this->assertRedisKeysUseDifferentClusterSlots($this->getCachePrefix() . $first, $this->getCachePrefix() . $second);
        }
        $values = [$first => 'value1', $second => 'value2', '{many-c}:key' => 'value3'];
        $this->assertTrue($cache->tryPutMany($values, 60));
        $keys = [...array_keys($values), 'missing'];
        $this->assertSame($values + ['missing' => null], $cache->many($keys));
        $cache->flush();
        $this->assertSame(array_fill_keys($keys, null), $cache->many($keys));
    }

    #[TestWith([false, null])]
    #[TestWith([true, null])]
    #[TestWith([true, ['types']])]
    public function testStoredValues(bool $indexed, ?array $tags): void
    {
        config(['cache.stores.redis.tags' => $indexed]);
        if ($indexed) {
            $this->skipIfHashFieldExpirationUnsupported();
        }

        $values = ['hello', 42, 3.14, true, false, null, ['a' => 1, 'b' => 2], 0, '', []];
        foreach ($values as $index => $value) {
            $key = "type:{$index}";
            Cache::put($key, $value, 60, tags: $tags);
            $this->assertSame(match (true) {
                is_int($value), is_float($value) => (string) $value,
                default => $value,
            }, Cache::get($key));
        }

        $object = new stdClass;
        $object->name = 'test';
        Cache::put('object', $object, 60, tags: $tags);
        $this->assertEquals($object, Cache::get('object'));
        Cache::forget('object');
        Cache::forget('object');
        $this->assertNull(Cache::get('object'));
    }
}
