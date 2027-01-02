<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Redis;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Exceptions\ValueTooLargeForColumnException;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Foundation\Testing\Concerns\RequiresHashFieldExpiration;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Redis;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;

use function str_repeat;
use function ucfirst;

class TenantRedisTest extends TestCase
{
    use InteractsWithRedis;
    use RefreshDatabase;
    use RequiresHashFieldExpiration;
    use VerifiesDoubles;

    /**
     * Define the tenant Redis test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.swoole_tables.default.bytes' => 10240,
            'cache.stores.tenant-redis-backing' => [
                'driver' => 'redis',
                'connection' => 'default',
                'prefix' => 'cache?:',
            ],
            'cache.stores.tenant-redis' => [
                'driver' => 'tenant',
                'store' => 'tenant-redis-backing',
            ],
            'cache.stores.tenancy-stack-redis' => [
                'driver' => 'redis',
                'connection' => 'default',
            ],
            'cache.stores.tenancy-stack' => [
                'driver' => 'stack',
                'stores' => [
                    'swoole' => ['ttl' => 3],
                    'tenancy-stack-redis',
                ],
            ],
            'tenancy.cache.store' => 'tenancy-stack',
            'tenancy.redis.prefix' => 'tenant[1]',
            'tenancy.redis.purge_connections' => ['default'],
        ]);
    }

    /**
     * Assert the resolution stack refills its local layer and invalidates every layer.
     */
    public function testResolutionCacheUsesBothStackLayers(): void
    {
        $tenant = $this->tenant('stacked');
        $repository = $this->app->make(TenantRepository::class);
        $cache = $this->app->make(CacheFactory::class);
        $cacheKey = $repository->tenantCacheKey($tenant->id);
        $connection = Tenant::resolveConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertSame($tenant->id, $repository->findByKey($tenant->id)?->getTenantKey());
        $this->assertCount(1, $connection->getQueryLog());

        $swooleRecord = $cache->store('swoole')->get($cacheKey);
        $redisRecord = $cache->store('tenancy-stack-redis')->get($cacheKey);

        $this->assertIsArray($swooleRecord);
        $this->assertIsArray($redisRecord);
        $this->assertSame($tenant->id, $swooleRecord['value']['value']['id']);
        $this->assertSame($tenant->id, $redisRecord['value']['value']['id']);

        $cache->store('swoole')->forget($cacheKey);
        $connection->flushQueryLog();

        $this->assertSame($tenant->id, $repository->findByKey($tenant->id)?->getTenantKey());
        $this->assertSame([], $connection->getQueryLog());

        $refilledRecord = $cache->store('swoole')->get($cacheKey);
        $this->assertIsArray($refilledRecord);
        $this->assertSame($tenant->id, $refilledRecord['value']['value']['id']);

        $repository->forgetMany([$cacheKey]);

        $this->assertNull($cache->store('swoole')->get($cacheKey));
        $this->assertNull($cache->store('tenancy-stack-redis')->get($cacheKey));
    }

    /**
     * Assert negative tenant lookups round-trip through both stack layers.
     */
    public function testResolutionCachePreservesNegativeEntriesAcrossStackLayers(): void
    {
        $tenantKey = (string) Str::uuid7();
        $repository = $this->app->make(TenantRepository::class);
        $cache = $this->app->make(CacheFactory::class);
        $cacheKey = $repository->tenantCacheKey($tenantKey);
        $connection = Tenant::resolveConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertNull($repository->findByKey($tenantKey));
        $this->assertCount(1, $connection->getQueryLog());

        $swooleRecord = $cache->store('swoole')->get($cacheKey);
        $redisRecord = $cache->store('tenancy-stack-redis')->get($cacheKey);

        $this->assertIsArray($swooleRecord);
        $this->assertIsArray($redisRecord);
        $this->assertNull($swooleRecord['value']['value']);
        $this->assertNull($redisRecord['value']['value']);

        $cache->store('swoole')->forget($cacheKey);
        $connection->flushQueryLog();

        $this->assertNull($repository->findByKey($tenantKey));
        $this->assertSame([], $connection->getQueryLog());

        $refilledRecord = $cache->store('swoole')->get($cacheKey);
        $this->assertIsArray($refilledRecord);
        $this->assertNull($refilledRecord['value']['value']);

        $repository->forgetMany([$cacheKey]);

        $this->assertNull($cache->store('swoole')->get($cacheKey));
        $this->assertNull($cache->store('tenancy-stack-redis')->get($cacheKey));
    }

    /**
     * Assert oversized snapshots are reported and retained by no stack layer.
     */
    public function testResolutionCacheReportsOversizedSwooleSnapshots(): void
    {
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::type(ValueTooLargeForColumnException::class));
        $cache = new TenancyCache(
            $this->app->make(CacheFactory::class),
            $this->app->make(ConfigRepository::class),
            $exceptions,
            new ModelCacheCoordinator($this->app, allowStackStores: true),
        );
        $cacheKey = $this->app->make(TenantRepository::class)
            ->tenantCacheKey('oversized');

        $snapshot = ['settings' => str_repeat('x', 12 * 1024)];
        $reads = 0;
        $this->assertSame($snapshot, $cache->remember($cacheKey, static fn () => new Tenant, static function () use (&$reads, $snapshot): array {
            ++$reads;
            return $snapshot;
        }));
        $this->assertSame(1, $reads);

        $this->assertNull($this->app->make(CacheFactory::class)->store('swoole')->get($cacheKey));
        $this->assertNull($this->app->make(CacheFactory::class)->store('tenancy-stack-redis')->get($cacheKey));
    }

    public function testOneClusterReplicaReaderFollowsTheCurrentTenant(): void
    {
        if (! $this->usingRedisCluster()) {
            $this->markTestSkipped('Cluster read routing requires Redis Cluster.');
        }
        $this->skipIfHashFieldExpirationUnsupported();
        $readerName = $this->createRedisConnectionWithOptions('catalog_reader', [
            'read_routing' => 'primary_and_replicas',
        ]);
        config([
            'cache.stores.tenant-redis-backing.tags' => true,
            'cache.stores.tenant-redis-backing.replica_connection' => $readerName,
        ]);

        $manager = $this->app->make(CacheManager::class);
        $cache = $manager->store('tenant-redis');
        $reader = $manager->replicaReader('tenant-redis');
        $tenancy = $this->app->make(TenancyManager::class);
        $first = $this->tenant('first');
        $second = $this->tenant('second');

        $tenancy->setTenant($first);
        $cache->put('item', 'first', null, tags: ['catalog']);
        $this->assertSame('first', $reader->get('item'));
        $tenancy->setTenant($second);
        $this->assertNull($reader->get('item'));
        $cache->put('item', 'second', null, tags: ['catalog']);
        $this->assertSame(['item' => 'second', 'missing' => null], $reader->getMany(['item', 'missing']));
        $cache->invalidateTags(['catalog']);

        $tenancy->setTenant($first);
        $this->assertSame(['item' => 'first'], $reader->getMany(['item']));
        $this->assertSame('first', $cache->get('item'));
    }

    /**
     * Assert purge removes only the target tenant's Redis state.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([true, true])]
    public function testPurgeRemovesOnlyTheTargetTenantRedisNamespaces(bool $separateLocks, bool $indexed = false): void
    {
        $tags = null;
        if ($indexed) {
            $this->skipIfHashFieldExpirationUnsupported();
            config(['cache.stores.tenant-redis-backing.tags' => true]);
            $tags = ['settings'];
        }

        if ($separateLocks) {
            config(['cache.stores.tenant-redis-backing.lock_connection' => $this->createRedisConnectionWithOptions(
                'tenant_locks',
                ['prefix' => 'locks*:'],
            )]);
        }

        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->app->make(CacheFactory::class)
            ->store('tenant-redis');

        $tenancy->setTenant($first);
        $this->assertTrue($cache->lock('work')->get());
        $cache->flush();
        $this->assertFalse($cache->lock('work')->get());
        $cache->put('settings', 'first-cache', ttl: null, tags: $tags);
        Redis::set(tenant_scoped_key('raw'), 'first-raw');
        $firstRawKey = tenant_scoped_key('raw');
        $generated = Redis::funnel(tenant_scoped_key('exports'))->limit(1)->releaseAfter(0)->acquire();
        $explicit = Redis::funnel(tenant_scoped_key('{exports}'))->limit(1)->releaseAfter(0)->acquire();
        Redis::set('unrelated:' . $firstRawKey, 'keep');
        $otherCacheKey = 'cache1:' . tenant_scoped_key('settings');
        $otherRawKey = "tenant1:{$first->id}:raw";
        Redis::set($otherCacheKey, 'other-cache');
        Redis::set($otherRawKey, 'other-raw');

        $tenancy->setTenant($second);
        $this->assertTrue($cache->lock('work')->get());
        $cache->put('settings', 'second-cache', ttl: null, tags: $tags);
        Redis::set(tenant_scoped_key('raw'), 'second-raw');
        $secondRawKey = tenant_scoped_key('raw');
        $otherLease = Redis::funnel(tenant_scoped_key('exports'))->limit(1)->releaseAfter(0)->acquire();

        $this->app->make(TenantExternalStatePurger::class)
            ->deleteExternalState($first);

        $this->assertSame($second->id, $tenancy->tenantKey());

        $tenancy->setTenant($first);
        $this->assertTrue($cache->lock('work')->get());
        $this->assertNull($cache->get('settings'));
        $this->assertNull(Redis::get($firstRawKey));
        $this->assertFalse($generated->release());
        $this->assertFalse($explicit->release());
        $this->assertTrue($otherLease->release());
        $this->assertSame('keep', Redis::get('unrelated:' . $firstRawKey));

        $tenancy->setTenant($second);
        $this->assertFalse($cache->lock('work')->get());
        $this->assertSame('second-cache', $cache->get('settings'));
        $this->assertSame('second-raw', Redis::get($secondRawKey));
        $this->assertSame('other-cache', Redis::get($otherCacheKey));
        $this->assertSame('other-raw', Redis::get($otherRawKey));
        if ($indexed) {
            $backing = $this->app->make(CacheFactory::class)->store('tenant-redis-backing')->getStore();
            $this->assertSame(1, $backing->flushStaleTags()['hashes_scanned']);
            $cache->invalidateTags(['settings']);
            $this->assertNull($cache->get('settings'));
        }
    }

    /**
     * Create an active tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }
}
