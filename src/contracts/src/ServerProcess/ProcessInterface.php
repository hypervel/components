<?php

declare(strict_types=1);

namespace Hypervel\Contracts\ServerProcess;

use Hypervel\Support\Attributes\BootOnly;
use Swoole\Server;

interface ProcessInterface
{
    /**
     * Create process objects and bind them to the server.
     *
     * Swoole only accepts processes added before the server starts, and
     * coroutine-enabled processes persist in the process-wide collector.
     */
    #[BootOnly]
    public function bind(Server $server): void;

    /**
     * Determine if the process should start.
     */
    public function isEnabled(Server $server): bool;

    /**
     * The logic of the process.
     */
    public function handle(): void;
}
