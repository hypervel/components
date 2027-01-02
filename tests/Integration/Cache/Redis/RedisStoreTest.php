<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgetFailed;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithConfig;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RuntimeException;
use UnitEnum;

use function microtime;
use function sleep;
use function time;

final class RedisStoreTest extends RedisCacheIntegrationTestCase
{
    public function testCacheTtl(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $store->put('hello', 'world', 1);
        $putAt = microtime(true);

        Sleep::for(600)->milliseconds();
        $this->assertTrue((microtime(true) - $putAt) < 1);
        $this->assertSame('world', $store->get('hello'));

        Sleep::for(450)->milliseconds();

        $this->assertNull($store->get('hello'));
    }

    public function testItCanStoreInfinite(): void
    {
        Cache::store('redis')->flush();

        $result = Cache::store('redis')->tryPut('foo', INF, ttl: null);
        $this->assertTrue($result);
        $this->assertSame(INF, Cache::store('redis')->get('foo'));

        $result = Cache::store('redis')->tryPut('bar', -INF, ttl: null);
        $this->assertTrue($result);
        $this->assertSame(-INF, Cache::store('redis')->get('bar'));
    }

    public function testItCanStoreNan(): void
    {
        Cache::store('redis')->flush();

        $result = Cache::store('redis')->tryPut('foo', NAN, ttl: null);
        $this->assertTrue($result);
        $this->assertNan(Cache::store('redis')->get('foo'));
    }

    public function testItCanExpireWithZeroTTL(): void
    {
        Cache::store('redis')->flush();

        $result = Cache::store('redis')->tryPut('foo', 10, 10);
        $this->assertTrue($result);

        $result = Cache::store('redis')->tryPut('foo', 10, 0);
        $this->assertTrue($result);

        $value = Cache::store('redis')->get('foo');
        $this->assertNull($value);
    }

    #[TestWith(['hypervel_cache_', 5])]
    #[TestWith(['hypervel-cache-', 5])]
    #[TestWith(['hypervel-cache-', null])]
    public function testTagsCanBeAccessed(string $cachePrefix, ?int $ttl): void
    {
        config(['cache.prefix' => $cachePrefix, 'cache.stores.redis.tags' => true]);
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('name', 'Sally', $ttl, tags: ['people', 'author']);
        $cache->put('age', 30, $ttl, tags: ['people', 'author']);

        $this->assertSame('Sally', $cache->get('name'));
        $this->assertSame(30, $cache->integer('age'));
        $cache->invalidateTags(['people', 'author']);
        $this->assertCount(0, $this->redis()->keys('*'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTagEntriesCanBeIncremented(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('person-1', 0, 5, tags: ['votes']);
        $cache->increment('person-1', tags: ['votes']);
        $cache->increment('person-1', tags: ['votes']);
        $this->assertSame(2, $cache->integer('person-1'));
        $cache->increment('person-1', -1, tags: ['votes']);
        $cache->increment('person-1', -1, tags: ['votes']);
        $this->assertSame(0, $cache->integer('person-1'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTagEntriesCanBeDecrementedUsingEnumKeys(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put(RedisTaggedCacheTestKey::Person1, 2, 5, tags: ['votes']);
        $cache->increment(RedisTaggedCacheTestKey::Person1, -1, tags: ['votes']);
        $this->assertSame(1, $cache->integer(RedisTaggedCacheTestKey::Person1));
        $cache->invalidateTags(['votes']);
        $this->assertNull($cache->get(RedisTaggedCacheTestKey::Person1));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testIncrementedTagEntriesProperlyTurnStale(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $this->assertTrue($cache->add('person-1', 0, 1, tags: ['votes']));
        $cache->increment('person-1', tags: ['votes']);
        $this->assertSame(2, $cache->increment('person-1', tags: ['votes']));
        sleep(2);
        $this->store()->flushStaleTags();
        $this->assertCount(0, $this->redis()->keys('*'));
        $this->assertTrue($cache->add('person-1', 5, 60, tags: ['new']));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testPastTtlTagEntriesAreNotAdded(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $this->assertFalse($this->cache()->add('person-1', 0, CarbonImmutable::yesterday(), tags: ['votes']));
        $this->assertNull($this->cache()->get('person-1'));
        $this->assertCount(0, $this->redis()->keys('*'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testPutPastTtlTagEntriesProperlyTurnStale(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $this->cache()->put('person-1', 0, CarbonImmutable::yesterday(), tags: ['votes']);
        $this->store()->flushStaleTags();
        $this->assertCount(0, $this->redis()->keys('*'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTagsCanBeFlushedBySingleKey(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('person-1', 'Sally', 5, tags: ['people', 'author']);
        $cache->put('person-2', 'John', 5, tags: ['people', 'artist']);
        $cache->invalidateTags(['artist']);
        $this->assertSame('Sally', $cache->get('person-1'));
        $this->assertNull($cache->get('person-2'));
        $this->assertSame(1, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertCount(5, $this->redis()->keys('*'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testStaleEntriesCanBeFlushed(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('person-1', 'Sally', 1, tags: ['people', 'author']);
        $cache->put('person-2', 'John', 1, tags: ['people', 'artist']);
        sleep(2);
        $cache->put('person-3', 'Jennifer', 5, tags: ['people', 'author']);
        $this->store()->flushStaleTags();
        $this->assertSame('Jennifer', $cache->get('person-3'));
        $this->assertCount(5, $this->redis()->keys('*'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTouchedTagEntriesAreNotConsideredStale(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('person-1', 'Sally', 1, tags: ['people']);
        $before = time();
        $this->assertTrue($cache->touch('person-1', 30));
        $after = time();
        [$deadline] = $this->redis()->hpexpiretime($this->indexBucket('person-1') . 'f:people', ['person-1']);
        $this->assertGreaterThanOrEqual(($before + 30) * 1000, $deadline);
        $this->assertLessThanOrEqual(($after + 31) * 1000, $deadline);
        sleep(2);
        $this->store()->flushStaleTags();
        $this->assertSame('Sally', $cache->get('person-1'));
        $cache->invalidateTags(['people']);
        $this->assertNull($cache->get('person-1'));
        $this->assertCount(0, $this->redis()->keys('*'));
    }

    public function testMultipleItemsCanBeSetAndRetrieved(): void
    {
        $store = Cache::store('redis');
        $result = $store->tryPut('foo', 'bar', 10);
        $resultMany = $store->tryPutMany([
            'fizz' => 'buz',
            'quz' => 'baz',
        ], 10);
        $this->assertTrue($result);
        $this->assertTrue($resultMany);
        $this->assertEquals([
            'foo' => 'bar',
            'fizz' => 'buz',
            'quz' => 'baz',
            'norf' => null,
        ], $store->many(['foo', 'fizz', 'quz', 'norf']));

        $this->assertSame([], $store->many([]));
    }

    public function testIncrementWithSerializationEnabled(): void
    {
        $connection = $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => 'php',
            'pack_ignore_numbers' => true,
        ]);
        config(['cache.stores.redis.connection' => $connection]);

        $store = Cache::store('redis');
        $store->flush();
        $store->add('foo', 1, 10);
        $this->assertSame(1, $store->get('foo'));

        $store->increment('foo');
        $this->assertSame(2, $store->get('foo'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTagsCanBeFlushedWithLargeNumberOfKeys(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        for ($index = 1; $index <= 5000; ++$index) {
            $cache->put("key:{$index}", "value:{$index}", 300, tags: ['large']);
        }

        $this->assertSame('value:1', $cache->get('key:1'));
        $this->assertSame('value:2500', $cache->get('key:2500'));
        $this->assertSame('value:5000', $cache->get('key:5000'));
        $cache->invalidateTags(['large']);
        $this->assertNull($cache->get('key:1'));
        $this->assertNull($cache->get('key:2500'));
        $this->assertNull($cache->get('key:5000'));
        $this->assertCount(0, $this->redis()->keys('*'));
    }

    public function testItStoresAndRetrievesValues(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $this->assertNull($store->get('foo'));

        $this->assertTrue($store->tryPut('foo', 'bar', 60));
        $this->assertTrue($store->tryPut('number', 5, 60));
        $this->assertTrue($store->tryPut('float', 1.5, 60));

        $this->assertSame('bar', $store->get('foo'));
        $this->assertEquals(5, $store->get('number'));
        $this->assertEquals(1.5, $store->get('float'));
    }

    public function testItStoresAndRetrievesManyValues(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $this->assertTrue($store->tryPutMany(['foo' => 'bar', 'fizz' => 'buzz', 'norf' => 'quz'], 60));

        $this->assertSame(
            ['foo' => 'bar', 'fizz' => 'buzz', 'norf' => 'quz', 'missing' => null],
            $store->many(['foo', 'fizz', 'norf', 'missing'])
        );

        $ttl = $store->getStore()->connection()->ttl($store->getStore()->getPrefix() . 'fizz');
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }

    public function testItIncrementsAndDecrementsValues(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $store->put('count', 1, 60);

        $this->assertSame(6, $store->increment('count', 5));
        $this->assertEquals(6, $store->get('count'));
        $this->assertSame(4, $store->increment('count', -2));
        $this->assertEquals(4, $store->get('count'));
    }

    public function testItStoresValuesForeverAndCanTouchThem(): void
    {
        $store = Cache::store('redis');
        $store->flush();
        $connection = $store->getStore()->connection();

        $this->assertTrue($store->tryPut('forever', 'value', ttl: null));
        $this->assertSame('value', $store->get('forever'));
        $this->assertSame(-1, $connection->ttl($store->getStore()->getPrefix() . 'forever'));

        $store->put('touched', 'value', 10);

        $this->assertTrue($store->touch('touched', 100));
        $this->assertGreaterThan(10, $connection->ttl($store->getStore()->getPrefix() . 'touched'));
        $this->assertSame('value', $store->get('touched'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    #[WithConfig('cache.stores.redis.prefix', '{expiry}:')]
    #[WithConfig('database.redis.options.prefix', 'app_')]
    #[WithConfig('database.redis.options.scan_prefix', true)]
    public function testFlushStaleTagsRemovesExpiredEntriesAndStopsScanning(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $cache = $this->cache();
        $cache->put('expired', 'value', 1, tags: ['foo', 'expired']);
        $cache->put('fresh', 'value', 3600, tags: ['foo']);
        $bucket = $this->indexBucket('fresh');
        $this->assertSame(2, $this->redis()->hLen($bucket . 'f:foo'));
        sleep(2);
        $this->assertNull($cache->get('expired'));
        $this->assertSame(1, $this->store()->flushStaleTags()['orphaned_tags_removed']);
        $this->assertSame(1, $this->redis()->hLen($bucket . 'f:foo'));
        $this->assertRedisKeyNotExists($bucket . 'f:expired');
        $this->assertSame('value', $cache->get('fresh'));
    }

    public function testItForgetsAndFlushesValues(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $store->put('foo', 'bar', 60);
        $store->put('fizz', 'buzz', 60);

        $store->forget('foo');
        $this->assertNull($store->get('foo'));
        $this->assertSame('buzz', $store->get('fizz'));

        $store->flush();
        $this->assertNull($store->get('fizz'));
    }

    public function testItStoresManyValuesForeverInOnePipeline(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $this->assertTrue($store->tryPutMany(['foo' => 'bar', 'number' => 5, 'array' => ['a' => 1]], ttl: null));

        $this->assertEquals(['foo' => 'bar', 'number' => 5, 'array' => ['a' => 1]], $store->many(['foo', 'number', 'array']));
        $this->assertSame(-1, $store->getStore()->connection()->ttl($store->getStore()->getPrefix() . 'foo'));
        $this->assertSame(6, $store->increment('number'));
    }

    public function testItDeletesManyValuesInOnePipeline(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $store->putMany(['foo' => 'bar', 'fizz' => 'buzz', 'norf' => 'quz'], ttl: null);

        $keys = (function () {
            yield 'foo';
            yield 'fizz';
            yield 'foo';
        })();

        $store->forgetMany($keys);

        $this->assertSame(['foo' => null, 'fizz' => null, 'norf' => 'quz'], $store->many(['foo', 'fizz', 'norf']));
        $store->forgetMany(['norf']);
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testTaggedValuesStoredManyForeverCanBeFlushed(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $store = $this->cache();
        $values = ['person-1' => 'Sally', 'person-2' => 'John'];
        $store->putMany($values, null, tags: ['people']);
        $this->assertSame($values, $store->many(['person-1', 'person-2']));
        $store->invalidateTags(['people']);
        $this->assertSame(['person-1' => null, 'person-2' => null], $store->many(['person-1', 'person-2']));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testDeletingManyMemoizedTaggedValuesDeletesThem(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $memoized = Cache::memo('redis');
        $memoized->putMany(['person-1' => 'Sally', 'person-2' => 'John'], 60, tags: ['people']);
        $this->assertSame('Sally', $memoized->get('person-1'));
        $memoized->forgetMany(['person-1', 'person-2']);
        $this->assertNull($memoized->get('person-1'));
        $this->assertNull($this->cache()->get('person-1'));
    }

    public function testRepositoriesThatOverrideTryPutOrForgetStillSeeEachKey(): void
    {
        $repository = new class(Cache::store('redis')->getStore()) extends Repository {
            public array $calls = [];

            public function tryPut(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl, ?array $tags = null): bool
            {
                $this->calls[] = "forever {$key}";

                return parent::tryPut($key, $value, $ttl, $tags);
            }

            public function forget(UnitEnum|string $key): void
            {
                $this->calls[] = "forget {$key}";

                parent::forget($key);
            }
        };

        $repository->putMany(['foo' => 'bar', 'fizz' => 'buzz'], ttl: null);
        $repository->forgetMany(['foo', 'fizz']);

        $this->assertSame(['forever foo', 'forever fizz', 'forget foo', 'forget fizz'], $repository->calls);
    }

    public function testStoresThatOverrideForeverOrForgetStillSeeEachKey(): void
    {
        $store = new class($this->app->make(RedisFactory::class)) extends RedisStore {
            public array $calls = [];

            public function forever(string $key, mixed $value): bool
            {
                $this->calls[] = "forever {$key}";

                return parent::forever($key, $value);
            }

            public function forget(string $key): bool
            {
                $this->calls[] = "forget {$key}";

                return parent::forget($key);
            }
        };
        $repository = new Repository($store);

        $this->assertTrue($repository->tryPutMany(['foo' => 'bar', 'fizz' => 'buzz'], ttl: null));
        $repository->forgetMany(['foo', 'fizz']);

        $this->assertSame(['forever foo', 'forever fizz', 'forget foo', 'forget fizz'], $store->calls);
    }

    public function testObservedDeletesDispatchEachKeysEventsInOrder(): void
    {
        $store = Cache::store('redis');
        $store->flush();
        $store->put('foo', 'bar', 60);

        $events = [];
        Event::listen(
            [ForgettingKey::class, KeyForgotten::class, KeyForgetFailed::class],
            function (ForgettingKey|KeyForgotten|KeyForgetFailed $event) use (&$events): void {
                $events[] = [$event::class, $event->key];
            },
        );

        $store->forgetMany(['foo', 'missing']);

        $this->assertSame([
            [ForgettingKey::class, 'foo'],
            [KeyForgotten::class, 'foo'],
            [ForgettingKey::class, 'missing'],
            [KeyForgotten::class, 'missing'],
        ], $events);
        $this->assertNull($store->get('foo'));
    }

    public function testCacheOperationsRejectATransactionOpenOnTheCacheConnection(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        // The rejection is caught inside the callback so EXEC still runs anything that was queued.
        $store->getStore()->connection()->transaction(function () use ($store): void {
            try {
                $store->put('foo', 'bar', 60);
                $this->fail('The cache write was not rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('queuing a pipeline or transaction', $exception->getMessage());
            }
        });

        $this->assertNull($store->get('foo'));
    }

    public function testCacheOperationsRecoverAfterACaughtTransactionFailureInAPinnedScope(): void
    {
        $store = Cache::store('redis');
        $store->flush();
        $redis = $store->getStore()->connection();
        $failure = new RuntimeException('The transaction failed.');

        $redis->withPinnedConnection(function () use ($redis, $store, $failure): void {
            try {
                $redis->transaction(fn () => throw $failure);
                $this->fail('The transaction failure was not thrown.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            // The failed transaction invalidated the pinned connection, which reconnects instead of counting as queuing.
            $this->assertTrue($store->tryPut('foo', 'bar', 60));
        });

        $this->assertSame('bar', $store->get('foo'));
    }

    public function testACounterRejectsAPipelineOpenOnTheCacheConnectionBeforeQueuingIt(): void
    {
        if ($this->usingRedisCluster()) {
            $this->markTestSkipped('Redis Cluster connections do not support pipelines.');
        }

        $redis = Cache::store('redis');
        $redis->flush();
        $redis->put('count', 10, ttl: null);

        $results = $redis->getStore()->connection()->pipeline(function (Redis $pipeline) use ($redis): void {
            $pipeline->echo('before');
            try {
                $redis->increment('count');
                $this->fail('The counter must reject an open pipeline.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('queuing a pipeline or transaction', $exception->getMessage());
            }
            $pipeline->echo('after');
        });

        $this->assertSame(['before', 'after'], $results);
        $this->assertEquals(10, $redis->get('count'));
    }

    #[WithConfig('cache.stores.redis.tags', true)]
    public function testInvalidatingManyTagsLeavesUnrelatedMembershipsIntact(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
        $store = $this->cache();
        $store->put('person-1', 'Sally', 300, tags: ['people']);
        $store->put('person-2', 'John', 300, tags: ['people', 'artist']);
        $store->put('person-3', 'Taylor', null, tags: ['artist']);
        $store->put('person-4', 'Abigail', 300, tags: ['other']);

        $store->invalidateTags(['people', 'artist', 'empty-1', 'empty-2']);
        $this->assertNull($store->get('person-1'));
        $this->assertNull($store->get('person-2'));
        $this->assertNull($store->get('person-3'));
        $this->assertSame('Abigail', $store->get('person-4'));
        $this->assertRedisKeyNotExists($this->indexBucket('person-1') . 'f:people');
        $this->assertRedisKeyNotExists($this->indexBucket('person-3') . 'f:artist');
        $this->assertTrue($this->hasForwardField('other', 'person-4'));
        $this->assertSame(1, $this->store()->flushStaleTags()['hashes_scanned']);
    }

    public function testLocksCanBeFlushed(): void
    {
        $store = $this->getStoreWithSeparateLockStorage();

        $this->assertTrue($store->lock('lock-1', 60)->acquire());
        $this->assertTrue($store->lock('lock-2', 60)->acquire());
        $this->assertTrue($store->lock('lock-3', 60)->acquire());

        $store->flushLocks();

        $this->assertTrue($store->lock('lock-1', 60)->acquire());
        $this->assertTrue($store->lock('lock-2', 60)->acquire());
        $this->assertTrue($store->lock('lock-3', 60)->acquire());
    }

    public function testFlushLocksDoesNotAffectNonLockKeys(): void
    {
        $store = $this->getStoreWithSeparateLockStorage();
        $key = 'lock-flush-' . Str::random(16);

        try {
            $this->assertTrue($store->tryPut($key, 'bar', 60));
            $this->assertTrue($store->lock('lock-1', 60)->acquire());

            $store->flushLocks();

            $this->assertSame('bar', $store->get($key));
        } finally {
            $store->forget($key);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testLockOperationsRejectATransactionOpenOnTheLockConnection(bool $separate): void
    {
        $store = $separate ? $this->getStoreWithSeparateLockStorage() : Cache::build(['driver' => 'redis']);
        $this->assertTrue($store->lock('held', 60)->acquire());

        // Creating a lock or funnel runs no command, so it may happen before the transaction.
        $lock = $store->lock('foo');
        $funnel = $store->funnel('bar')->limit(1)->releaseAfter(60)->block(0);

        if ($separate) {
            $store->getStore()->connection()->transaction(function () use ($store): void {
                $this->assertTrue($store->lock('baz', 60)->get());
            });
        }

        foreach (['lock' => $lock->get(...), 'funnel' => $funnel->acquire(...), 'lock flush' => $store->flushLocks(...)] as $name => $operation) {
            // The rejection is caught inside the callback so EXEC still runs anything that was queued.
            $store->getStore()->lockConnection()->transaction(function () use ($name, $operation): void {
                try {
                    $operation();
                    $this->fail("The {$name} was not rejected.");
                } catch (LogicException) {
                }
            });
        }

        // Nothing was queued: the forever lock and the funnel slot are free, and the held lock remains.
        $this->assertTrue($store->lock('foo')->get());
        $funnel->acquire()->release();
        $this->assertFalse($store->lock('held', 60)->get());
    }

    #[WithConfig('database.redis.options.prefix', 'app_*:')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSharedConnectionKeepsValuesAndOtherStoresLocksIsolated(bool $indexed): void
    {
        if ($indexed) {
            $this->skipIfHashFieldExpirationUnsupported();
        }
        $cache = Cache::build(['driver' => 'redis', 'prefix' => 'cache?:', 'tags' => $indexed]);
        $other = Cache::build(['driver' => 'redis', 'prefix' => 'cache1:']);

        $this->assertTrue($cache->lock('reports')->get());
        $cache->put('reports', 'daily', ttl: null);
        $cache->forget('reports');
        $this->assertFalse($cache->lock('reports')->get());

        $cache->put('reports', 'weekly', ttl: null);
        $this->assertTrue($other->lock('reports')->get());
        $funnel = $cache->funnel('exports')->limit(1)->block(0);
        $lease = $funnel->acquire();

        $other->put('reports', 'monthly', ttl: null);
        $cache->put('latest', 'today', null, tags: $indexed ? ['reports'] : null);
        $cache->flush();
        $this->assertNull($cache->get('reports'));
        $this->assertNull($cache->get('latest'));
        if ($indexed) {
            $this->assertSame(0, $cache->getStore()->flushStaleTags()['hashes_scanned']);
        }
        $this->assertSame('monthly', $other->get('reports'));
        $this->assertFalse($cache->lock('reports')->get());
        $this->assertTrue($lease->release());

        $lease = $funnel->acquire();
        $cache->put('reports', 'weekly', ttl: null);
        $cache->flushLocks();
        $this->assertFalse($lease->release());
        $this->assertSame('weekly', $cache->get('reports'));
        $this->assertFalse($other->lock('reports')->get());
        $this->assertTrue($cache->lock('reports')->get());
        $funnel->acquire()->release();
    }

    /**
     * Get a store with cache entries and locks in separate Redis databases.
     */
    protected function getStoreWithSeparateLockStorage(): Repository
    {
        if ($this->usingRedisCluster()) {
            $this->markTestSkipped('Separate lock storage requires two Redis databases; the test Cluster provides only database zero.');
        }

        // Only the worker-owned database may be flushed. The shared secondary
        // database holds cache entries, which the test removes individually.
        $connection = config('database.redis.default');
        $connection['database'] = $this->getSecondaryRedisDb();

        config([
            'database.redis.lock_flush_cache' => $connection,
            'cache.stores.redis.connection' => 'lock_flush_cache',
            'cache.stores.redis.lock_connection' => 'default',
        ]);

        return Cache::store('redis');
    }
}

enum RedisTaggedCacheTestKey: string
{
    case Person1 = 'person-1';
}
