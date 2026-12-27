<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers\Concerns;

use ErrorException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Log\Handlers\StreamState;
use LogicException;
use Monolog\LogRecord;
use Monolog\Utils;
use UnexpectedValueException;

use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function fileinode;
use function fstat;
use function fwrite;
use function is_array;
use function is_dir;
use function is_resource;
use function mkdir;
use function sprintf;
use function str_starts_with;
use function stream_set_chunk_size;
use function strlen;
use function strpos;
use function substr;

trait PerformsSafeStreamOperations
{
    private ?StreamState $streamState = null;

    /**
     * Close the configured file stream without installing a process-global
     * error handler around a potentially yielding native operation.
     */
    protected function closeStreamSafely(): void
    {
        $stream = $this->stream;
        $state = $this->streamState;
        $this->stream = null;
        $this->streamState = null;

        // Streams passed in as resources are owned by their caller, matching
        // Monolog's behavior. Only URL-backed streams are closed here.
        if ($state?->writers === 0 && is_resource($stream)) {
            $this->closeResource($stream);
        }
    }

    /**
     * Close a file after its last writer has finished.
     *
     * @param resource $stream
     */
    private function closeResource(mixed $stream): void
    {
        try {
            fclose($stream);
        } catch (ErrorException $warning) {
            $this->handleStreamWarning($warning);
        }
    }

    /**
     * Write a record while preserving Monolog's single reopen retry.
     */
    protected function writeStreamSafely(LogRecord $record): void
    {
        $contents = (string) $record->formatted;
        $length = strlen($contents);
        $retried = false;
        $refreshed = false;

        while (true) {
            if (! is_resource($this->stream) && ! $this->openStream($record)) {
                continue;
            }

            $stream = $this->stream;
            $state = $this->streamState;

            // Check on every write so external rotation cannot leave this worker writing to the archived file.
            if (! $refreshed && $state?->inode !== null) {
                $inode = $this->getStreamInode();

                if ($stream !== $this->stream) {
                    continue;
                }

                if ($inode !== $state->inode) {
                    if ($this->url !== null && $this->localPathFromStream($this->url) !== null) {
                        // A cached parent symlink can still point at the retired log directory.
                        clearstatcache(true);
                    }

                    $this->closeStreamSafely();
                    $refreshed = true;

                    continue;
                }
            }

            if ($state !== null) {
                ++$state->writers;
            }

            try {
                $offset = $this->writeContents($stream, $contents, $length);
            } finally {
                if ($state !== null && --$state->writers === 0 && $stream !== $this->stream) {
                    $this->closeResource($stream);
                }
            }

            if ($offset === $length) {
                return;
            }

            // Replaying a positive prefix would duplicate part of the log record.
            if ($offset === 0 && ! $retried && $this->url !== null && $this->url !== 'php://memory') {
                $retried = true;
                if ($stream === $this->stream) {
                    $this->closeStreamSafely();
                }
                continue;
            }

            throw new UnexpectedValueException(
                sprintf(
                    'Writing to the log %s failed%s.',
                    $this->url === null ? 'stream' : sprintf('file "%s"', $this->url),
                    $offset === 0 ? '' : sprintf(' after %d of %d bytes', $offset, $length),
                ) . Utils::getRecordMessageForException($record)
            );
        }
    }

    /**
     * Open the configured stream and report whether it is still current.
     *
     * @phpstan-assert-if-true =resource $this->stream
     */
    private function openStream(LogRecord $record): bool
    {
        $url = $this->url;

        if ($url === null || $url === '') {
            throw new LogicException(
                'Missing stream url, the stream can not be opened. This may be caused by a premature call to close().'
                . Utils::getRecordMessageForException($record)
            );
        }

        $localPath = $this->localPathFromStream($url);
        if ($localPath !== null) {
            $this->createStreamDirectory(dirname($localPath));
        }

        try {
            $stream = fopen($url, $this->fileOpenMode);
        } catch (ErrorException $warning) {
            $stream = $this->handleStreamWarning($warning);
        }

        if (! is_resource($stream)) {
            throw new UnexpectedValueException(
                sprintf(
                    'The stream or file "%s" could not be opened using mode "%s".',
                    $url,
                    $this->fileOpenMode
                ) . Utils::getRecordMessageForException($record)
            );
        }

        if ($this->filePermission !== null) {
            try {
                chmod($url, $this->filePermission);
            } catch (ErrorException $warning) {
                $this->handleStreamWarning($warning);
            }
        }

        stream_set_chunk_size($stream, $this->streamChunkSize);
        $state = new StreamState($this->openedStreamInode($stream, $localPath !== null));

        // Another coroutine can open or rotate the file while this one waits.
        if (is_resource($this->stream) || $url !== $this->url) {
            $this->closeResource($stream);

            return false;
        }

        $this->stream = $stream;
        $this->streamState = $state;

        return true;
    }

    /**
     * Hold the optional lock across all partial writes of one record.
     *
     * @param resource $stream
     */
    private function writeContents(mixed $stream, string $contents, int $length): int
    {
        $locked = false;

        if ($this->useLocking) {
            try {
                $locked = flock($stream, LOCK_EX);
            } catch (ErrorException $warning) {
                $locked = $this->handleStreamWarning($warning);
            }
        }

        $offset = 0;

        try {
            while ($offset < $length) {
                try {
                    $written = fwrite(
                        $stream,
                        $offset === 0 ? $contents : substr($contents, $offset),
                    );
                } catch (ErrorException $warning) {
                    $written = $this->handleStreamWarning($warning);
                }

                if ($written === false || $written === 0) {
                    break;
                }

                $offset += $written;
            }
        } finally {
            if ($locked) {
                try {
                    flock($stream, LOCK_UN);
                } catch (ErrorException $warning) {
                    $this->handleStreamWarning($warning);
                }
            }
        }

        return $offset;
    }

    /**
     * Create the log directory unless another writer already created it.
     */
    private function createStreamDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            try {
                $created = mkdir($directory, 0777, true);
            } catch (ErrorException $warning) {
                $created = $this->handleStreamWarning($warning);
            }

            if (! $created && ! is_dir($directory)) {
                throw new UnexpectedValueException(
                    sprintf('There is no existing directory at "%s" and it could not be created.', $directory)
                );
            }
        }
    }

    /**
     * Get the filesystem path for a local stream.
     */
    private function localPathFromStream(string $stream): ?string
    {
        $schemePosition = strpos($stream, '://');

        if ($schemePosition === false) {
            return $stream;
        }

        return str_starts_with($stream, 'file://')
            ? substr($stream, 7)
            : null;
    }

    /**
     * Identify the opened file when its path supports rotation checks.
     *
     * @param resource $stream
     */
    private function openedStreamInode(mixed $stream, bool $local): ?int
    {
        $pathInode = $local ? null : $this->getStreamInode();
        if (! $local && $pathInode === null) {
            return null;
        }
        try {
            $stat = fstat($stream);
            if (is_array($stat)) {
                return $stat['ino'];
            }
        } catch (ErrorException $warning) {
            $this->handleStreamWarning($warning);
        }
        return $pathInode ?? $this->getStreamInode();
    }

    /**
     * Read the current inode even if another process rotated the file.
     */
    private function getStreamInode(): ?int
    {
        if ($this->url === null || str_starts_with($this->url, 'php://')) {
            return null;
        }

        try {
            clearstatcache();
            $inode = fileinode($this->url);
        } catch (ErrorException $warning) {
            $inode = $this->handleStreamWarning($warning);
        }

        return $inode === false ? null : $inode;
    }

    /**
     * Treat a stream warning as a failed operation unless it arose while unwinding cancellation.
     */
    private function handleStreamWarning(ErrorException $warning): false
    {
        if (Coroutine::causedByCancellation($warning)) {
            throw $warning;
        }

        return false;
    }
}
