<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Hypervel\Contracts\Filesystem\LockTimeoutException;
use Hypervel\Coroutine\Coroutine;
use RuntimeException;
use Throwable;

use function dirname;
use function fflush;
use function fread;
use function fstat;
use function ftruncate;
use function fwrite;
use function is_dir;
use function rewind;
use function str_starts_with;
use function substr;

class LockableFile
{
    /**
     * The file resource.
     *
     * @var resource
     */
    protected $handle;

    /**
     * The file path.
     */
    protected string $path;

    /**
     * Indicates if the file is locked.
     */
    protected bool $isLocked = false;

    /**
     * Create a new File instance.
     */
    public function __construct(string $path, string $mode)
    {
        $this->path = $path;

        if (! str_starts_with($mode, 'r')) {
            $this->ensureDirectoryExists($path);
        }

        $this->createResource($path, $mode);
    }

    /**
     * Create the file's directory if necessary.
     */
    protected function ensureDirectoryExists(string $path): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create directory at path [{$directory}].");
        }
    }

    /**
     * Create the file resource.
     *
     * @throws RuntimeException
     */
    protected function createResource(string $path, string $mode): void
    {
        $handle = @fopen($path, $mode);

        if ($handle === false) {
            throw new RuntimeException("Unable to open file at path [{$path}].");
        }

        $this->handle = $handle;
    }

    /**
     * Read the file contents.
     */
    public function read(?int $length = null): string
    {
        // @phpstan-ignore argument.type (fread rejects a length below one)
        $contents = @fread($this->handle, $length ?? ($this->size() ?: 1));

        if ($contents === false) {
            throw new RuntimeException("Unable to read from file at path [{$this->path}].");
        }

        return $contents;
    }

    /**
     * Get the file size.
     */
    public function size(): int
    {
        $stat = @fstat($this->handle);

        if ($stat === false) {
            throw new RuntimeException("Unable to determine the size of file at path [{$this->path}].");
        }

        return $stat['size'];
    }

    /**
     * Determine whether the open file has been unlinked.
     */
    public function wasDeleted(): bool
    {
        $stat = @fstat($this->handle);

        if ($stat === false) {
            throw new RuntimeException("Unable to determine the link count of file at path [{$this->path}].");
        }

        return $stat['nlink'] === 0;
    }

    /**
     * Write to the file.
     *
     * @return $this
     */
    public function write(string $contents): static
    {
        while ($contents !== '') {
            $written = @fwrite($this->handle, $contents);

            if ($written === false || $written === 0) {
                throw new RuntimeException("Unable to write to file at path [{$this->path}].");
            }

            $contents = substr($contents, $written);
        }

        if (! @fflush($this->handle)) {
            throw new RuntimeException("Unable to flush file at path [{$this->path}].");
        }

        return $this;
    }

    public function rewind(): static
    {
        if (! @rewind($this->handle)) {
            throw new RuntimeException("Unable to rewind file at path [{$this->path}].");
        }

        return $this;
    }

    public function truncate(): static
    {
        $this->rewind();

        if (! @ftruncate($this->handle, 0)) {
            throw new RuntimeException("Unable to truncate file at path [{$this->path}].");
        }

        return $this;
    }

    /**
     * Get a shared lock on the file.
     *
     * @return $this
     *
     * @throws LockTimeoutException
     */
    public function getSharedLock(bool $block = false): static
    {
        if (! @flock($this->handle, LOCK_SH | ($block ? 0 : LOCK_NB))) {
            throw new LockTimeoutException("Unable to acquire file lock at path [{$this->path}].");
        }

        $this->isLocked = true;

        return $this;
    }

    /**
     * Get an exclusive lock on the file.
     *
     * @return $this
     *
     * @throws LockTimeoutException
     */
    public function getExclusiveLock(bool $block = false): static
    {
        if (! @flock($this->handle, LOCK_EX | ($block ? 0 : LOCK_NB))) {
            throw new LockTimeoutException("Unable to acquire file lock at path [{$this->path}].");
        }

        $this->isLocked = true;

        return $this;
    }

    /**
     * Release the lock on the file.
     *
     * @return $this
     */
    public function releaseLock(): static
    {
        if (! @flock($this->handle, LOCK_UN)) {
            throw new RuntimeException("Unable to release file lock at path [{$this->path}].");
        }

        $this->isLocked = false;

        return $this;
    }

    /**
     * Close the file.
     */
    public function close(): bool
    {
        $exception = null;

        if ($this->isLocked) {
            try {
                $this->releaseLock();
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }
        }

        try {
            $closed = @fclose($this->handle);

            if (! $closed) {
                throw new RuntimeException("Unable to close file at path [{$this->path}].");
            }
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }

        return true;
    }
}
