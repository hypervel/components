<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;

use function basename;
use function clearstatcache;
use function dirname;
use function feof;
use function fflush;
use function file_exists;
use function fread;
use function fwrite;
use function is_resource;
use function is_string;
use function realpath;
use function strlen;
use function substr;
use function umask;

class Downloader
{
    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
    ) {
    }

    /**
     * Download a remote file to a local path.
     */
    public function download(string $remotePath, string $localPath): int
    {
        $remoteStream = $this->sftp->readStream($remotePath);
        $temporaryPath = null;
        $bytes = 0;
        $completed = false;

        try {
            try {
                clearstatcache(true, $localPath);

                $localPath = realpath($localPath) ?: $localPath;
                $directory = realpath(dirname($localPath));

                if ($directory === false) {
                    throw new SftpException("Unable to resolve the local directory for [{$localPath}].");
                }

                // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
                try {
                    $temporaryPath = tempnam($directory, '.' . basename($localPath) . '.');
                } catch (ErrorException $exception) {
                    throw new SftpException("Unable to create a local temporary file for [{$localPath}].", previous: $exception);
                }

                if ($temporaryPath === false || realpath(dirname($temporaryPath)) !== $directory) {
                    if (is_string($temporaryPath)) {
                        @unlink($temporaryPath);
                    }

                    throw new SftpException("Unable to create a local temporary file for [{$localPath}].");
                }

                try {
                    $localStream = fopen($temporaryPath, 'wb');
                } catch (ErrorException $exception) {
                    throw new SftpException("Unable to open local file [{$localPath}] for writing.", previous: $exception);
                }

                if (! is_resource($localStream)) {
                    throw new SftpException("Unable to open local file [{$localPath}] for writing.");
                }

                try {
                    while (! feof($remoteStream)) {
                        // @phpstan-ignore argument.type (fread rejects a length below one)
                        $chunk = fread($remoteStream, $this->bufferSize);

                        if ($chunk === false) {
                            throw new SftpException("Unable to read remote file [{$remotePath}].");
                        }

                        if ($chunk === '') {
                            continue;
                        }

                        $bytes += $this->writeChunk($localStream, $chunk, $localPath);
                    }

                    if (! fflush($localStream)) {
                        throw new SftpException("Unable to flush local file [{$localPath}].");
                    }
                } finally {
                    fclose($localStream);
                }
            } finally {
                fclose($remoteStream);
            }

            try {
                $mode = file_exists($localPath) ? fileperms($localPath) : 0666 & ~umask();
                $permissionsChanged = $mode !== false && chmod($temporaryPath, $mode & 0777);
            } catch (ErrorException $exception) {
                throw new SftpException("Unable to set local file permissions for [{$localPath}].", previous: $exception);
            }

            if (! $permissionsChanged) {
                throw new SftpException("Unable to set local file permissions for [{$localPath}].");
            }

            try {
                $renamed = rename($temporaryPath, $localPath);
            } catch (ErrorException $exception) {
                throw new SftpException("Unable to replace local file [{$localPath}].", previous: $exception);
            }

            if (! $renamed) {
                throw new SftpException("Unable to replace local file [{$localPath}].");
            }

            $completed = true;
        } finally {
            if (! $completed && is_string($temporaryPath) && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }

        return $bytes;
    }

    /**
     * Write a full chunk to the local stream.
     *
     * @param resource $localStream
     */
    protected function writeChunk(mixed $localStream, string $chunk, string $localPath): int
    {
        $written = 0;
        $length = strlen($chunk);

        while ($written < $length) {
            $bytes = fwrite($localStream, substr($chunk, $written));

            if ($bytes === false || $bytes === 0) {
                throw new SftpException("Unable to write local file [{$localPath}].");
            }

            $written += $bytes;
        }

        return $length;
    }
}
