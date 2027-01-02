<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\CanPruneStaleTags;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function array_keys;

class PruneStaleTagsCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testManualPruningUsesConfiguredNamesEvenWhenSchedulingIsDisabled(): void
    {
        $store = Double::for(CustomPrunableStore::class)->strict();
        $store->allows('supportsTags')->returns(true);
        $store->expects('flushStaleTags')->times(2)->returns(['orphans_removed' => 5]);
        $this->app->make(CacheManager::class)->extend('custom', static fn () => new Repository($store));
        config([
            'cache.default' => 'file',
            'cache.stores.custom-redis' => ['driver' => 'custom'],
            'cache.pruning.stale_tags.enabled' => false,
            'cache.pruning.stale_tags.stores' => ['custom-redis'],
        ]);

        $this->artisan('cache:prune-stale-tags')
            ->assertOutputContains('Orphans Removed')
            ->assertSuccessful();
        $this->artisan('cache:prune-stale-tags custom-redis custom-redis')
            ->assertOutputContains('Stale cache tags pruned from [custom-redis].')
            ->assertSuccessful();
    }

    public function testAPlainFinalTargetPreventsEarlierPruning(): void
    {
        $store = Double::for(RedisStore::class)->strict();
        $store->allows('supportsTags')->returns(true);
        $store->expects('flushStaleTags')->never();
        $this->app->make(CacheManager::class)->extend('custom', static fn () => new Repository($store));
        config(['cache.stores.custom-redis' => ['driver' => 'custom']]);

        $this->artisan('cache:prune-stale-tags custom-redis file')
            ->assertOutputContains('Cache store [file] does not support pruning stale tags.')
            ->assertFailed();
    }

    public function testAnUnknownStoreFailsBeforeEarlierStoresArePruned(): void
    {
        config(['cache.stores.redis.tags' => true]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Cache store [unknown] is not defined.');
        (void) $this->artisan('cache:prune-stale-tags redis unknown');
    }

    public function testMalformedStackCannotBePrunedAsAPartialList(): void
    {
        config([
            'cache.stores.redis.tags' => true,
            'cache.stores.catalog' => ['driver' => 'stack', 'stores' => ['redis', false]],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty store names');
        $this->app->make(CacheManager::class)->pruningStores('catalog', 'redis');
    }

    public function testScheduledStoreNamesCannotSelectAnUnrelatedNestedSetting(): void
    {
        config(['cache.stores' => [
            'catalog' => ['driver' => 'array', 'eu' => ['driver' => 'array']],
            'catalog.eu' => ['driver' => 'redis', 'tags' => true],
        ]]);
        $cache = $this->app->make(CacheManager::class);

        $this->assertSame(['catalog.eu'], $cache->indexedRedisStoreNames());
        $this->assertSame(['catalog.eu'], array_keys($cache->pruningStores('catalog.eu', 'redis')));
        $this->assertInstanceOf(RedisStore::class, $cache->store('catalog.eu')->getStore());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cache store [catalog.driver] is not defined.');
        $cache->store('catalog.driver');
    }

    public function testEmptyAutomaticSelectionFailsWithGuidance(): void
    {
        config([
            'cache.default' => 'nested',
            'cache.stores.nested' => ['driver' => 'stack', 'stores' => ['file', 'inner']],
            'cache.stores.inner' => ['driver' => 'stack', 'stores' => ['redis']],
            'cache.stores.redis.tags' => false,
        ]);

        $this->artisan('cache:prune-stale-tags')
            ->assertOutputContains('No indexed Redis cache stores selected. Name a store')
            ->assertFailed();
    }
}

interface CustomPrunableStore extends Store, CanPruneStaleTags
{
}
