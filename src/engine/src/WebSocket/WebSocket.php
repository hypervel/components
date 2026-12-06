<?php

declare(strict_types=1);

namespace Hypervel\Engine\WebSocket;

use Hypervel\Contracts\Engine\WebSocket\WebSocketInterface;
use Hypervel\Engine\Exceptions\RuntimeException;
use Psr\Log\LoggerInterface;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame as SwFrame;

use function sprintf;
use function swoole_last_error;
use function swoole_strerror;

class WebSocket implements WebSocketInterface
{
    protected ?Response $connection;

    /**
     * @var array<string, callable>
     */
    protected array $events = [];

    /**
     * Create a new WebSocket instance.
     *
     * @phpstan-ignore constructor.unusedParameter (request kept for API consistency)
     */
    public function __construct(Response $connection, Request $request, protected ?LoggerInterface $logger = null)
    {
        $this->connection = $connection;

        if ($this->connection->upgrade() === false) {
            throw new RuntimeException('Unable to upgrade the connection to WebSocket');
        }
    }

    /**
     * Register an event handler.
     */
    public function on(string $event, callable $callback): void
    {
        $this->events[$event] = $callback;
    }

    /**
     * Start the WebSocket message loop.
     */
    public function start(): void
    {
        try {
            while (true) {
                /** @var false|string|SwFrame $frame */
                $frame = $this->connection->recv(-1);
                if ($frame === false) {
                    $this->logger?->warning(
                        sprintf(
                            '%s:(%s) %s',
                            'Websocket recv failed:',
                            swoole_last_error(),
                            swoole_strerror(swoole_last_error(), 9)
                        )
                    );
                }

                if ($frame === false || $frame instanceof CloseFrame || $frame === '') {
                    if ($callback = $this->events[static::ON_CLOSE] ?? null) {
                        $callback($this->connection, $this->connection->fd);
                    }
                    break;
                }

                switch ($frame->opcode) {
                    case Opcode::PING:
                        $this->connection->push('', Opcode::PONG);
                        break;
                    case Opcode::PONG:
                        break;
                    default:
                        if ($callback = $this->events[static::ON_MESSAGE] ?? null) {
                            $callback($this->connection, $frame);
                        }
                }
            }
        } finally {
            $this->connection = null;
            $this->events = [];
        }
    }
}
