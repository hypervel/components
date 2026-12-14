<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Contracts;

use Hypervel\Ssh\Doctor;
use Hypervel\Ssh\FanOut\PendingPool;
use Hypervel\Ssh\PendingConnection;
use UnitEnum;

interface Factory
{
    /**
     * Get an SSH driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): Driver;

    /**
     * Create a pending SSH connection.
     */
    public function to(SshTarget|string $target): PendingConnection;

    /**
     * Create a pending multi-host SSH pool.
     *
     * @param iterable<array-key, SshTarget|string> $targets
     */
    public function pool(iterable $targets): PendingPool;

    /**
     * Cancel every in-flight operation in a group owned by this worker.
     */
    public function cancelLocalGroup(string $group): void;

    /**
     * Get SSH runtime diagnostics.
     */
    public function doctor(): Doctor;
}
