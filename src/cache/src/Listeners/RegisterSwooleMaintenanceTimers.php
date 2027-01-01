<?php

declare(strict_types=1);

namespace Hypervel\Cache\Listeners;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\SwooleStore;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coordinator\Timer;
use Hypervel\Core\Events\AfterWorkerStart;
use InvalidArgumentException;
use Throwable;

use function count;
use function is_int;

final readonly class RegisterSwooleMaintenanceTimers extends BaseListener
{
    public function __construct(
        CacheManager $cache,
        private Timer $timer,
        Repository $config,
    ) {
        parent::__construct($cache, $config);
    }

    /**
     * Register maintenance timers for all configured Swoole cache stores.
     */
    public function handle(AfterWorkerStart $event): void
    {
        if ($event->workerId !== 0) {
            return;
        }

        $storeIntervals = [];

        foreach ($this->swooleStores() as $name => $settings) {
            $storeIntervals[$name] = [
                'eviction' => $this->intervalInSeconds("cache.stores.{$name}.eviction_interval", $settings['eviction_interval'] ?? null),
                'refresh' => $this->intervalInSeconds("cache.stores.{$name}.interval_refresh_interval", $settings['interval_refresh_interval'] ?? null),
            ];
        }

        $stores = [];

        foreach ($storeIntervals as $name => $intervals) {
            $stores[$name] = $this->store((string) $name);
        }

        $timerIds = [];

        try {
            foreach ($storeIntervals as $name => $intervals) {
                $store = $stores[$name];

                $timerIds[] = $this->timer->tick(
                    $intervals['eviction'],
                    fn () => $store->evictRecords(),
                );

                $timerIds[] = $this->timer->tick(
                    $intervals['refresh'],
                    fn () => $store->refreshIntervalCaches(),
                );
            }
        } catch (Throwable $throwable) {
            for ($index = count($timerIds) - 1; $index >= 0; --$index) {
                try {
                    $this->timer->clear($timerIds[$index]);
                } catch (Throwable) {
                    // Preserve the timer registration failure.
                }
            }

            throw $throwable;
        }
    }

    /**
     * Get a Swoole cache store.
     */
    private function store(string $name): SwooleStore
    {
        /** @var SwooleStore */
        return $this->cache->store($name)->getStore();
    }

    /**
     * Get a configured maintenance interval in seconds.
     */
    private function intervalInSeconds(string $key, mixed $milliseconds): float
    {
        if (! is_int($milliseconds) || $milliseconds <= 0) {
            throw new InvalidArgumentException(
                "Configuration value for key [{$key}] must be a positive integer in milliseconds."
            );
        }

        return $milliseconds / 1000;
    }
}
