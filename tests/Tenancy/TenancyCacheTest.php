<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;

class TenancyCacheTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert every operation resolves the currently configured store.
     */
    public function testResolvesTheConfiguredStoreForEveryOperation(): void
    {
        $first = Double::for(CacheRepository::class)->strict();
        $first->expects('get')->with('read')->returns('value');
        $second = Double::for(CacheRepository::class)->strict();
        $second->expects('put')->with('write', 'value', 60)->returns(true);
        $third = Double::for(CacheRepository::class)->strict();
        $third->expects('forget')->with('forget')->returns(true);
        $factory = Double::for(CacheFactory::class)->strict();
        $factory->expects('store')->with('first')->returns($first);
        $factory->expects('store')->with('second')->returns($second);
        $factory->expects('store')->with('third')->returns($third);
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->times(3)
            ->with('tenancy.cache.store')
            ->returns('first', 'second', 'third');
        $cache = new TenancyCache(
            $factory,
            $config,
            Double::for(ExceptionHandler::class)->strict(),
        );

        $this->assertSame('value', $cache->get('read'));
        $cache->put('write', 'value', 60);
        $cache->forget('forget');
    }

    /**
     * Assert cache lifetimes are read from the live configuration.
     */
    public function testReturnsConfiguredCacheLifetimes(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('integer')
            ->with('tenancy.cache.ttl')
            ->returns(300);
        $config->expects('integer')
            ->with('tenancy.cache.negative_ttl')
            ->returns(30);
        $cache = new TenancyCache(
            Double::for(CacheFactory::class)->strict(),
            $config,
            Double::for(ExceptionHandler::class)->strict(),
        );

        $this->assertSame(300, $cache->ttl());
        $this->assertSame(30, $cache->negativeTtl());
    }

    /**
     * Assert a failed cache write remains visible.
     */
    public function testReportsFalseCacheWrites(): void
    {
        $store = Double::for(CacheRepository::class)->strict();
        $store->expects('put')->with('key', 'value', 60)->returns(false);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')
            ->with(Argument::satisfies(
                static fn (mixed $exception): bool => $exception instanceof TenancyException
                    && $exception->getMessage() === 'Unable to write tenancy cache key [key].',
            ));

        $cache = $this->cache($store, $exceptions);

        $cache->put('key', 'value', 60);
    }

    /**
     * Assert cache read exceptions fall through as misses and remain visible.
     */
    public function testReportsCacheReadExceptions(): void
    {
        $failure = new RuntimeException('Cache unavailable.');
        $store = Double::for(CacheRepository::class)->strict();
        $store->expects('get')->with('key')->throws($failure);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::same($failure));

        $cache = $this->cache($store, $exceptions);

        $this->assertNull($cache->get('key'));
    }

    /**
     * Assert cache write exceptions remain visible.
     */
    public function testReportsCacheWriteExceptions(): void
    {
        $failure = new RuntimeException('Cache unavailable.');
        $store = Double::for(CacheRepository::class)->strict();
        $store->expects('put')->with('key', 'value', 60)->throws($failure);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::same($failure));

        $cache = $this->cache($store, $exceptions);

        $cache->put('key', 'value', 60);
    }

    /**
     * Assert cache invalidation exceptions remain visible.
     */
    public function testReportsCacheInvalidationExceptions(): void
    {
        $failure = new RuntimeException('Cache unavailable.');
        $store = Double::for(CacheRepository::class)->strict();
        $store->expects('forget')->with('key')->throws($failure);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::same($failure));

        $cache = $this->cache($store, $exceptions);

        $cache->forget('key');
    }

    /**
     * Assert an already-absent key is normal idempotent invalidation.
     */
    public function testDoesNotReportAbsentCacheKeys(): void
    {
        $store = Double::for(CacheRepository::class)->strict();
        $store->expects('forget')->with('key')->returns(false);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->never();

        $cache = $this->cache($store, $exceptions);

        $cache->forget('key');
    }

    /**
     * Create a tenancy cache using one backing store.
     */
    protected function cache(
        CacheRepository $store,
        ExceptionHandler $exceptions,
    ): TenancyCache {
        $factory = Double::for(CacheFactory::class)->strict();
        $factory->expects('store')
            ->with('array')
            ->returns($store);
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->with('tenancy.cache.store')
            ->returns('array');

        return new TenancyCache($factory, $config, $exceptions);
    }
}
