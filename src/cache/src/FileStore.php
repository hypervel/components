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
use Hypervel\Support\InteractsWithTime;
use RuntimeException;

use function array_slice;
use function dirname;
use function hash;
use function implode;
use function intval;
use function is_null;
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
        return $this->getPayload($key)['data'] ?? null;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->putWithExpiresAt($key, $value, $this->expiration($seconds));
    }

    /**
     * Store an item in the cache if the key doesn't exist.
     */
    public function add(string $key, mixed $value, int $seconds): bool
    {
        $this->ensureCacheDirectoryExists($path = $this->path($key));

        $file = new LockableFile($path, 'c+');

        try {
            $file->getExclusiveLock();
        } catch (LockTimeoutException) {
            $file->close();

            return false;
        }

        // A releasing owner can unlink this inode between opening it and acquiring its lock.
        if ($file->wasDeleted()) {
            $file->close();

            return false;
        }

        $expire = $file->read(10);

        if (empty($expire) || $this->currentTime() >= $expire) {
            $file->truncate()
                ->write($this->expiresAtHeader($this->expiration($seconds)) . serialize($value))
                ->close();

            $this->ensurePermissionsAreCorrect($path);

            return true;
        }

        $file->close();

        return false;
    }

    /**
     * Atomically refresh the expiration of a cache key if it matches the expected owner.
     */
    public function refreshIfOwned(string $key, string $expectedOwner, int $seconds): bool
    {
        $this->ensureCacheDirectoryExists($path = $this->path($key));

        $file = new LockableFile($path, 'c+');

        try {
            $file->getExclusiveLock();
        } catch (LockTimeoutException) {
            $file->close();

            return false;
        }

        // Release may replace the path after this refresh opens the old inode.
        if ($file->wasDeleted()) {
            $file->close();

            return false;
        }

        $contents = $file->read();

        if (strlen($contents) < 10) {
            $file->close();

            return false;
        }

        $expire = (int) substr($contents, 0, 10);
        $currentOwner = $this->unserialize(substr($contents, 10));

        if ($currentOwner !== $expectedOwner || $this->currentTime() >= $expire) {
            $file->close();

            return false;
        }

        $file->truncate()
            ->write($this->expiresAtHeader($this->expiration($seconds)) . serialize($expectedOwner))
            ->close();

        $this->ensurePermissionsAreCorrect($path);

        return true;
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
        if (! $this->files->exists($path = $this->path($key))) {
            return false;
        }

        $file = new LockableFile($path, 'c+');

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

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int
    {
        $raw = $this->getPayload($key);
        $expiresAt = $raw['expiresAt'] ?? null;

        return tap(((int) $raw['data']) + $value, function (int $newValue) use ($key, $raw, $expiresAt): void {
            if ($expiresAt === null) {
                $this->put($key, $newValue, $raw['time'] ?? 0);

                return;
            }

            $this->putWithExpiresAt($key, $newValue, $expiresAt);
        });
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(string $key, int $value = 1): int
    {
        return $this->increment($key, $value * -1);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, 0);
    }

    /**
     * Determine if the store can currently create locks.
     */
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
        $payload = $this->getPayload($this->getPrefix() . $key);

        if (is_null($payload['data'])) {
            return false;
        }

        return $this->put($key, $payload['data'], $seconds);
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        if ($this->files->exists($file = $this->path($key))) {
            return tap($this->files->delete($file), function ($forgotten) use ($key) {
                if ($forgotten && $this->files->exists($file = $this->path(Repository::FLEXIBLE_CREATED_KEY_PREFIX . $key))) {
                    $this->files->delete($file);
                }
            });
        }

        return false;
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
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return $this->hasSeparateLockStore();
    }

    /**
     * Remove all locks from the store.
     *
     * @throws RuntimeException
     */
    public function flushLocks(): bool
    {
        if (! $this->hasSeparateLockStore()) {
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

    /**
     * Store an item with an absolute expiration timestamp.
     */
    protected function putWithExpiresAt(string $key, mixed $value, int $expiresAt): bool
    {
        $this->ensureCacheDirectoryExists($path = $this->path($key));

        $result = $this->files->put(
            $path,
            $this->expiresAtHeader($expiresAt) . serialize($value),
            true
        );

        if ($result !== false && $result > 0) {
            $this->ensurePermissionsAreCorrect($path);

            return true;
        }

        return false;
    }

    /**
     * Retrieve an item and expiry time from the cache by key.
     *
     * @return array{data: mixed, time: ?int, expiresAt: ?int}
     */
    protected function getPayload(string $key): array
    {
        $path = $this->path($key);

        // If the file doesn't exist, we obviously cannot return the cache so we will
        // just return null. Otherwise, we'll get the contents of the file and get
        // the expiration UNIX timestamps from the start of the file's contents.
        try {
            $expiresAt = (int) substr(
                $contents = $this->files->get($path, true),
                0,
                10
            );
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $this->emptyPayload();
        }

        // If the current time is greater than expiration timestamps we will delete
        // the file and return null. This helps clean up the old files and keeps
        // this directory much cleaner for us as old files aren't hanging out.
        $currentTime = $this->currentTime();

        if ($currentTime >= $expiresAt) {
            $this->forget($key);

            return $this->emptyPayload();
        }

        try {
            $data = $this->unserialize(substr($contents, 10));
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->forget($key);

            return $this->emptyPayload();
        }

        // Keep Laravel's remaining duration for subclasses; internal rewrites use the exact deadline.
        $time = $expiresAt - $currentTime;

        return ['data' => $data, 'time' => $time, 'expiresAt' => $expiresAt];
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
     * Get a default empty payload for the cache.
     *
     * @return array{data: mixed, time: ?int, expiresAt: ?int}
     */
    protected function emptyPayload(): array
    {
        return ['data' => null, 'time' => null, 'expiresAt' => null];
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

    /**
     * Determine if the lock store is separate from the cache store.
     *
     * @phpstan-assert-if-true !=null $this->lockDirectory
     */
    public function hasSeparateLockStore(): bool
    {
        return $this->lockDirectory !== null && $this->lockDirectory !== $this->directory;
    }
}
