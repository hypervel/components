<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Servers\Hypervel;

use Hypervel\Reverb\Contracts\WebSocketConnection;
use Hypervel\WebSocketServer\Exceptions\WebSocketMessageException;
use Swoole\WebSocket\Server;

class Connection implements WebSocketConnection
{
    /**
     * Create a new connection instance.
     */
    public function __construct(
        protected Server $server,
        protected int $fd,
    ) {
    }

    /**
     * Get the raw socket connection identifier.
     */
    public function id(): int
    {
        return $this->fd;
    }

    /**
     * Send a message to the connection.
     */
    public function send(mixed $message): void
    {
        $this->push((string) $message);
    }

    /**
     * Send a control frame to the connection.
     */
    public function control(int $opcode): void
    {
        $this->push('', $opcode);
    }

    /**
     * Send on the owning worker. A missing socket here has already closed.
     */
    private function push(string $message, int $opcode = WEBSOCKET_OPCODE_TEXT): void
    {
        if (! $this->server->isEstablished($this->fd) || ! $this->server->push($this->fd, $message, $opcode)) {
            throw new WebSocketMessageException("Unable to send to WebSocket connection [{$this->fd}].");
        }
    }

    /**
     * Close the connection.
     */
    public function close(mixed $message = null, ?int $code = null, ?string $reason = null): void
    {
        try {
            if ($message !== null) {
                $this->send($message);
            }
        } finally {
            $closed = true;

            if ($this->server->isEstablished($this->fd)) {
                $closed = $code === null
                    ? $this->server->disconnect($this->fd)
                    : $this->server->disconnect($this->fd, $code, $reason ?? '');
            }
        }

        if (! $closed) {
            throw new WebSocketMessageException("Unable to disconnect WebSocket connection [{$this->fd}].");
        }
    }
}
