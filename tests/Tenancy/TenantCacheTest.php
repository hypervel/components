<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

use function array_fill_keys;
use function array_values;
use function ucfirst;

class TenantCacheTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.stores.tenant-backing' => [
                'driver' => 'array',
                'serialize' => false,
            ],
            'cache.stores.tenant' => [
                'driver' => 'tenant',
                'store' => 'tenant-backing',
            ],
        ]);
    }

    /**
     * Assert the tenant store fails without current tenant context.
     */
    public function testTenantStoreFailsWithoutContext(): void
    {
        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage('tenant cache store');

        $this->cache()->store('tenant')->get('settings');
    }

    /**
     * Assert a tenant-scoped write requires tenant context.
     */
    public function testTenantStoreWriteFailsWithoutContext(): void
    {
        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage('tenant cache store');

        $this->cache()->store('tenant')->putMany(['settings' => 'value'], 60);
    }

    /**
     * Assert an empty tenant-scoped write is a no-op without context.
     */
    public function testEmptyTenantStoreWriteIsANoOpWithoutContext(): void
    {
        $this->assertTrue(
            $this->cache()->store('tenant')->tryPutMany([], 60),
        );
    }

    /**
     * Assert values and locks use independent tenant namespaces.
     */
    public function testValuesAndLocksAreIsolatedByTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->cache()->store('tenant');

        $tenancy->setTenant($first);
        $cache->put('settings', 'first', 60);
        $firstLock = $cache->lock('deploy', 60);

        $this->assertTrue($firstLock->acquire());

        $tenancy->setTenant($second);

        $this->assertNull($cache->get('settings'));

        $secondLock = $cache->lock('deploy', 60);

        $this->assertTrue($secondLock->acquire());
        $cache->put('settings', 'second', 60);

        $tenancy->setTenant($first);

        $this->assertSame('first', $cache->get('settings'));

        $tenancy->setTenant($second);

        $this->assertSame('second', $cache->get('settings'));
        $this->assertTrue($secondLock->release());

        $tenancy->setTenant($first);

        $this->assertTrue($firstLock->release());
    }

    public function testIdenticalLabelsRemainIsolatedAcrossTenantSwitches(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->cache()->store('tenant');

        foreach ([$first, $second] as $tenant) {
            $tenancy->setTenant($tenant);
            $cache->putMany(['one' => 1, 'two' => 2], null, tags: ['reports']);
            $this->assertTrue($cache->add('three', 3, 60, tags: ['reports']));
            $this->assertSame(4, $cache->increment('four', 4, tags: ['reports']));
        }

        $keys = ['one', 'two', 'three', 'four'];
        $tenancy->setTenant($first);
        $cache->invalidateTags(['reports']);
        $this->assertSame(array_fill_keys($keys, null), $cache->getMany($keys));
        $tenancy->setTenant($second);
        $this->assertSame([1, 2, 3, 4], array_values($cache->getMany($keys)));
    }

    public function testAddStoresOnlyMissingKeys(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->cache()->store('tenant');

        $tenancy->setTenant($this->tenant('first'));

        $this->assertTrue($cache->add('settings', 'first', 60));
        $this->assertFalse($cache->add('settings', 'again', 60));
        $this->assertSame('first', $cache->get('settings'));

        $tenancy->setTenant($this->tenant('second'));

        $this->assertTrue($cache->add('settings', 'second', 60));
    }

    /**
     * Assert flushing the tenant store never clears another tenant.
     */
    public function testFlushClearsOnlyTheCurrentTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $cache = $this->cache()->store('tenant');

        $tenancy->setTenant($first);
        $cache->putMany(['one' => 1, 'two' => 2], 60);
        $this->assertTrue($cache->lock('work')->get());

        $tenancy->setTenant($second);
        $cache->putMany(['one' => 10, 'two' => 20], 60);
        $this->assertTrue($cache->lock('work')->get());

        $tenancy->setTenant($first);

        $backing = $this->cache()->store('tenant-backing');
        $backing->put('123', 'central', 60);
        $this->assertTrue($backing->lock('123')->get());
        $cache->flush();
        $this->assertFalse($cache->lock('work')->get());
        $cache->flushLocks();
        $this->assertTrue($cache->lock('work')->get());
        $this->assertFalse($backing->lock('123')->get());
        $this->assertSame('central', $backing->get('123'));
        $this->assertSame(
            ['one' => null, 'two' => null],
            $cache->many(['one', 'two']),
        );

        $tenancy->setTenant($second);

        $this->assertFalse($cache->lock('work')->get());
        $this->assertSame(
            ['one' => 10, 'two' => 20],
            $cache->many(['one', 'two']),
        );
    }

    /**
     * Return the cache manager.
     */
    protected function cache(): CacheFactory
    {
        return $this->app->make(CacheFactory::class);
    }

    /**
     * Create a tenant fixture.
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
