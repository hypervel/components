<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use Closure;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Support\Sleep;

use function feof;
use function fread;
use function fwrite;
use function is_resource;
use function min;
use function stream_set_blocking;
use function stream_socket_shutdown;
use function strlen;
use function substr;

class StreamBridge
{
    protected const READ_CHUNK_BYTES = 8192;

    protected const WRITE_CHUNK_BYTES = 8192;

    protected const PENDING_BUFFER_LIMIT_BYTES = 262144;

    protected const MIN_BACKOFF_US = 200;

    protected const MAX_BACKOFF_US = 20000;

    /**
     * Bridge bytes between a local socket and an SSH2 channel stream.
     *
     * @param resource $local
     * @param resource $remote
     * @param class-string<SshException> $exceptionClass
     */
    public static function bridge(
        mixed $local,
        mixed $remote,
        string $readFailureMessage,
        string $writeFailureMessage,
        string $remoteEofFailureMessage,
        Closure $sendRemoteEof,
        string $exceptionClass = SshException::class,
        ?Closure $shouldContinue = null,
    ): void {
        stream_set_blocking($local, false);
        stream_set_blocking($remote, false);

        try {
            static::bridgeNonBlocking(
                $local,
                $remote,
                $readFailureMessage,
                $writeFailureMessage,
                $remoteEofFailureMessage,
                $sendRemoteEof,
                $exceptionClass,
                $shouldContinue,
            );
        } finally {
            if (is_resource($local)) {
                stream_set_blocking($local, true);
            }

            if (is_resource($remote)) {
                stream_set_blocking($remote, true);
            }
        }
    }

    /**
     * Bridge nonblocking streams with per-direction backpressure.
     *
     * @param resource $local
     * @param resource $remote
     * @param class-string<SshException> $exceptionClass
     */
    protected static function bridgeNonBlocking(
        mixed $local,
        mixed $remote,
        string $readFailureMessage,
        string $writeFailureMessage,
        string $remoteEofFailureMessage,
        Closure $sendRemoteEof,
        string $exceptionClass,
        ?Closure $shouldContinue,
    ): void {
        $pendingLocalToRemote = '';
        $pendingRemoteToLocal = '';
        $localReadable = true;
        $remoteReadable = true;
        $localWritable = true;
        $remoteWritable = true;
        $backoffUs = self::MIN_BACKOFF_US;

        // A false continuation condition is forced teardown; caller cleanup
        // closes both streams instead of starting a graceful half-close.
        while (is_resource($local) && is_resource($remote) && ($shouldContinue === null || $shouldContinue())) {
            $progressed = false;

            static::flushPending($remote, $pendingLocalToRemote, false, $writeFailureMessage, $exceptionClass, $progressed);
            static::flushPending($local, $pendingRemoteToLocal, true, $writeFailureMessage, $exceptionClass, $progressed);

            if ($localReadable) {
                static::readIntoPending($local, $pendingLocalToRemote, $localReadable, $readFailureMessage, $exceptionClass, $progressed);
            }

            if ($remoteReadable) {
                static::readIntoPending($remote, $pendingRemoteToLocal, $remoteReadable, $readFailureMessage, $exceptionClass, $progressed);
            }

            if (! $localReadable && $pendingLocalToRemote === '' && $remoteWritable) {
                if (! $sendRemoteEof()) {
                    throw new $exceptionClass($remoteEofFailureMessage);
                }

                $remoteWritable = false;
                $progressed = true;
            }

            if (! $remoteReadable && $pendingRemoteToLocal === '' && $localWritable) {
                // Full caller-owned cleanup follows, and Swoole's hooked
                // transport can return false even after delivering this FIN.
                stream_socket_shutdown($local, STREAM_SHUT_WR);

                $localWritable = false;
                $progressed = true;
            }

            if (! $localReadable && ! $remoteReadable && $pendingLocalToRemote === '' && $pendingRemoteToLocal === '') {
                return;
            }

            if ($progressed) {
                $backoffUs = self::MIN_BACKOFF_US;

                continue;
            }

            Sleep::usleep($backoffUs);
            $backoffUs = min($backoffUs * 2, self::MAX_BACKOFF_US);
        }
    }

    /**
     * Flush as much pending data as the target stream will currently accept.
     *
     * @param resource $target
     * @param class-string<SshException> $exceptionClass
     */
    protected static function flushPending(
        mixed $target,
        string &$pending,
        bool $localSocket,
        string $writeFailureMessage,
        string $exceptionClass,
        bool &$progressed,
    ): void {
        if ($pending === '') {
            return;
        }

        // Keep each attempt bounded so both directions make progress during
        // the same bridge loop under sustained traffic.
        $chunk = strlen($pending) > self::WRITE_CHUNK_BYTES
            ? substr($pending, 0, self::WRITE_CHUNK_BYTES)
            : $pending;

        if ($localSocket) {
            // Swoole restores error reporting on coroutine switches, so this
            // suppresses only the local peer-close warning. The gated runtime
            // reports hard failures as false and backpressure as zero.
            $written = @fwrite($target, $chunk);
        } else {
            $written = fwrite($target, $chunk);
        }

        if ($written === false) {
            throw new $exceptionClass($writeFailureMessage);
        }

        if ($written === 0) {
            return;
        }

        $pending = substr($pending, $written);
        $progressed = true;
    }

    /**
     * Read a chunk into a pending buffer when backpressure allows it.
     *
     * @param resource $source
     * @param class-string<SshException> $exceptionClass
     */
    protected static function readIntoPending(
        mixed $source,
        string &$pending,
        bool &$readable,
        string $readFailureMessage,
        string $exceptionClass,
        bool &$progressed,
    ): void {
        if (strlen($pending) >= self::PENDING_BUFFER_LIMIT_BYTES) {
            return;
        }

        $chunk = fread($source, self::READ_CHUNK_BYTES);

        if ($chunk === false) {
            throw new $exceptionClass($readFailureMessage);
        }

        if ($chunk === '') {
            if (feof($source)) {
                $readable = false;
            }

            return;
        }

        $pending .= $chunk;
        $progressed = true;
    }
}
