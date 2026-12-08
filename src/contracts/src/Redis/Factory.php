<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Redis;

use Hypervel\Redis\RedisProxy;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use UnitEnum;

interface Factory
{
    /**
     * Get a Redis connection by name.
     */
    public function connection(UnitEnum|string|null $name = null): RedisProxy;

    /**
     * Disconnect the given connection and remove it from local cache.
     *
     * Flushes the shared connection pool; concurrent coroutines may complete
     * against the destroyed pool or lose their cached proxy reference.
     */
    #[BootOrTestsOnly]
    public function purge(UnitEnum|string|null $name = null): void;

    /**
     * Enable Redis command events.
     *
     * Changes worker-wide event configuration and replaces existing pools
     * snapshotted with the previous setting.
     */
    #[BootOnly]
    public function enableEvents(): void;

    /**
     * Disable Redis command events.
     *
     * Changes worker-wide event configuration and replaces existing pools
     * snapshotted with the previous setting.
     */
    #[BootOnly]
    public function disableEvents(): void;
}
