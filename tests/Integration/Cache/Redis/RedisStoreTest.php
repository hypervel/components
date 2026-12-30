<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use DateInterval;
use DateTime;
use DateTimeInterface;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgetFailed;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\Redis\Operations\AllTag\Flush;
use Hypervel\Cache\Redis\Operations\AllTag\GetEntries;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RuntimeException;
use UnitEnum;

use function defined;
use function microtime;
use function sleep;
use function time;

class RedisStoreTest extends TestCase
{
    use InteractsWithRedis;
    use VerifiesDoubles;

    public function testCacheTtl(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        while ((microtime(true) - time()) > 0.5 && (microtime(true) - time()) < 0.6);

        $store->put('hello', 'world', 1);
        $putAt = microtime(true);

        Sleep::for(600)->milliseconds();
        $this->assertTrue((microtime(true) - $putAt) < 1);
        $this->assertSame('world', $store->get('hello'));

        // Although this key expires after exactly 1 second, Redis has a
        // 0-1 millisecond error rate on expiring keys (as of Redis 2.6) so
        // for a non-flakey test we need to account for the millisecond.
        // see: https://redis.io/commands/expire/
        while ((microtime(true) - $putAt) < 1.001);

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

    #[TestWith(['hypervel_cache_'])]
    #[TestWith(['hypervel-cache-'])]
    public function testTagsCanBeAccessed(string $cachePrefix): void
    {
        config(['cache.prefix' => $cachePrefix]);

        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['people', 'author'])->put('name', 'Sally', 5);
        Cache::store('redis')->tags(['people', 'author'])->put('age', 30, 5);

        $this->assertSame('Sally', Cache::store('redis')->tags(['people', 'author'])->get('name'));
        $this->assertEquals(30, Cache::store('redis')->tags(['people', 'author'])->get('age'));

        Cache::store('redis')->tags(['people', 'author'])->flush();

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
    }

    public function testTagEntriesCanBeStoredForever(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['people', 'author'])->put('name', 'Sally', ttl: null);
        Cache::store('redis')->tags(['people', 'author'])->put('age', 30, ttl: null);

        $this->assertSame('Sally', Cache::store('redis')->tags(['people', 'author'])->get('name'));
        $this->assertEquals(30, Cache::store('redis')->tags(['people', 'author'])->get('age'));

        Cache::store('redis')->tags(['people', 'author'])->flush();

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
    }

    public function testTagEntriesCanBeIncremented(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['votes'])->put('person-1', 0, 5);
        Cache::store('redis')->tags(['votes'])->increment('person-1');
        Cache::store('redis')->tags(['votes'])->increment('person-1');

        $this->assertEquals(2, Cache::store('redis')->tags(['votes'])->get('person-1'));

        Cache::store('redis')->tags(['votes'])->decrement('person-1');
        Cache::store('redis')->tags(['votes'])->decrement('person-1');

        $this->assertEquals(0, Cache::store('redis')->tags(['votes'])->get('person-1'));
    }

    public function testTagEntriesCanBeDecrementedUsingEnumKeys(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['votes'])->put(RedisTaggedCacheTestKey::Person1, 2, 5);
        Cache::store('redis')->tags(['votes'])->decrement(RedisTaggedCacheTestKey::Person1);

        $this->assertEquals(1, Cache::store('redis')->tags(['votes'])->get(RedisTaggedCacheTestKey::Person1));

        Cache::store('redis')->tags(['votes'])->flush();

        $this->assertNull(Cache::store('redis')->tags(['votes'])->get(RedisTaggedCacheTestKey::Person1));
    }

    public function testIncrementedTagEntriesProperlyTurnStale(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['votes'])->add('person-1', 0, $seconds = 1);
        Cache::store('redis')->tags(['votes'])->increment('person-1');
        Cache::store('redis')->tags(['votes'])->increment('person-1');

        sleep(2);

        Cache::store('redis')->tags(['votes'])->flushStale();

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
    }

    public function testPastTtlTagEntriesAreNotAdded(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['votes'])->add('person-1', 0, new DateTime('yesterday'));

        $value = Cache::store('redis')->tags(['votes'])->get('person-1');
        $this->assertNull($value);

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
    }

    public function testPutPastTtlTagEntriesProperlyTurnStale(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['votes'])->put('person-1', 0, new DateTime('yesterday'));
        Cache::store('redis')->tags(['votes'])->flushStale();

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
    }

    public function testTagsCanBeFlushedBySingleKey(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['people', 'author'])->put('person-1', 'Sally', 5);
        Cache::store('redis')->tags(['people', 'artist'])->put('person-2', 'John', 5);

        Cache::store('redis')->tags(['artist'])->flush();

        $this->assertSame('Sally', Cache::store('redis')->tags(['people', 'author'])->get('person-1'));
        $this->assertNull(Cache::store('redis')->tags(['people', 'artist'])->get('person-2'));

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(3, $keyCount); // Sets for people, authors, and actual entry for Sally
    }

    public function testStaleEntriesCanBeFlushed(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['people', 'author'])->put('person-1', 'Sally', 1);
        Cache::store('redis')->tags(['people', 'artist'])->put('person-2', 'John', 1);

        sleep(2);

        // Add a non-stale entry to people...
        Cache::store('redis')->tags(['people', 'author'])->put('person-3', 'Jennifer', 5);

        Cache::store('redis')->tags(['people'])->flushStale();

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(4, $keyCount); // Sets for people, authors, and artists + individual entry for Jennifer
    }

    public function testTouchedTagEntriesAreNotConsideredStale(): void
    {
        Cache::store('redis')->flush();

        Cache::store('redis')->tags(['people'])->put('person-1', 'Sally', 1);
        $tagged = Cache::store('redis')->tags(['people']);
        $before = time();
        $this->assertTrue($tagged->touch('person-1', 30));
        $after = time();

        $store = Cache::store('redis')->getStore();
        $score = (int) $store->connection()->zScore(
            $store->getPrefix() . $tagged->getTags()->tagIds()[0],
            $tagged->taggedItemKey('person-1'),
        );
        $this->assertGreaterThanOrEqual($before + 30, $score);
        $this->assertLessThanOrEqual($after + 31, $score);

        sleep(2);

        Cache::store('redis')->tags(['people'])->flushStale();

        $this->assertSame('Sally', Cache::store('redis')->tags(['people'])->get('person-1'));

        Cache::store('redis')->tags(['people'])->flush();

        $this->assertNull(Cache::store('redis')->tags(['people'])->get('person-1'));

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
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
        if (! defined('Redis::OPT_PACK_IGNORE_NUMBERS')) {
            $this->markTestSkipped('PhpRedis does not support OPT_PACK_IGNORE_NUMBERS.');
        }

        $connection = $this->createRedisConnectionWithOptions('cache_serialized', [
            'serializer' => Redis::SERIALIZER_PHP,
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

    public function testTagsCanBeFlushedWithLargeNumberOfKeys(): void
    {
        Cache::store('redis')->flush();

        $tags = ['large-test-' . time()];

        for ($i = 1; $i <= 5000; ++$i) {
            Cache::store('redis')->tags($tags)->put("key:{$i}", "value:{$i}", 300);
        }

        $this->assertSame('value:1', Cache::store('redis')->tags($tags)->get('key:1'));
        $this->assertSame('value:2500', Cache::store('redis')->tags($tags)->get('key:2500'));
        $this->assertSame('value:5000', Cache::store('redis')->tags($tags)->get('key:5000'));

        Cache::store('redis')->tags($tags)->flush();

        $this->assertNull(Cache::store('redis')->tags($tags)->get('key:1'));
        $this->assertNull(Cache::store('redis')->tags($tags)->get('key:2500'));
        $this->assertNull(Cache::store('redis')->tags($tags)->get('key:5000'));

        $keyCount = Cache::store('redis')->getStore()->connection()->keys('*');
        $this->assertCount(0, $keyCount);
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
        $this->assertSame(4, $store->decrement('count', 2));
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

    public function testFlushStaleTagsRemovesExpiredEntriesAndStopsScanning(): void
    {
        $store = Cache::store('redis');

        $store->flush();

        // Backdate membership scores while leaving Redis values alive, so pruning
        // must remove expired scores rather than relying on orphan cleanup.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinutes(5));

        try {
            $store->tags(['foo'])->put('expired', 'value', 60);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $store->tags(['foo'])->put('fresh', 'value', 3600);

        $tagSet = $store->getStore()->getPrefix() . '_all:tag:foo:entries';

        $this->assertSame(2, $store->getStore()->connection()->zcard($tagSet));

        // The scan has to recognize it is back at its starting cursor, or this never returns...
        $store->getStore()->flushStaleTags();

        $this->assertSame(1, $store->getStore()->connection()->zcard($tagSet));
        $this->assertSame('value', $store->tags(['foo'])->get('fresh'));
    }

    #[WithConfig('database.redis.options.prefix', 'app_')]
    #[WithConfig('database.redis.options.scan', Redis::SCAN_PREFIX)]
    public function testFlushStaleTagsDoesNotDoublePrefixTheMatchPatternWithScanPrefix(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinutes(5));

        try {
            $store->tags(['foo'])->put('expired', 'value', 60);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $tagSet = $store->getStore()->getPrefix() . '_all:tag:foo:entries';
        $connection = $store->getStore()->connection();

        $this->assertSame(1, $connection->zcard($tagSet));

        $store->getStore()->flushStaleTags();

        $this->assertSame(0, $connection->zcard($tagSet));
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

    public function testTaggedValuesStoredManyForeverCanBeFlushed(): void
    {
        $store = Cache::store('redis');
        $store->flush();

        $store->tags(['people'])->putMany(['person-1' => 'Sally', 'person-2' => 'John'], ttl: null);
        $this->assertSame(['person-1' => 'Sally', 'person-2' => 'John'], $store->tags(['people'])->many(['person-1', 'person-2']));

        $store->tags(['people'])->flush();

        $this->assertSame(['person-1' => null, 'person-2' => null], $store->tags(['people'])->many(['person-1', 'person-2']));
    }

    public function testDeletingManyMemoizedTaggedValuesDeletesThem(): void
    {
        Cache::store('redis')->flush();

        $memoized = Cache::memo('redis')->tags(['people']);
        $memoized->putMany(['person-1' => 'Sally', 'person-2' => 'John'], 60);
        $this->assertSame('Sally', $memoized->get('person-1'));

        $memoized->forgetMany(['person-1', 'person-2']);

        $this->assertNull($memoized->get('person-1'));
        $this->assertNull(Cache::store('redis')->tags(['people'])->get('person-1'));
    }

    public function testRepositoriesThatOverrideTryPutOrForgetStillSeeEachKey(): void
    {
        $repository = new class(Cache::store('redis')->getStore()) extends Repository {
            public array $calls = [];

            public function tryPut(UnitEnum|string $key, mixed $value, DateInterval|DateTimeInterface|int|null $ttl): bool
            {
                $this->calls[] = "forever {$key}";

                return parent::tryPut($key, $value, $ttl);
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

    public function testFlushingManyTagsOnlyPassesEachEntrysOwnTagToTheScript(): void
    {
        // Hypervel runs flush scripts on the raw connection, which dispatches no command events,
        // so the per-script arguments are asserted in Cache\Redis\Operations\AllTag\FlushTest.
        $store = Cache::store('redis');
        $connection = $store->getStore()->connection();

        $store->flush();

        $prefix = $store->getStore()->getPrefix();

        $store->tags(['people'])->put('person-1', 'Sally', 300);
        $store->tags(['people', 'artist'])->put('person-2', 'John', 300);
        $store->tags(['artist'])->put('person-3', 'Taylor', ttl: null);
        $store->tags(['other'])->put('person-4', 'Abigail', 300);

        $store->tags(['people', 'artist', 'empty-1', 'empty-2'])->flush();

        $this->assertNull($store->tags(['people'])->get('person-1'));
        $this->assertNull($store->tags(['people', 'artist'])->get('person-2'));
        $this->assertNull($store->tags(['artist'])->get('person-3'));
        $this->assertSame('Abigail', $store->tags(['other'])->get('person-4'));
        $this->assertSame(0, $connection->zcard($prefix . '_all:tag:people:entries'));
        $this->assertSame(0, $connection->zcard($prefix . '_all:tag:artist:entries'));
        $this->assertSame(1, $connection->zcard($prefix . '_all:tag:other:entries'));
    }

    public function testFlushingTagsWhileASharedKeyIsRewrittenLeavesNoLiveValueUnindexed(): void
    {
        $store = Cache::store('redis');
        $connection = $store->getStore()->connection();

        $store->flush();

        $prefix = $store->getStore()->getPrefix();

        $store->tags(['people', 'artist'])->put('person', 'Sally', ttl: null);

        // Hypervel's flush scripts dispatch no command events, so the rewrite happens when the
        // second tag's entries are requested, after the first tag's script has run.
        $context = $store->getStore()->getContext();
        $scanner = new GetEntries($context);
        $requests = 0;
        $entries = Double::for(GetEntries::class)->strict();
        $entries->expects('execute')
            ->times(2)
            ->resolves(function (array $tagIds) use ($scanner, $store, &$requests): LazyCollection {
                if (++$requests === 2) {
                    $store->tags(['people', 'artist'])->put('person', 'John', ttl: null);
                }

                return $scanner->execute($tagIds);
            });

        (new Flush($context, $entries))->execute($store->tags(['people', 'artist'])->getTags()->tagIds());

        $itemKey = $store->tags(['people', 'artist'])->taggedItemKey('person');

        if ($store->tags(['people', 'artist'])->get('person') !== null) {
            $this->assertContains($itemKey, $connection->zrange($prefix . '_all:tag:people:entries', 0, -1));
            $this->assertContains($itemKey, $connection->zrange($prefix . '_all:tag:artist:entries', 0, -1));
        }

        $store->tags(['people'])->flush();
        $store->tags(['artist'])->flush();

        $this->assertNull($store->tags(['people', 'artist'])->get('person'));
        $this->assertSame(0, $connection->zcard($prefix . '_all:tag:people:entries'));
        $this->assertSame(0, $connection->zcard($prefix . '_all:tag:artist:entries'));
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
    public function testSharedConnectionKeepsValuesAndOtherStoresLocksIsolated(): void
    {
        $cache = Cache::build(['driver' => 'redis', 'prefix' => 'cache?:']);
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
        $cache->tags(['reports'])->put('latest', 'today', ttl: null);
        $cache->flush();
        $this->assertNull($cache->get('reports'));
        $this->assertNull($cache->tags(['reports'])->get('latest'));
        $this->assertSame(0, $cache->getStore()->connection()->exists('cache?:_all:tag:reports:entries'));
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
