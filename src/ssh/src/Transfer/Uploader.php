<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Closure;
use ErrorException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
use Throwable;

use function bin2hex;
use function feof;
use function fread;
use function fwrite;
use function is_resource;
use function random_bytes;
use function strlen;
use function substr;

class Uploader
{
    /**
     * @param null|Closure(string, string): int $replaceExisting
     */
    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
        protected ?Closure $replaceExisting = null,
    ) {
    }

    /**
     * Upload a local file to a remote path.
     */
    public function upload(
        string $localPath,
        string $remotePath,
        bool $atomic = true,
        ?int $mode = null,
    ): int {
        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $localStream = fopen($localPath, 'rb');
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to open local file [{$localPath}] for reading.", previous: $exception);
        }

        if (! is_resource($localStream)) {
            throw new SftpException("Unable to open local file [{$localPath}] for reading.");
        }

        $targetPath = null;
        $bytes = 0;

        try {
            if ($atomic && $mode === null) {
                $mode = $this->destinationPermissions($remotePath);
            }

            $targetPath = $atomic ? $this->temporaryPath($remotePath) : $remotePath;
            $remoteStream = $this->sftp->writeStream($targetPath);

            try {
                if ($mode !== null) {
                    // @TODO: Revisit this chmod when our minimum Swoole version exposes libssh2's SFTP file creation mode.
                    $this->sftp->chmod($targetPath, $mode & 0777);
                }

                while (! feof($localStream)) {
                    // @phpstan-ignore argument.type (fread rejects a length below one)
                    $chunk = fread($localStream, $this->bufferSize);

                    if ($chunk === false) {
                        throw new SftpException("Unable to read local file [{$localPath}].");
                    }

                    if ($chunk === '') {
                        continue;
                    }

                    $bytes += $this->writeChunk($remoteStream, $chunk, $remotePath);
                }
            } finally {
                fclose($remoteStream);
            }

            if ($mode !== null && ($mode & 07000) !== 0) {
                $this->sftp->chmod($targetPath, $mode);
            }

            if ($atomic) {
                $this->publish($targetPath, $remotePath);
            }
        } catch (Throwable $exception) {
            if ($atomic && $targetPath !== null) {
                try {
                    $this->sftp->delete($targetPath);
                } catch (Throwable $cleanupException) {
                    $exception = Coroutine::preferCancellation($exception, $cleanupException);
                }
            }

            throw $exception;
        } finally {
            fclose($localStream);
        }

        return $bytes;
    }

    /**
     * Get the ordinary permissions reported for an existing regular file.
     */
    protected function destinationPermissions(string $remotePath): ?int
    {
        $attributes = $this->sftp->entryAttributes($remotePath);
        if ($attributes === null) {
            return null;
        }

        $mode = $attributes->mode();
        if ($mode === null || ($mode & 0170000) === 0) {
            throw new SftpException("Unable to determine the permissions of remote path [{$remotePath}].");
        }

        return $attributes->isFile() ? $mode & 0777 : null;
    }

    /**
     * Publish the completed upload, preserving the existing destination on failure.
     */
    protected function publish(string $temporaryPath, string $remotePath): void
    {
        try {
            $this->sftp->rename($temporaryPath, $remotePath);
        } catch (SftpException $exception) {
            // OpenSSH's SFTP v3 rename refuses to replace an existing file.
            if ($this->replaceExisting === null || Coroutine::causedByCancellation($exception) || ! $this->sftp->entryAttributes($remotePath)?->isFile()) {
                throw $exception;
            }

            $exitCode = ($this->replaceExisting)($temporaryPath, $remotePath);
            if ($exitCode !== 0) {
                throw new SftpException("Unable to replace remote file [{$remotePath}]: mv exited with code {$exitCode}.", previous: $exception);
            }
        }
    }

    /**
     * Write a full chunk to the remote stream.
     *
     * @param resource $remoteStream
     */
    protected function writeChunk(mixed $remoteStream, string $chunk, string $remotePath): int
    {
        $written = 0;
        $length = strlen($chunk);

        while ($written < $length) {
            $bytes = fwrite($remoteStream, substr($chunk, $written));

            if ($bytes === false || $bytes === 0) {
                throw new SftpException("Unable to write remote file [{$remotePath}].");
            }

            $written += $bytes;
        }

        return $length;
    }

    /**
     * Get the temporary upload path for an atomic upload.
     */
    protected function temporaryPath(string $remotePath): string
    {
        return $remotePath . '.' . bin2hex(random_bytes(8)) . '.part';
    }
}
