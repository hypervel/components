<?php

declare(strict_types=1);

namespace Hypervel\Server;

use Hypervel\Support\Attributes\BootOnly;
use Swoole\Server as SwooleServer;

/**
 * Custom servers must dispatch the same lifecycle events as Server at the same
 * points, including BeforeMainServerStart, BeforeServerStart and BeforeServerFork.
 * Packages use these pre-fork events to run startup checks, attach processes,
 * create shared tables and release connections before workers fork.
 */
interface ServerInterface
{
    public const int SERVER_HTTP = 1;

    public const int SERVER_WEBSOCKET = 2;

    public const int SERVER_BASE = 3;

    /**
     * Initialize the server with the given configuration.
     *
     * Mutates the underlying Swoole server and registered callbacks; runtime
     * use races with active workers and request handling.
     */
    #[BootOnly]
    public function init(ServerConfig $config): ServerInterface;

    /**
     * Start the server.
     */
    public function start(): void;

    /**
     * Get the underlying Swoole server instance.
     */
    public function getServer(): SwooleServer;
}
