<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers\Concerns;

use ErrorException;
use Hypervel\Coroutine\Coroutine;
use LogicException;
use Monolog\LogRecord;
use Monolog\Utils;
use UnexpectedValueException;

use function dirname;
use function fileinode;
use function fwrite;
use function is_dir;
use function is_resource;
use function sprintf;
use function str_starts_with;
use function stream_set_chunk_size;
use function strlen;
use function strpos;
use function substr;

trait PerformsSafeStreamOperations
{
    /** @var null|true */
    private ?bool $safeDirectoryCreated = null;

    private ?int $safeInodeUrl = null;

    /**
     * Close the configured file stream without installing a process-global
     * error handler around a potentially yielding native operation.
     */
    protected function closeStreamSafely(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        $this->safeDirectoryCreated = null;
        $this->safeInodeUrl = null;

        // Streams passed in as resources are owned by their caller, matching
        // Monolog's behavior. Only URL-backed streams are closed here.
        if ($this->url !== null && is_resource($stream)) {
            try {
                fclose($stream);
            } catch (ErrorException $warning) {
                $this->handleStreamWarning($warning);
            }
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

        while (true) {
            // Closing clears the saved inode, so reopening establishes one new baseline.
            if ($this->hasStreamInodeChanged()) {
                $this->closeStreamSafely();
            }

            if (! is_resource($this->stream)) {
                $url = $this->url;

                if ($url === null || $url === '') {
                    throw new LogicException(
                        'Missing stream url, the stream can not be opened. This may be caused by a premature call to close().'
                        . Utils::getRecordMessageForException($record)
                    );
                }

                $this->createStreamDirectory($url);
                try {
                    $stream = fopen($url, $this->fileOpenMode);
                } catch (ErrorException $warning) {
                    $stream = $this->handleStreamWarning($warning);
                }

                if (! is_resource($stream)) {
                    $this->stream = null;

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
                $this->stream = $stream;
                $this->safeInodeUrl = $this->getStreamInode();
            }

            $stream = $this->stream;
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

            if ($offset === $length) {
                return;
            }

            // Replaying a positive prefix would duplicate part of the log record.
            if ($offset === 0 && ! $retried && $this->url !== null && $this->url !== 'php://memory') {
                $retried = true;
                $this->closeStreamSafely();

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

    private function createStreamDirectory(string $url): void
    {
        if ($this->safeDirectoryCreated === true) {
            return;
        }

        $directory = $this->directoryFromStream($url);

        if ($directory !== null && ! is_dir($directory)) {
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

        $this->safeDirectoryCreated = true;
    }

    private function directoryFromStream(string $stream): ?string
    {
        $schemePosition = strpos($stream, '://');

        if ($schemePosition === false) {
            return dirname($stream);
        }

        return str_starts_with($stream, 'file://')
            ? dirname(substr($stream, 7))
            : null;
    }

    private function getStreamInode(): ?int
    {
        if ($this->url === null || str_starts_with($this->url, 'php://')) {
            return null;
        }

        try {
            $inode = fileinode($this->url);
        } catch (ErrorException $warning) {
            $inode = $this->handleStreamWarning($warning);
        }

        return $inode === false ? null : $inode;
    }

    private function hasStreamInodeChanged(): bool
    {
        return $this->safeInodeUrl !== null
            && $this->safeInodeUrl !== $this->getStreamInode();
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
