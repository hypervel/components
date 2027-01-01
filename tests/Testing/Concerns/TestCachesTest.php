<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Concerns;

use Generator;
use Hypervel\Cache\CacheManager;
use Hypervel\Config\Repository as Config;
use Hypervel\Container\Container;
use Hypervel\Foundation\Application;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\ParallelTesting as ParallelTestingFacade;
use Hypervel\Testing\Concerns\TestCaches;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Testing\ParallelTestingServiceProvider;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function array_key_exists;

class TestCachesTest extends TestCase
{
    private mixed $originalParallelTesting;

    protected function setUp(): void
    {
        $this->originalParallelTesting = $_SERVER['HYPERVEL_PARALLEL_TESTING'] ?? null;

        parent::setUp();

        Container::setInstance($container = new Application);

        Facade::setFacadeApplication($container);

        $container->singleton('config', fn () => new Config([
            'cache' => [
                'prefix' => 'myapp_cache_',
                'stores' => ['redis.signals' => ['driver' => 'redis', 'prefix' => 'signals:']],
            ],
            'rate-limiter' => [
                'prefix' => 'myapp_limiter_',
            ],
        ]));

        $container->singleton(ParallelTesting::class, fn ($app) => new ParallelTesting($app));

        $_SERVER['HYPERVEL_PARALLEL_TESTING'] = 1;
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        ParallelTestingFacade::clearResolvedInstance();
        Facade::setFacadeApplication(null);

        if ($this->originalParallelTesting === null) {
            unset($_SERVER['HYPERVEL_PARALLEL_TESTING']);
        } else {
            $_SERVER['HYPERVEL_PARALLEL_TESTING'] = $this->originalParallelTesting;
        }

        parent::tearDown();
    }

    #[DataProvider('cachePrefixes')]
    public function testCachePrefixAppendsToken(string $prefix, string $token, string $expected): void
    {
        Container::getInstance()->make('config')->set('cache.prefix', $prefix);
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => $token);

        $this->assertSame($expected, $this->getParallelSafeCachePrefix());
    }

    public static function cachePrefixes(): Generator
    {
        yield 'with prefix' => ['myapp_cache_', '5', 'myapp_cache_test_5_'];
        yield 'empty prefix' => ['', '3', 'test_3_'];
    }

    public function testCachePrefixReflectsCurrentToken(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '1');

        $this->getParallelSafeCachePrefix();

        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '2');

        $this->assertSame('myapp_cache_test_2_', $this->getParallelSafeCachePrefix());
    }

    public function testCachePrefixDoesNotReuseCustomPrefixFromPreviousCall(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '1');

        Container::getInstance()->make('config')->set('cache.prefix', 'custom_cache_');

        $this->assertSame('custom_cache_test_1_', $this->getParallelSafeCachePrefix());

        Container::getInstance()->make('config')->set('cache.prefix', 'myapp_cache_');

        $this->assertSame('myapp_cache_test_1_', $this->getParallelSafeCachePrefix());
    }

    public function testCachePrefixDoesNotDoubleAppendToken(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '1');
        Container::getInstance()->make('config')->set('cache.prefix', 'myapp_cache_test_1_');

        $this->assertSame('myapp_cache_test_1_', $this->getParallelSafeCachePrefix());
    }

    public function testSwitchToCachePrefixUpdatesConfig(): void
    {
        $this->switchToCachePrefix('new_prefix_');

        $this->assertSame('new_prefix_', Container::getInstance()->make('config')->get('cache.prefix'));
    }

    public function testBootTestCacheRegistersBootingCallback(): void
    {
        $container = Container::getInstance();
        $container->make(ParallelTesting::class)->resolveTokenUsing(fn () => '7');

        (new ParallelTestingServiceProvider($container))->register();

        $this->assertSame('myapp_cache_', $container->make('config')->string('cache.prefix'));
        $this->assertSame('myapp_limiter_', $container->make('config')->string('rate-limiter.prefix'));
        $container->boot();
        $this->assertSame('myapp_cache_test_7_', $container->make('config')->string('cache.prefix'));
        $this->assertSame('myapp_limiter_test_7_', $container->make('config')->string('rate-limiter.prefix'));
        $this->assertSame('signals:test_7_', $container->make('config')->array('cache.stores')['redis.signals']['prefix']);
    }

    public function testBootTestCacheSkipsIsolationIfOptedOut(): void
    {
        Container::getInstance()->make(ParallelTesting::class)->resolveTokenUsing(fn () => '7');

        $instance = $this->makeTestCachesInstance();

        (new ReflectionMethod($instance, 'bootTestCache'))->invoke($instance);

        $hadValue = array_key_exists('HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE', $_SERVER);
        $original = $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE'] ?? null;

        try {
            $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE'] = '1';

            Container::getInstance()->boot();

            $this->assertSame('myapp_cache_', Container::getInstance()->make('config')->get('cache.prefix'));
            $this->assertSame('myapp_limiter_', Container::getInstance()->make('config')->string('rate-limiter.prefix'));
        } finally {
            if ($hadValue) {
                $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE'] = $original;
            } else {
                unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_CACHE']);
            }
        }
    }

    public function testSwitchToCachePrefixDoesNotRemoveResolvedDrivers(): void
    {
        $container = Container::getInstance();

        $container->singleton('cache', fn ($app) => new CacheManager($app));
        $config = $container->make('config');

        $config->set('cache.default', 'array');
        $config->set('cache.stores.array', ['driver' => 'array']);

        $cache = $container->make('cache');
        $store = $cache->store();

        $this->switchToCachePrefix('new_prefix_');

        $this->assertSame($store, $cache->store());
    }

    /**
     * Get the prefix from the test cache concern.
     */
    protected function getParallelSafeCachePrefix(): string
    {
        $instance = $this->makeTestCachesInstance();

        $method = new ReflectionMethod($instance, 'parallelSafeCachePrefix');

        return $method->invoke($instance);
    }

    /**
     * Switch the prefix through the test cache concern.
     */
    protected function switchToCachePrefix(string $prefix): void
    {
        $instance = $this->makeTestCachesInstance();

        $method = new ReflectionMethod($instance, 'switchToCachePrefix');
        $method->invoke($instance, $prefix);
    }

    /**
     * Create an instance using the test cache concern.
     */
    protected function makeTestCachesInstance(): object
    {
        return new class {
            use TestCaches;

            public Application $app;

            /**
             * Create a new test cache concern instance.
             */
            public function __construct()
            {
                $this->app = Container::getInstance();
            }
        };
    }
}
