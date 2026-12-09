<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer;

class SenderPipeMessage
{
    /**
     * @param array<array-key, mixed> $arguments
     */
    public function __construct(public string $name, public array $arguments)
    {
    }
}
