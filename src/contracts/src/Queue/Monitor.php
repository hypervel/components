<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Queue;

use Carbon\CarbonInterval;
use DateTimeInterface;
use Hypervel\Support\Attributes\BootOnly;

interface Monitor
{
    /**
     * Register a callback to be executed before a job is processed.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function before(array|object|string $callback): void;

    /**
     * Register a callback to be executed after a job is processed.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function after(array|object|string $callback): void;

    /**
     * Register a callback to be executed when an exception occurs while processing a job.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function exceptionOccurred(array|object|string $callback): void;

    /**
     * Register a callback to be executed on every iteration through the queue loop.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function looping(array|object|string $callback): void;

    /**
     * Register a callback to be executed when a job fails after the maximum number of retries.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function failing(array|object|string $callback): void;

    /**
     * Register a callback to be executed when a daemon queue is starting.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function starting(array|object|string $callback): void;

    /**
     * Register a callback to be executed when a daemon queue is stopping.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param array{class-string|object, string}|object|string $callback
     */
    #[BootOnly]
    public function stopping(array|object|string $callback): void;

    /**
     * Register a callback to be invoked when a job runs for longer than a given amount of time.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching queue event.
     *
     * @param CarbonInterval|DateTimeInterface|float|int $threshold Milliseconds, or a date/interval
     * @param callable(Job, float): mixed $handler Receives the job and its duration in milliseconds
     */
    #[BootOnly]
    public function whenJobRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void;
}
