<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Socket;

interface SocketOptionInterface
{
    /**
     * Get the socket host.
     */
    public function getHost(): string;

    /**
     * Get the socket port.
     */
    public function getPort(): int;

    /**
     * Connect timeout, seconds.
     */
    public function getTimeout(): ?float;

    /**
     * Get the Swoole protocol configuration.
     *
     * @return array<string, mixed>
     */
    public function getProtocol(): array;
}
