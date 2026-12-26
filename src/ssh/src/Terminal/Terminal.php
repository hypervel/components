<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Terminal;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Throwable;

use function feof;
use function fread;
use function fwrite;
use function is_int;
use function is_resource;
use function is_string;
use function ssh2_shell_resize;
use function stream_get_meta_data;
use function strlen;
use function substr;

class Terminal
{
    /**
     * @var array<int, Closure>
     */
    protected array $onClose = [];

    protected ?int $exitStatus = null;

    /**
     * @var null|resource
     */
    protected mixed $stream;

    /**
     * @param resource $stream
     */
    public function __construct(
        mixed $stream,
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
     * Write input to the terminal.
     */
    public function write(string $input): int
    {
        $written = 0;
        $length = strlen($input);

        if ($length > 0) {
            // Writes wait while the server's channel window is full.
            ConnectionResolver::releaseIdleConnections();
        }

        while ($written < $length) {
            // @phpstan-ignore argument.type (a closed stream fails on the parameter type)
            $bytes = fwrite($this->stream, substr($input, $written));

            if ($bytes === false || $bytes === 0) {
                throw new SshException('Unable to write to the SSH terminal.');
            }

            $written += $bytes;
        }

        return $written;
    }

    /**
     * Read output from the terminal.
     *
     * @param positive-int $length
     */
    public function read(int $length = 8192): string
    {
        ConnectionResolver::releaseIdleConnections();
        // @phpstan-ignore argument.type (a closed stream fails on the parameter type)
        $chunk = fread($this->stream, $length);

        if ($chunk === false) {
            if (($this->metadata()['timed_out'] ?? false) === true) {
                throw new TimeoutException('The SSH terminal read timed out without output.');
            }

            throw new SshException('Unable to read from the SSH terminal.');
        }

        if ($chunk === '') {
            $this->captureExitStatus($this->metadata());
        }

        return $chunk;
    }

    /**
     * Determine if the terminal channel has reached EOF.
     */
    public function eof(): bool
    {
        return ! is_resource($this->stream) || feof($this->stream);
    }

    /**
     * Get the terminal channel exit status, if the SSH server exposed one.
     */
    public function exitStatus(): ?int
    {
        $this->captureExitStatus($this->metadata());

        return $this->exitStatus;
    }

    /**
     * Resize the terminal.
     */
    public function resize(int $width, int $height): void
    {
        if (ssh2_shell_resize($this->stream, $width, $height) !== true) {
            throw new SshException('Unable to resize the SSH terminal.');
        }
    }

    /**
     * Close the terminal stream.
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
                /** @var array<string, mixed> $metadata */
                $metadata = stream_get_meta_data($stream);
                $this->captureExitStatus($metadata);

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
     * Prevent live terminals from being serialized.
     */
    public function __serialize(): array
    {
        throw new SshException('Live SSH terminals cannot be serialized.');
    }

    /**
     * Get stream metadata.
     *
     * @return array<string, mixed>
     */
    protected function metadata(): array
    {
        if (! is_resource($this->stream)) {
            return [];
        }

        return stream_get_meta_data($this->stream);
    }

    /**
     * Capture the exit status from stream metadata.
     *
     * @param array<string, mixed> $metadata
     */
    protected function captureExitStatus(array $metadata): void
    {
        if (! ($metadata['eof'] ?? false)) {
            return;
        }

        if (is_string($metadata['exit_signal'] ?? null) && $metadata['exit_signal'] !== '') {
            $this->exitStatus = null;

            return;
        }

        if (isset($metadata['exit_status']) && is_int($metadata['exit_status'])) {
            $this->exitStatus = $metadata['exit_status'];
        }
    }
}
