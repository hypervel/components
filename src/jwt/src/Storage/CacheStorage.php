<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Storage;

use Hypervel\Contracts\Cache\AuthoritativeRawReadable;
use Hypervel\Contracts\Cache\Repository as CacheContract;
use Hypervel\Jwt\Contracts\StorageContract;

use function hash;
use function is_array;
use function is_int;

class CacheStorage implements StorageContract
{
    /**
     * Prefix that keeps blacklist keys apart from other cache keys.
     */
    private const string KEY_PREFIX = 'jwt_blacklist:';

    private const array TAGS = ['jwt_blacklist'];

    /** @var null|non-empty-list<non-empty-string> */
    private readonly ?array $tags;

    public function __construct(private readonly CacheContract $cache)
    {
        $this->tags = $cache->supportsTags() ? self::TAGS : null;
    }

    public function add(string $key, mixed $value, ?int $seconds): bool
    {
        $key = $this->storageKey($key);
        if ($this->cache->add($key, $value, $seconds, tags: $this->tags)) {
            return true;
        }

        // A rejected add alone cannot distinguish a duplicate from a failed write.
        $existing = $this->read($key);

        return $existing === 'forever' || (is_array($existing) && is_int($existing['valid_until'] ?? null));
    }

    public function forever(string $key, mixed $value): bool
    {
        return $this->cache->tryPut($this->storageKey($key), $value, null, tags: $this->tags);
    }

    public function get(string $key): mixed
    {
        return $this->read($this->storageKey($key));
    }

    private function read(string $key): mixed
    {
        // Other workers can revoke immediately while an upper layer still serves grace.
        return $this->cache instanceof AuthoritativeRawReadable
            ? $this->cache->getAuthoritativeRaw($key)
            : $this->cache->get($key);
    }

    public function destroy(string $key): void
    {
        $this->cache->forget($this->storageKey($key));
    }

    public function flush(): void
    {
        $this->cache->invalidateTags(self::TAGS);
    }

    /**
     * Get the cache key for a logical blacklist key.
     */
    protected function storageKey(string $key): string
    {
        // Hashing bounds application-chosen identifiers to fit limited key columns,
        // such as the database store's. SHA-256 keeps distinct identifiers apart.
        return self::KEY_PREFIX . hash('sha256', $key);
    }
}
