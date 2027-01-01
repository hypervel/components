<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Exception;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Filesystem\LockTimeoutException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\LockableFile;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\InteractsWithTime;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_slice;
use function dirname;
use function hash;
use function implode;
use function intval;
use function is_null;
use function posix_access;
use function posix_get_last_error;
use function serialize;
use function sprintf;
use function str_split;
use function strlen;
use function substr;
use function unserialize;

class FileStore implements CanFlushLocks, LockProvider, Store
{
    use InteractsWithTime;
    use RetrievesMultipleKeys;

    /**
     * The expiration timestamp stored for items cached forever.
     */
    protected const int PERMANENT_TIMESTAMP = 9999999999;

    /**
     * The Filesystem instance.
     */
    protected Filesystem $files;

    /**
     * The file cache directory.
     */
    protected string $directory;

    /**
     * The file cache lock directory.
     */
    protected ?string $lockDirectory = null;

    /**
     * Octal representation of the cache file permissions.
     */
    protected ?int $filePermission;

    /**
     * The classes that should be allowed during unserialization.
     *
     * @var null|array<array-key, class-string>|bool
     */
    protected array|bool|null $serializableClasses;

    /**
     * The shared serializable class policy.
     */
    protected ?SerializableClassPolicy $serializableClassPolicy;

    /**
     * Create a new file cache store instance.
     *
     * @param null|array<array-key, class-string>|bool $serializableClasses
     */
    public function __construct(
        Filesystem $files,
        string $directory,
        ?int $filePermission = null,
        array|bool|null $serializableClasses = null,
        ?SerializableClassPolicy $serializableClassPolicy = null,
    ) {
        $this->files = $files;
        $this->directory = $directory;
        $this->filePermission = $filePermission;
        $this->serializableClasses = $serializableClasses;
        $this->serializableClassPolicy = $serializableClassPolicy;
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        $path = $this->path($key);
        try {
            $contents = $this->files->get($path, true);
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return null;
        }

        if ($this->currentTime() >= (int) substr($contents, 0, 10)) {
            $this->removeStaleFile($path);

            return null;
        }

        try {
            return $this->unserialize(substr($contents, 10));
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->removeStaleFile($path, $contents);

            return null;
        }
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        $payload = serialize($value);
        $file = $this->lockForWrite($path = $this->path($key));

        try {
            $this->writeRecord($file, $this->expiration($seconds), $payload);
        } finally {
            $file->close();
        }

        $this->ensurePermissionsAreCorrect($path);

        return true;
    }

    /**
     * Store an item in the cache if the key doesn't exist.
     */
    public function add(string $key, mixed $value, ?int $seconds): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Cache add requires positive seconds or null for a permanent entry.');
        }

        $this->ensureCacheDirectoryExists($path = $this->path($key));
        $file = new LockableFile($path, 'c+');

        try {
            try {
                $file->getExclusiveLock();
            } catch (LockTimeoutException) {
                return false;
            }

            if ($file->wasDeleted() || (int) $file->read(10) > $this->currentTime()) {
                return false;
            }

            $payload = serialize($value);
            $expiration = $seconds === null ? self::PERMANENT_TIMESTAMP : $this->expiration($seconds);

            $this->writeRecord($file, $expiration, $payload);
        } finally {
            $file->close();
        }

        $this->ensurePermissionsAreCorrect($path);

        return true;
    }

    /**
     * Atomically refresh the expiration of a cache key if it matches the expected owner.
     */
    public function refreshIfOwned(string $key, string $expectedOwner, int $seconds): bool
    {
        return $this->updateExpiration($key, $seconds, $expectedOwner);
    }

    private function updateExpiration(string $key, int $seconds, ?string $expectedOwner): bool
    {
        $file = $this->openExistingFile($this->path($key));
        if ($file === null) {
            return false;
        }

        try {
            $file->getExclusiveLock(block: true);

            if ($file->wasDeleted()) {
                return false;
            }

            // Touch only needs the header and proof that a payload follows it.
            $contents = $file->read($expectedOwner === null ? 11 : null);
            if (strlen($contents) <= 10 || (int) substr($contents, 0, 10) <= $this->currentTime()) {
                return false;
            }

            if ($expectedOwner !== null && substr($contents, 10) !== serialize($expectedOwner)) {
                return false;
            }

            $file->rewind()->write($this->expiresAtHeader($this->expiration($seconds)));

            return true;
        } finally {
            $file->close();
        }
    }

    /**
     * Read the owner of a live lock without removing its file.
     */
    public function getLockOwner(string $key): ?string
    {
        try {
            $contents = $this->files->get($this->path($key), true);

            if ($this->currentTime() >= (int) substr($contents, 0, 10)) {
                return null;
            }

            return $this->unserialize(substr($contents, 10));
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return null;
        }
    }

    /**
     * Remove a lock file only while its expected owner holds it.
     */
    public function forgetIfOwned(string $key, string $expectedOwner): bool
    {
        $file = $this->openExistingFile($path = $this->path($key));
        if ($file === null) {
            return false;
        }

        try {
            $file->getExclusiveLock(block: true);

            // A waiting release must never unlink the replacement for its old inode.
            if ($file->wasDeleted()) {
                return false;
            }

            $contents = $file->read();
            $empty = strlen($contents) < 10;
            $owned = ! $empty && $this->unserialize(substr($contents, 10)) === $expectedOwner;
            $live = $owned && $this->currentTime() < (int) substr($contents, 0, 10);

            // Keep the lock through deletion; acquisition rejects any orphaned open handle.
            $deleted = ($owned || $empty) && $this->files->delete($path);

            return $live && $deleted;
        } finally {
            $file->close();
        }
    }

    /**
     * Get the number of seconds until the given key expires.
     */
    public function remainingSeconds(string $key): ?float
    {
        try {
            $expire = (int) substr($this->files->get($this->path($key), true), 0, 10);
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return null;
        }

        if ($expire >= self::PERMANENT_TIMESTAMP) {
            return null;
        }

        $remaining = $expire - $this->currentTime();

        return $remaining > 0 ? (float) $remaining : null;
    }

    public function increment(string $key, int $value = 1): int|false
    {
        $file = $this->lockForWrite($path = $this->path($key));

        try {
            $contents = $file->read();
            $expiresAt = (int) substr($contents, 0, 10);

            if ($expiresAt <= $this->currentTime()) {
                $expiresAt = self::PERMANENT_TIMESTAMP;
            } else {
                // Never run wakeup hooks while holding the counter lock.
                $current = unserialize(substr($contents, 10), ['allowed_classes' => false]);
                $value = Counter::increment($current, $value);
                if ($value === false) {
                    return false;
                }
            }

            $this->writeRecord($file, $expiresAt, serialize($value));
        } finally {
            $file->close();
        }

        $this->ensurePermissionsAreCorrect($path);

        return $value;
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, 0);
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): FileLock
    {
        $this->ensureCacheDirectoryExists($this->lockDirectory ?? $this->directory);

        return new FileLock(
            new static(
                $this->files,
                $this->lockDirectory ?? $this->directory,
                $this->filePermission,
                $this->serializableClasses,
                $this->serializableClassPolicy,
            ),
            "file-store-lock:{$name}",
            $seconds,
            $owner
        );
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): FileLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        return $this->updateExpiration($key, $seconds, null);
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        $path = $this->path($key);

        return $this->files->delete($path) || (! posix_access($path) && posix_get_last_error() === SOCKET_ENOENT);
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        if (! $this->files->isDirectory($this->directory)) {
            return false;
        }

        foreach ($this->files->directories($this->directory) as $directory) {
            $deleted = $this->files->deleteDirectory($directory);

            if (! $deleted || $this->files->exists($directory)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true !=null $this->lockDirectory
     */
    public function supportsFlushingLocks(): bool
    {
        return $this->lockDirectory !== null && $this->lockDirectory !== $this->directory;
    }

    /**
     * Remove all locks from the store.
     *
     * @throws RuntimeException
     */
    public function flushLocks(): bool
    {
        if (! $this->supportsFlushingLocks()) {
            throw new RuntimeException('Flushing locks is only supported when the lock store is separate from the cache store.');
        }

        if (! $this->files->isDirectory($this->lockDirectory)) {
            return false;
        }

        foreach ($this->files->directories($this->lockDirectory) as $lockDirectory) {
            $deleted = $this->files->deleteDirectory($lockDirectory);

            if (! $deleted || $this->files->exists($lockDirectory)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the Filesystem instance.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->files;
    }

    /**
     * Get the working directory of the cache.
     */
    public function getDirectory(): string
    {
        return $this->directory;
    }

    /**
     * Set the working directory of the cache.
     *
     * Persists on the cached store for the worker lifetime;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setDirectory(string $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    /**
     * Set the cache directory where locks should be stored.
     *
     * Persists on the cached store for the worker lifetime;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setLockDirectory(?string $lockDirectory): static
    {
        $this->lockDirectory = $lockDirectory;

        return $this;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return '';
    }

    /**
     * Create the file cache directory if necessary.
     */
    protected function ensureCacheDirectoryExists(string $path): void
    {
        $directory = dirname($path);

        if (! $this->files->exists($directory)) {
            $this->files->makeDirectory($directory, 0777, true, true);

            // We're creating two levels of directories (e.g. 7e/24), so we check them both...
            $this->ensurePermissionsAreCorrect($directory);
            $this->ensurePermissionsAreCorrect(dirname($directory));
        }
    }

    /**
     * Ensure the created node has the correct permissions.
     */
    protected function ensurePermissionsAreCorrect(string $path): void
    {
        if (is_null($this->filePermission)
            || intval($this->files->chmod($path), 8) === $this->filePermission) {
            return;
        }

        $this->files->chmod($path, $this->filePermission);
    }

    private function lockForWrite(string $path): LockableFile
    {
        $this->ensureCacheDirectoryExists($path);

        while (true) {
            $file = new LockableFile($path, 'c+');

            try {
                $file->getExclusiveLock(block: true);
                if (! $file->wasDeleted()) {
                    return $file;
                }
            } catch (Throwable $failure) {
                $file->close();

                throw $failure;
            }

            // A delete can unlink the file while we wait. Lock its replacement before reading.
            $file->close();
        }
    }

    private function writeRecord(LockableFile $file, int $expiresAt, string $payload): void
    {
        $file->truncate();
        try {
            $file->write($this->expiresAtHeader($expiresAt) . $payload);
        } catch (Throwable $failure) {
            // A partial record with a live header would block conditional inserts.
            try {
                $file->truncate();
            } catch (Throwable $cleanup) {
                throw FailureReporter::preferCancellation($failure, $cleanup);
            }

            throw $failure;
        }
    }

    private function removeStaleFile(string $path, ?string $invalidContents = null): void
    {
        $file = $this->openExistingFile($path);
        if ($file === null) {
            return;
        }

        try {
            try {
                $file->getExclusiveLock();
            } catch (LockTimeoutException) {
                return;
            }

            // A writer may have replaced the record since the shared read.
            if (! $file->wasDeleted() && ($invalidContents === null
                ? (int) $file->read(10) <= $this->currentTime()
                : $file->read() === $invalidContents)) {
                $this->files->delete($path);
            }
        } finally {
            $file->close();
        }
    }

    private function openExistingFile(string $path): ?LockableFile
    {
        try {
            return new LockableFile($path, 'r+');
        } catch (RuntimeException $exception) {
            if (! posix_access($path) && posix_get_last_error() === SOCKET_ENOENT) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Unserialize the given value.
     */
    protected function unserialize(string $value): mixed
    {
        if ($this->serializableClassPolicy !== null) {
            return $this->serializableClassPolicy->unserialize($value);
        }

        if ($this->serializableClasses !== null) {
            return unserialize($value, ['allowed_classes' => $this->serializableClasses]);
        }

        return unserialize($value);
    }

    /**
     * Get the full path for the given cache key.
     */
    public function path(string $key): string
    {
        $parts = array_slice(str_split($hash = hash('xxh128', $key), 2), 0, 2);

        return $this->directory . '/' . implode('/', $parts) . '/' . $hash;
    }

    /**
     * Get the expiration time based on the given seconds.
     */
    protected function expiration(int $seconds): int
    {
        $time = $this->availableAt($seconds);

        return $seconds === 0 || $time > self::PERMANENT_TIMESTAMP ? self::PERMANENT_TIMESTAMP : $time;
    }

    /**
     * Get the fixed-width expiration header for a cache item.
     */
    protected function expiresAtHeader(int $expiresAt): string
    {
        return sprintf('%010d', $expiresAt);
    }
}
