<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Queue;

use DateInterval;
use DateTimeInterface;
use Hypervel\Support\Attributes\BootOnly;
use UnitEnum;

interface Factory
{
    /**
     * Resolve a queue connection instance.
     */
    public function connection(UnitEnum|string|null $name = null): Queue;

    /**
     * Register the default queue route for a given class.
     *
     * The route persists on the singleton QueueRoutes registry for the worker
     * lifetime and affects every subsequent dispatch of that class.
     *
     * @param array<class-string, array{null|string|UnitEnum, null|string|UnitEnum}|string|UnitEnum>|class-string $class
     */
    #[BootOnly]
    public function route(array|string $class, UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): void;

    /**
     * Forward the given queue to another queue and/or connection.
     *
     * Forwards persist on the singleton QueueRoutes registry for the worker
     * lifetime and affect every subsequent dispatch and queue operation.
     *
     * @param array<array-key, null|string|UnitEnum>|string|UnitEnum $queue
     */
    #[BootOnly]
    public function forward(array|string|UnitEnum $queue, UnitEnum|string|null $to = null, UnitEnum|string|null $connection = null): void;

    /**
     * Pause a queue by its name and connection.
     */
    public function pause(UnitEnum|string $queue, UnitEnum|string|null $connection = null): void;

    /**
     * Pause a queue by its name and connection for a given amount of time.
     */
    public function pauseFor(UnitEnum|string $queue, DateInterval|DateTimeInterface|int $ttl, UnitEnum|string|null $connection = null): void;

    /**
     * Pause job processing for all queues on all connections.
     */
    public function pauseAll(): void;

    /**
     * Resume a paused queue by its name and connection.
     */
    public function resume(UnitEnum|string $queue, UnitEnum|string|null $connection = null): void;

    /**
     * Resume job processing for all queues on all connections.
     */
    public function resumeAll(): void;

    /**
     * Determine if a queue is paused.
     */
    public function isPaused(UnitEnum|string $queue, UnitEnum|string|null $connection = null): bool;

    /**
     * Determine which of the given queues are currently paused.
     *
     * @param array<array-key, string> $queues
     * @return list<string>
     */
    public function getPausedQueues(array $queues, UnitEnum|string|null $connection = null): array;

    /**
     * Disconnect a queue connection and close its shared resource pool.
     */
    public function purge(UnitEnum|string|null $name = null): void;
}
