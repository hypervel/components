<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\ConnectionPool\Events\ConnectionReleasing;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Parallel;
use Hypervel\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\CanceledException;

use function array_combine;
use function array_fill;
use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function count;
use function Hypervel\Coroutine\parallel;
use function range;

final class ConcurrencyIntegrationTest extends IndexedRedisCacheTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $connection = $config->string('cache.stores.redis.connection');
        $connections = $config->array('database.redis');
        $connections[$connection]['pool']['events'] = [ConnectionReleasing::class];
        $config->set('database.redis', $connections);
    }

    #[TestWith([60])]
    #[TestWith([null])]
    public function testOnlyTheWinningAddCanAssignTags(?int $ttl): void
    {
        $cache = $this->cache();
        $writers = new Parallel(5);
        for ($index = 0; $index < 10; ++$index) {
            $writers->add(fn (): bool => $cache->add('contested', "value-{$index}", $ttl, tags: ["tag-{$index}"]), $index);
        }

        $results = $writers->wait();
        $winners = array_keys($results, true, true);
        $this->assertCount(1, $winners);
        $winner = $winners[0];
        $cache->invalidateTags(array_map(static fn (int $index): string => "tag-{$index}", array_keys($results, false, true)));
        $this->assertSame("value-{$winner}", $cache->get('contested'));
        $cache->invalidateTags(["tag-{$winner}"]);
        $this->assertNull($cache->get('contested'));
    }

    #[TestWith([1])]
    #[TestWith([-1])]
    public function testParallelCountersKeepEveryUpdate(int $amount): void
    {
        $cache = $this->cache();
        $cache->put('counter', 0, 60, tags: ['counter']);
        $updates = new Parallel(5);
        for ($index = 0; $index < 100; ++$index) {
            $updates->add(fn (): int => $cache->increment('counter', $amount, tags: ['counter']));
        }
        $updates->wait();
        $this->assertSame(100 * $amount, $cache->integer('counter'));
        $cache->invalidateTags(['counter']);
        $this->assertNull($cache->get('counter'));
    }

    public function testOverlappingInvalidationsAndIndependentWrites(): void
    {
        $cache = $this->cache();
        $writers = new Parallel(5);
        $items = [];
        for ($index = 0; $index < 20; ++$index) {
            $key = "item-{$index}";
            $value = "value-{$index}";
            $items[$key] = $value;
            $writers->add(fn () => $cache->put($key, $value, 60, tags: ['shared', "unique-{$index}"]));
        }
        $writers->wait();
        $this->assertSame($items, $cache->getMany(array_keys($items)));

        $cache->put('independent', 'kept', 60, tags: ['other']);
        $first = array_combine(range(100, 149), range(100, 149));
        $second = array_combine(range(150, 199), range(150, 199));
        parallel([
            fn () => $cache->invalidateTags(['shared']),
            fn () => $cache->invalidateTags(['unique-5', 'unique-10']),
            fn () => $cache->putMany($first, 60, tags: ['batch']),
            fn () => $cache->putMany($second, 60, tags: ['batch']),
            fn () => $cache->increment('counter', 5, tags: ['other']),
        ]);

        $this->assertSame(array_fill_keys(array_keys($items), null), $cache->getMany(array_keys($items)));
        $this->assertSame('kept', $cache->get('independent'));
        $this->assertSame(5, $cache->integer('counter'));
        $this->assertSame(array_map('strval', $first + $second), $cache->getMany(array_map('strval', array_keys($first + $second))));
        $cache->invalidateTags(['batch']);
        $this->assertNull($cache->get('100'));
        $this->assertNull($cache->get('199'));
    }

    #[WithConfig('cache.stores.redis.prefix', '{race}:')]
    public function testReplacementAndLateWriteBetweenScanAndDeletion(): void
    {
        $cache = $this->cache();
        $cache->putMany(['early' => 'early', 'replaced' => 'old'], null, tags: ['race']);
        $pending = true;
        $this->app->make('events')->listen(ConnectionReleasing::class, static function () use ($cache, &$pending): void {
            if ($pending) {
                $pending = false;
                $cache->put('replaced', 'new', null, tags: ['current']);
                $cache->put('late', 'late', null, tags: ['race']);
            }
        });

        $cache->invalidateTags(['race']);
        $this->assertNull($cache->get('early'));
        $this->assertSame('new', $cache->get('replaced'));
        $this->assertSame('late', $cache->get('late'));
        $this->assertTrue($this->redis()->sIsMember($this->indexBucket('late') . 'registry', 'race'));
        $cache->invalidateTags(['race']);
        $this->assertNull($cache->get('late'));
        $cache->invalidateTags(['current']);
        $this->assertNull($cache->get('replaced'));
    }

    #[WithConfig('cache.stores.redis.prefix', '{people}:')]
    public function testRewriteBetweenOverlappingInvalidationsRemainsIndexed(): void
    {
        $cache = $this->cache();
        $cache->put('person', 'Sally', null, tags: ['people', 'artist']);
        $releases = 0;
        $this->app->make('events')->listen(ConnectionReleasing::class, static function () use ($cache, &$releases): void {
            // The first two borrows scan and delete the people page.
            if (++$releases === 2) {
                $cache->put('person', 'John', null, tags: ['people', 'artist']);
            }
        });

        $cache->invalidateTags(['people', 'artist']);
        $this->assertNull($cache->get('person'));
        $bucket = $this->indexBucket('person');
        $this->assertRedisKeyNotExists($bucket . 'r:person');
        $this->assertTrue($this->hasForwardField('people', 'person'));
        $cache->invalidateTags(['people', 'artist']);
        $this->assertRedisKeyNotExists($bucket . 'f:people');
        $this->assertRedisKeyNotExists($bucket . 'f:artist');
        $this->assertRedisKeyNotExists($bucket . 'registry');
    }

    #[WithConfig('cache.stores.redis.prefix', '{cancel}:')]
    public function testInterruptedInvalidationKeepsRemainingMembersDiscoverable(): void
    {
        $cache = $this->cache();
        $values = array_fill(0, 1001, 'value');
        $cache->putMany($values, null, tags: ['interrupted', 'other']);
        $exception = new CanceledException('Canceled after the first deletion');
        $releases = 0;
        $this->app->make('events')->listen(ConnectionReleasing::class, static function () use ($exception, &$releases): void {
            if (++$releases === 2) {
                throw $exception;
            }
        });

        try {
            $cache->invalidateTags(['interrupted']);
            $this->fail('The invalidation must propagate cancellation.');
        } catch (CanceledException $caught) {
            $this->assertSame($exception, $caught);
        }

        $bucket = $this->indexBucket('0');
        $remaining = $this->redis()->hLen($bucket . 'f:interrupted');
        $this->assertGreaterThan(0, $remaining);
        $this->assertLessThan(count($values), $remaining);
        $this->assertSame($remaining, count(array_filter($cache->getMany(array_map('strval', array_keys($values))))));
        $this->assertTrue($this->redis()->sIsMember($bucket . 'registry', 'interrupted'));
        $cache->invalidateTags(['other']);
        $this->assertSame($remaining, $this->redis()->hLen($bucket . 'f:interrupted'));
        $this->assertSame($remaining, $this->store()->flushStaleTags()['orphans_removed']);
        $this->assertRedisKeyNotExists($bucket . 'f:interrupted');
        $this->assertRedisKeyNotExists($bucket . 'registry');
    }
}
