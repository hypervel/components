<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Tunnel;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Support\EndpointParser;
use Hypervel\Ssh\Support\StreamBridge;
use Throwable;

use function array_keys;
use function is_resource;
use function is_string;
use function ssh2_send_eof;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function swoole_last_error;

class LocalForward
{
    /**
     * @var null|resource
     */
    protected mixed $server = null;

    protected bool $running = false;

    /**
     * @var array<int, true>
     */
    protected array $clientHandlerCoroutines = [];

    public function __construct(
        protected PendingConnection $connection,
        public readonly string $listenHost,
        public readonly int $listenPort,
        public readonly string $remoteHost,
        public readonly int $remotePort,
    ) {
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Start the local forward listener.
     */
    public function start(): static
    {
        if ($this->running) {
            return $this;
        }

        $server = stream_socket_server("tcp://{$this->listenAddress()}", $errorCode, $errorMessage);

        if (! is_resource($server)) {
            throw new SshException("Unable to start SSH local forward [{$this->listenAddress()}]: {$errorMessage} ({$errorCode}).");
        }

        $this->server = $server;
        $this->running = true;

        try {
            Coroutine::createOwned(fn () => $this->acceptLoop($server), function (Closure $run) use ($server): void {
                try {
                    $run();
                } catch (Throwable $exception) {
                    if ($this->server === $server) {
                        $this->running = false;
                        $this->server = null;
                        fclose($server);
                    }

                    throw $exception;
                }
            });
        } catch (Throwable $exception) {
            $this->stop();

            throw $exception;
        }

        return $this;
    }

    /**
     * Stop the local forward listener.
     */
    public function stop(): void
    {
        $this->running = false;

        if (is_resource($this->server)) {
            fclose($this->server);
        }

        $this->server = null;
        $coroutineIds = array_keys($this->clientHandlerCoroutines);

        $failure = null;

        if ($coroutineIds !== []) {
            try {
                // Running bridges finish their current copy before stopping.
                ConnectionResolver::releaseIdleConnections();
            } catch (Throwable $exception) {
                $failure = $exception;
            }

            try {
                if (! Coroutine::joinUninterruptibly($coroutineIds)) {
                    throw new SshException('Could not join the SSH local forward client handlers: Swoole error ' . swoole_last_error() . '.');
                }
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Get the bound local address.
     */
    public function address(): string
    {
        if (! is_resource($this->server)) {
            return $this->listenAddress();
        }

        $name = stream_socket_get_name($this->server, false);

        return is_string($name) ? $name : $this->listenAddress();
    }

    /**
     * Format the requested listener address.
     */
    protected function listenAddress(): string
    {
        return EndpointParser::format($this->listenHost, $this->listenPort, allowEphemeralPort: true);
    }

    /**
     * Accept clients only on this listener, even if the forward restarts during a retry.
     *
     * @param resource $server
     */
    protected function acceptLoop(mixed $server): void
    {
        while (is_resource($server)) {
            // Swoole restores error reporting on coroutine switches, so this
            // suppresses only warnings from this accept call.
            $client = @stream_socket_accept($server, -1);

            if (! is_resource($client)) {
                if (! $this->running) {
                    return;
                }

                // A full descriptor table makes accept fail immediately and can prevent autoloading Sleep.
                Coroutine::sleep(0.1);
                continue;
            }

            try {
                Coroutine::createOwned(function () use ($client): void {
                    if ($this->running) {
                        $this->handleClient($client);
                    }
                }, function (Closure $run) use ($client): void {
                    $coroutineId = Coroutine::id();
                    $this->clientHandlerCoroutines[$coroutineId] = true;
                    Coroutine::defer(function () use ($coroutineId, $client): void {
                        unset($this->clientHandlerCoroutines[$coroutineId]);
                        if (is_resource($client)) {
                            fclose($client);
                        }
                    });

                    $run();
                });
            } catch (Throwable) {
                fclose($client);
            }
        }
    }

    /**
     * Bridge one local client to one remote tunnel.
     *
     * @param resource $client
     */
    protected function handleClient(mixed $client): void
    {
        $session = null;
        $tunnel = null;
        $firstException = null;

        try {
            $session = $this->connection->connect();
            $tunnel = $session->tunnel($this->remoteHost, $this->remotePort);

            // Tunnel listeners may have queried; the bridge lasts as long as the client stays connected.
            ConnectionResolver::releaseIdleConnections();
            $this->bridge($client, $tunnel->stream());
        } catch (Throwable $exception) {
            $firstException = $exception;
        }

        if ($tunnel !== null) {
            try {
                $tunnel->close();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($session !== null) {
            try {
                $session->disconnect();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if (is_resource($client)) {
            try {
                fclose($client);
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Bridge bytes between two streams.
     *
     * @param resource $left
     * @param resource $right
     */
    protected function bridge(mixed $left, mixed $right): void
    {
        StreamBridge::bridge(
            local: $left,
            remote: $right,
            readFailureMessage: 'Unable to read from SSH local forward stream.',
            writeFailureMessage: 'Unable to write to SSH local forward stream.',
            remoteEofFailureMessage: 'Unable to signal EOF on the SSH local forward stream.',
            // ext-ssh2 warns before returning false; Swoole confines suppression to this coroutine.
            sendRemoteEof: fn (): bool => @ssh2_send_eof($right),
            shouldContinue: fn (): bool => $this->running,
        );
    }

    /**
     * Prevent live local forwards from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH local forwards cannot be serialized.');
    }
}
