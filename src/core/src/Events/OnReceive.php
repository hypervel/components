<?php

declare(strict_types=1);

namespace Hypervel\Core\Events;

use SensitiveParameter;
use Swoole\Server;

class OnReceive
{
    /**
     * Create a new data received event instance.
     */
    public function __construct(
        public readonly Server $server,
        public readonly int $fd,
        public readonly int $reactorId,
        #[SensitiveParameter]
        public readonly string $data,
    ) {
    }
}
