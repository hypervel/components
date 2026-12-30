<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tests\Cache\Fixtures\ExpectsReportedFailure;
use Hypervel\Tests\Cache\Fixtures\FailingWriteCoordinatorArrayStore;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

class TenancyCacheTest extends TestCase
{
    use ExpectsReportedFailure;
    use VerifiesDoubles;

    public function testSourceFailureIsNeverRetriedAsACacheOutage(): void
    {
        $reads = 0;
        $failure = new RuntimeException('Source unavailable.');
        try {
            $this->app->make(TenancyCache::class)->remember('tenant', static fn () => new Tenant, static function () use (&$reads, $failure): never {
                ++$reads;

                throw $failure;
            });
            $this->fail('Expected a source failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame(1, $reads);
    }

    public function testRejectedWritesAreReportedWithoutRepeatingTheDatabaseRead(): void
    {
        config()->set('cache.stores.rejecting', ['driver' => 'rejecting']);
        config()->set('tenancy.cache.store', 'rejecting');
        $this->app->make(CacheManager::class)->extend('rejecting', fn () => new CacheRepository(new FailingWriteCoordinatorArrayStore));
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $messages = [];
        $exceptions->expects('report')->times(2)->resolves(static function (RuntimeException $failure) use (&$messages): void {
            $messages[] = $failure->getMessage();
        });

        $cache = $this->app->make(TenancyCache::class, ['exceptions' => $exceptions]);
        $reads = 0;
        $read = static function () use (&$reads): int {
            return ++$reads;
        };
        $source = static fn () => new Tenant;

        $this->assertSame(1, $cache->remember('tenant', $source, $read));
        $this->assertSame(2, $cache->remember('tenant', $source, $read));
        $message = 'Cache store [rejecting] rejected put().';
        $this->assertSame([$message, $message], $messages);
    }

    public function testInvalidationTriesTheRemainingKeysAndPropagatesTheFirstFailure(): void
    {
        $failure = new RuntimeException('Cache unavailable.');
        $coordinator = Double::for(ModelCacheCoordinator::class)->strict();
        $store = $this->app->make(CacheFactory::class)->store('array');
        $coordinator->expects('invalidate')->with($store, 'first')->throws($failure);
        $coordinator->expects('invalidate')->with($store, 'second')->throws($this->expectReportedFailure('Another failed deletion.'));
        $cache = new TenancyCache(
            $this->app->make(CacheFactory::class),
            $this->app->make(Repository::class),
            $this->app->make(ExceptionHandler::class),
            $coordinator,
        );
        $this->expectExceptionObject($failure);
        $cache->forget(['first', 'second']);
    }

    public function testAnUnsupportedStackIsNotTreatedAsACacheOutage(): void
    {
        config()->set('cache.stores.uncapped', ['driver' => 'stack', 'stores' => ['array', 'worker-array']]);
        config()->set('tenancy.cache.store', 'uncapped');
        $this->expectException(UnsupportedModelCacheStoreException::class);
        $this->app->make(TenancyCache::class)->remember('tenant', static fn () => new Tenant, fn () => $this->fail('Unexpected fallback'));
    }

    public function testNegativeEntriesExpireAtTheirConfiguredLifetime(): void
    {
        $cache = $this->app->make(TenancyCache::class);
        $reads = 0;
        $read = static function () use (&$reads): ?string {
            return ++$reads === 1 ? null : 'found';
        };
        $source = static fn () => new Tenant;
        $this->assertNull($cache->remember('tenant', $source, $read));
        $this->assertNull($cache->remember('tenant', $source, $read));
        $this->travel(config()->integer('tenancy.cache.negative_ttl') + 1)->seconds();
        $this->assertSame('found', $cache->remember('tenant', $source, $read));
    }
}
