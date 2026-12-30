<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Exception;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\InteractsWithTime;

use function hash;
use function ltrim;
use function serialize;
use function sprintf;
use function substr;
use function trim;
use function unserialize;

class StorageStore implements Store
{
    use InteractsWithTime;
    use RetrievesMultipleKeys;

    /**
     * The expiration timestamp stored for items cached forever.
     */
    protected const int PERMANENT_TIMESTAMP = 9999999999;

    /**
     * The filesystem disk instance.
     */
    protected Filesystem $disk;

    /**
     * The storage path where cache files should be written.
     */
    protected string $directory;

    /**
     * A string that should be prepended to keys.
     */
    protected string $prefix;

    private string $prefixDirectory;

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
     * Create a new storage cache store instance.
     *
     * @param null|array<array-key, class-string>|bool $serializableClasses
     */
    public function __construct(
        Filesystem $disk,
        string $directory = '',
        string $prefix = '',
        array|bool|null $serializableClasses = null,
        ?SerializableClassPolicy $serializableClassPolicy = null,
    ) {
        $this->disk = $disk;
        $this->directory = trim($directory, '/');
        $this->setPrefix($prefix);
        $this->serializableClasses = $serializableClasses;
        $this->serializableClassPolicy = $serializableClassPolicy;
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        $payload = $this->readPayload($this->path($key));
        if ($payload === null) {
            return null;
        }

        if ($payload['expiresAt'] <= $this->currentTime()) {
            $this->forget($key);

            return null;
        }

        try {
            return $this->unserialize(substr($payload['contents'], 10));
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->forget($key);

            return null;
        }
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
        $path = $this->path($key);
        $payload = $this->readPayload($path);
        $available = $payload === null
            ? ! $this->disk->fileExists($path)
            : $payload['expiresAt'] <= $this->currentTime();

        return $available && $this->put($key, $value, $seconds);
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int|false
    {
        $path = $this->path($key);
        $payload = $this->readPayload($path);
        if ($payload === null && $this->disk->fileExists($path)) {
            return false;
        }

        if ($payload === null || $payload['expiresAt'] <= $this->currentTime()) {
            return $this->forever($key, $value) ? $value : false;
        }

        $current = unserialize(substr($payload['contents'], 10), ['allowed_classes' => false]);
        $newValue = Counter::increment($current, $value);

        if ($newValue === false) {
            return false;
        }

        return $this->putWithExpiresAt($key, $newValue, $payload['expiresAt']) ? $newValue : false;
    }

    /**
     * Decrement the value of an item in the cache.
     */
    public function decrement(string $key, int $value = 1): int|false
    {
        return $value === PHP_INT_MIN ? false : $this->increment($key, -$value);
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, 0);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        $path = $this->path($key);
        $payload = $this->readPayload($path);
        if ($payload === null || $payload['expiresAt'] <= $this->currentTime()) {
            return false;
        }

        $header = $this->expiresAtHeader($this->expiration($seconds));

        return $this->disk->put($path, $header . substr($payload['contents'], 10)) !== false;
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        return $this->disk->delete($this->path($key));
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        return $this->disk->deleteDirectory($this->prefixDirectory);
    }

    /**
     * Store an item with an absolute expiration timestamp.
     */
    protected function putWithExpiresAt(string $key, mixed $value, int $expiresAt): bool
    {
        return $this->disk->put(
            $this->path($key),
            $this->expiresAtHeader($expiresAt) . serialize($value)
        ) !== false;
    }

    /**
     * A failed read looks like a miss. Check fileExists() before creating a new entry.
     *
     * @return null|array{expiresAt: int, contents: string}
     */
    private function readPayload(string $path): ?array
    {
        try {
            $contents = $this->disk->get($path);
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return null;
        }

        return $contents === null ? null : [
            'expiresAt' => (int) substr($contents, 0, 10),
            'contents' => $contents,
        ];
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
        $hash = hash('xxh128', $key);

        return $this->prefixDirectory . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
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
     * Get the filesystem disk instance.
     */
    public function getDisk(): Filesystem
    {
        return $this->disk;
    }

    /**
     * Get the working directory of the cache.
     */
    public function getDirectory(): string
    {
        return $this->directory;
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    /**
     * Set the cache key prefix.
     *
     * Persists on the cached store for the worker lifetime;
     * per-request use races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function setPrefix(string $prefix): void
    {
        $this->prefix = $prefix;
        $this->prefixDirectory = ltrim($this->directory . '/' . hash('xxh128', $prefix), '/');
    }
}
