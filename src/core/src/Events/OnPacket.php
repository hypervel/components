<?php

declare(strict_types=1);

namespace Hypervel\Core\Events;

use Swoole\Server;

class OnPacket
{
    /**
     * Create a new UDP packet received event instance.
     *
     * @param array<string, mixed> $clientInfo
     */
    public function __construct(
        public readonly Server $server,
        public readonly string $data,
        public readonly array $clientInfo,
    ) {
    }
}
