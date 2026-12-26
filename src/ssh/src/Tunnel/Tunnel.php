<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Tunnel;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Exceptions\SshException;
use Throwable;

use function fread;
use function fwrite;
use function is_resource;
use function strlen;
use function substr;

class Tunnel
{
    /**
     * @var array<int, Closure>
     */
    protected array $onClose = [];

    /**
     * @var null|resource
     */
    protected mixed $stream;

    /**
     * @param resource $stream
     */
    public function __construct(
        mixed $stream,
        public readonly string $host,
        public readonly int $port,
        ?Closure $onClose = null,
    ) {
        $this->stream = $stream;

        if ($onClose !== null) {
            $this->onClose[] = $onClose;
        }
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Register a close callback.
     */
    public function onClose(Closure $callback): static
    {
        $this->onClose[] = $callback;

        return $this;
    }

    /**
     * Write bytes to the tunnel.
     */
    public function write(string $bytes): int
    {
        $written = 0;
        $length = strlen($bytes);

        if ($length > 0) {
            // Writes wait while the server's channel window is full.
            ConnectionResolver::releaseIdleConnections();
        }

        while ($written < $length) {
            // @phpstan-ignore argument.type (a closed stream fails on the parameter type)
            $chunkBytes = fwrite($this->stream, substr($bytes, $written));

            if ($chunkBytes === false || $chunkBytes === 0) {
                throw new SshException("Unable to write to SSH tunnel [{$this->host}:{$this->port}].");
            }

            $written += $chunkBytes;
        }

        return $written;
    }

    /**
     * Read bytes from the tunnel.
     *
     * @param positive-int $length
     */
    public function read(int $length = 8192): string
    {
        ConnectionResolver::releaseIdleConnections();
        // @phpstan-ignore argument.type (a closed stream fails on the parameter type)
        $bytes = fread($this->stream, $length);

        if ($bytes === false) {
            throw new SshException("Unable to read from SSH tunnel [{$this->host}:{$this->port}].");
        }

        return $bytes;
    }

    /**
     * Close the tunnel stream.
     */
    public function close(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        $callbacks = $this->onClose;
        $this->onClose = [];
        $firstException = null;

        if (is_resource($stream)) {
            try {
                try {
                    // Closing waits for the server to acknowledge the channel close.
                    ConnectionResolver::releaseIdleConnections();
                } finally {
                    fclose($stream);
                }
            } catch (Throwable $exception) {
                $firstException = $exception;
            }
        }

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $exception) {
                $firstException = Coroutine::preferCancellation($firstException, $exception);
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Get the tunnel stream.
     *
     * @return resource
     */
    public function stream(): mixed
    {
        // @phpstan-ignore return.type (callers read the stream of an open tunnel)
        return $this->stream;
    }

    /**
     * Prevent live tunnels from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH tunnels cannot be serialized.');
    }
}
