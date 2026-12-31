<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Listeners\RegisterSwooleMaintenanceTimers;
use Hypervel\Cache\SwooleStore;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\Timer;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Server as SwooleServer;
use Throwable;

use function array_column;
use function array_shift;
use function compact;
use function count;
use function in_array;

class RegisterSwooleMaintenanceTimersTest extends TestCase
{
    use VerifiesDoubles;

    public function testRegistersEvictionAndIntervalRefreshTimersForEachSwooleStoreOnWorkerZero(): void
    {
        $config = $this->config([
            'fast.local' => [
                'driver' => 'swoole',
                'eviction_interval' => 25000,
                'interval_refresh_interval' => 3000,
            ],
            '0' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
            'redis' => [
                'driver' => 'redis',
            ],
        ]);

        $cache = $this->managerWithSwooleStores('fast.local', '0');
        $timer = new FakeCoordinatorTimer;

        (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
            ->handle($this->workerEvent(workerId: 0));

        $this->assertSame([25.0, 3.0, 10.0, 1.0], array_column($timer->ticks, 'seconds'));
    }

    public function testDoesNotRegisterTimersOnOtherWorkers(): void
    {
        $cache = Double::for(CacheManager::class)->strict();
        $timer = new FakeCoordinatorTimer;

        (new RegisterSwooleMaintenanceTimers($cache, $timer, $this->config([])))
            ->handle($this->workerEvent(workerId: 1));

        $cache->unused();

        $this->assertSame([], $timer->ticks);
    }

    public function testTimerCallbacksCallTheConfiguredStore(): void
    {
        $config = $this->config([
            'fast' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
        ]);

        $store = Double::for(SwooleStore::class)->strict();
        $store->expects('evictRecords');
        $store->expects('refreshIntervalCaches');

        $repository = Double::for(CacheRepository::class)->strict();
        $repository->expects('getStore')->returns($store);

        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('hasCustomCreator')->with('swoole')->returns(false);
        $cache->expects('store')->with('fast')->returns($repository);

        $timer = new FakeCoordinatorTimer;

        (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
            ->handle($this->workerEvent(workerId: 0));

        $timer->ticks[0]['callback']();
        $timer->ticks[1]['callback']();
    }

    public function testResolvesEveryStoreBeforeRegisteringTimers(): void
    {
        $config = $this->config([
            'first' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
            'second' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
        ]);
        $firstRepository = Double::for(CacheRepository::class)->strict();
        $firstRepository->expects('getStore')->returns(Double::for(SwooleStore::class)->strict());

        $failure = new RuntimeException('Store resolution failed.');
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('hasCustomCreator')->with('swoole')->returns(false);
        $cache->expects('store')->with('first')->returns($firstRepository);
        $cache->expects('store')->with('second')->throws($failure);

        $timer = new FakeCoordinatorTimer;

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected store resolution to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([], $timer->ticks);
    }

    public function testRollsBackEvictionTimerWhenIntervalTimerRegistrationFails(): void
    {
        $config = $this->config([
            'fast' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
        ]);
        $cache = $this->managerWithSwooleStores('fast');
        $failure = new RuntimeException('Timer registration failed.');
        $timer = new FakeCoordinatorTimer([41, $failure]);

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected timer registration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([41], $timer->cleared);
    }

    public function testRollsBackEveryEarlierTimerWhenLaterStoreRegistrationFails(): void
    {
        $config = $this->config([
            'first' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
            'second' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
        ]);
        $cache = $this->managerWithSwooleStores('first', 'second');
        $failure = new RuntimeException('Timer registration failed.');
        $timer = new FakeCoordinatorTimer([11, 12, 13, $failure]);

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected timer registration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([13, 12, 11], $timer->cleared);
    }

    public function testPreservesThrownRegistrationFailureWhileAttemptingEveryRollback(): void
    {
        $config = $this->config([
            'first' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
            'second' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
        ]);
        $cache = $this->managerWithSwooleStores('first', 'second');
        $failure = new RuntimeException('Timer registration failed.');
        $timer = new FakeCoordinatorTimer([11, 12, $failure], [12]);

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected timer registration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([12, 11], $timer->cleared);
    }

    /**
     * @param array<string, mixed> $intervalConfig
     */
    #[DataProvider('invalidIntervals')]
    public function testRejectsInvalidIntervalsBeforeTimerRegistration(
        array $intervalConfig,
        string $invalidKey,
    ): void {
        $config = $this->config([
            'invalid' => [
                'driver' => 'swoole',
                ...$intervalConfig,
            ],
        ]);
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('hasCustomCreator')->with('swoole')->returns(false);
        $cache->expects('store')->never();
        $timer = new FakeCoordinatorTimer;

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected invalid timer configuration to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                "cache.stores.invalid.{$invalidKey}",
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $timer->ticks);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidIntervals(): array
    {
        return [
            'missing eviction interval' => [[
                'interval_refresh_interval' => 1000,
            ], 'eviction_interval'],
            'wrong eviction interval type' => [[
                'eviction_interval' => '10000',
                'interval_refresh_interval' => 1000,
            ], 'eviction_interval'],
            'zero eviction interval' => [[
                'eviction_interval' => 0,
                'interval_refresh_interval' => 1000,
            ], 'eviction_interval'],
            'negative eviction interval' => [[
                'eviction_interval' => -1,
                'interval_refresh_interval' => 1000,
            ], 'eviction_interval'],
            'missing refresh interval' => [[
                'eviction_interval' => 10000,
            ], 'interval_refresh_interval'],
            'wrong refresh interval type' => [[
                'eviction_interval' => 10000,
                'interval_refresh_interval' => '1000',
            ], 'interval_refresh_interval'],
            'zero refresh interval' => [[
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 0,
            ], 'interval_refresh_interval'],
            'negative refresh interval' => [[
                'eviction_interval' => 10000,
                'interval_refresh_interval' => -1,
            ], 'interval_refresh_interval'],
        ];
    }

    public function testRejectsAnInvalidLaterStoreBeforeRegisteringEarlierTimers(): void
    {
        $config = $this->config([
            'first' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 1000,
            ],
            'second' => [
                'driver' => 'swoole',
                'eviction_interval' => 10000,
                'interval_refresh_interval' => 0,
            ],
        ]);
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('hasCustomCreator')->with('swoole')->returns(false);
        $cache->expects('store')->never();
        $timer = new FakeCoordinatorTimer;

        try {
            (new RegisterSwooleMaintenanceTimers($cache, $timer, $config))
                ->handle($this->workerEvent(workerId: 0));

            $this->fail('Expected invalid timer configuration to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                'cache.stores.second.interval_refresh_interval',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $timer->ticks);
    }

    /**
     * @param array<array-key, array<string, mixed>> $stores
     */
    private function config(array $stores): Repository
    {
        return new Repository([
            'cache' => [
                'stores' => $stores,
            ],
        ]);
    }

    /**
     * Create a manager that resolves the given Swoole cache stores.
     */
    private function managerWithSwooleStores(string ...$names): CacheManager
    {
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('hasCustomCreator')->with('swoole')->returns(false);

        foreach ($names as $name) {
            $repository = Double::for(CacheRepository::class)->strict();
            $repository->expects('getStore')->returns(Double::for(SwooleStore::class)->strict());
            $cache->expects('store')->with($name)->returns($repository);
        }

        return $cache;
    }

    private function workerEvent(int $workerId): AfterWorkerStart
    {
        return new AfterWorkerStart(Double::for(SwooleServer::class)->strict(), $workerId);
    }
}

class FakeCoordinatorTimer extends Timer
{
    /**
     * @var list<array{seconds: float, callback: callable, identifier: string}>
     */
    public array $ticks = [];

    /**
     * @var list<int>
     */
    public array $cleared = [];

    /**
     * @param list<int|Throwable> $results
     * @param list<int> $clearFailures
     */
    public function __construct(
        protected array $results = [],
        protected array $clearFailures = [],
    ) {
        parent::__construct();
    }

    public function tick(
        float $seconds,
        callable $callback,
        string $identifier = Constants::WORKER_EXIT,
    ): int {
        $this->ticks[] = compact('seconds', 'callback', 'identifier');

        if ($this->results !== []) {
            $result = array_shift($this->results);

            if ($result instanceof Throwable) {
                throw $result;
            }

            return $result;
        }

        return count($this->ticks);
    }

    public function clear(int $timerId): void
    {
        $this->cleared[] = $timerId;

        if (in_array($timerId, $this->clearFailures, true)) {
            throw new RuntimeException("Unable to clear timer [{$timerId}].");
        }
    }
}
