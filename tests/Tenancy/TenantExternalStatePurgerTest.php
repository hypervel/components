<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\RedisProxy;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Redis\Fixtures\FakeRedisClient;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class TenantExternalStatePurgerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert file cleanup delegates to the tenant filesystem driver.
     */
    public function testDeletesTenantFiles(): void
    {
        $tenant = $this->tenant();
        $filesystems = Double::for(TenantFilesystemDriver::class)->strict();
        $filesystems->expects('deleteTenantRoot')
            ->with(Argument::same($tenant));

        $this->externalState(filesystems: $filesystems)
            ->deleteFiles($tenant);
    }

    /**
     * Assert external cleanup covers every package-owned peripheral store.
     */
    public function testDeletesTenantExternalState(): void
    {
        $tenant = $this->tenant();
        $cache = Double::for(CacheFactory::class)->strict();
        $firstStore = Double::for(CacheRepository::class)->strict();
        $secondStore = Double::for(CacheRepository::class)->strict();
        $cache->expects('store')
            ->with('tenant')
            ->returns($firstStore);
        $cache->expects('store')
            ->with('tenant-secondary')
            ->returns($secondStore);
        $firstStore->expects('clear')->returns(true);
        $firstStore->expects('flushLocks')->returns(true);
        $secondStore->expects('clear')->returns(true);
        $secondStore->expects('flushLocks')->returns(true);

        $tenancy = $this->tenantContext($tenant);
        $tenancy->expects('tenantScopedKey')
            ->with('', $tenant->getTenantKey())
            ->returns('tenant:tenant-a:');

        $redis = Double::for(RedisFactory::class)->strict();
        $clients = [];
        foreach (['default', 'analytics'] as $connection) {
            $clients[] = $client = new FakeRedisClient(scanResults: [['keys' => [], 'iterator' => 0]]);
            $proxy = Double::for(RedisProxy::class)->strict();
            $redis->expects('connection')
                ->with($connection)
                ->returns($proxy);
            $proxy->expects('ensureNotQueueing')->returns($proxy);
            $proxy->expects('withConnection')
                ->with(Argument::type(Closure::class), false)
                ->resolves(static fn (Closure $callback): int => $callback((new PhpRedisConnectionStub)->setActiveConnection($client)));
        }

        $this->externalState(
            cache: $cache,
            redis: $redis,
            tenancy: $tenancy,
            cacheStores: [
                'global' => ['driver' => 'redis'],
                'tenant' => ['driver' => 'tenant'],
                'tenant-secondary' => ['driver' => 'tenant'],
            ],
            redisConnections: ['default', 'analytics'],
        )->deleteExternalState($tenant);

        foreach ($clients as $client) {
            $this->assertSame('*tenant:tenant-a:*', $client->getScanCalls()[0]['pattern']);
        }
    }

    /**
     * Assert a failed cache flush stops later cleanup and remains retryable.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testStopsExternalCleanupWhenACacheStoreCannotBeFlushed(bool $cleared): void
    {
        $tenant = $this->tenant();
        $cache = Double::for(CacheFactory::class)->strict();
        $store = Double::for(CacheRepository::class)->strict();
        $cache->expects('store')
            ->with('tenant')
            ->returns($store);
        $store->expects('clear')->returns($cleared);
        if ($cleared) {
            $store->expects('flushLocks')->returns(false);
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Retry the purge after repairing the cache store.',
        );

        $this->externalState(
            cache: $cache,
            tenancy: $this->tenantContext($tenant),
            cacheStores: ['tenant' => ['driver' => 'tenant']],
        )->deleteExternalState($tenant);
    }

    /**
     * Create the tenant external-state purger.
     *
     * @param array<string, mixed> $cacheStores
     * @param list<string> $redisConnections
     */
    private function externalState(
        ?CacheFactory $cache = null,
        ?RedisFactory $redis = null,
        ?TenantFilesystemDriver $filesystems = null,
        ?TenancyManager $tenancy = null,
        array $cacheStores = [],
        array $redisConnections = ['default'],
    ): TenantExternalStatePurger {
        $config = new Repository([
            'cache' => ['stores' => $cacheStores],
            'tenancy' => [
                'redis' => [
                    'purge_connections' => $redisConnections,
                ],
            ],
        ]);
        return new TenantExternalStatePurger(
            $config,
            $cache ?? Double::for(CacheFactory::class)->strict(),
            $redis ?? Double::for(RedisFactory::class)->strict(),
            $tenancy ?? Double::for(TenancyManager::class)->strict(),
            $filesystems ?? Double::for(TenantFilesystemDriver::class)->strict(),
        );
    }

    /**
     * Create a manager that requires the target tenant context.
     */
    private function tenantContext(Tenant $tenant): TenancyManager
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('forTenant')
            ->with(Argument::same($tenant), Argument::type(Closure::class))
            ->resolves(
                static fn (Tenant $target, Closure $callback): mixed => $callback(),
            );

        return $tenancy;
    }

    /**
     * Create a tenant fixture.
     */
    private function tenant(): Tenant
    {
        return (new Tenant)->setRawAttributes([
            'id' => 'tenant-a',
        ], true);
    }
}
