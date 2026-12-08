<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Redis;

use Closure;
use Hypervel\Redis\Events\CommandExecuted;
use Hypervel\Redis\Events\CommandFailed;
use Hypervel\Support\Attributes\BootOnly;

interface Connection
{
    /**
     * Register a Redis command listener with the connection.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent Redis command event.
     *
     * @param Closure(CommandExecuted): mixed $callback
     */
    #[BootOnly]
    public function listen(Closure $callback): void;

    /**
     * Register a Redis command failure listener with the connection.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent Redis failure event.
     *
     * @param Closure(CommandFailed): mixed $callback
     */
    #[BootOnly]
    public function listenForFailures(Closure $callback): void;

    /**
     * Subscribe to a set of given channels for messages.
     *
     * @param array<int, string>|string $channels
     * @param Closure(string, string): mixed $callback
     */
    public function subscribe(array|string $channels, Closure $callback): void;

    /**
     * Subscribe to a set of given channels with wildcards.
     *
     * @param array<int, string>|string $channels
     * @param Closure(string, string): mixed $callback
     */
    public function psubscribe(array|string $channels, Closure $callback): void;

    /**
     * Run a command against the Redis database.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function command(string $method, array $parameters = []): mixed;
}
