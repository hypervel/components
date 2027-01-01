<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\Grammar;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Support\BinaryCodec;
use Hypervel\Support\InteractsWithTime;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;

use function array_chunk;
use function array_fill;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function base64_decode;
use function base64_encode;
use function chr;
use function count;
use function is_null;
use function ord;
use function serialize;
use function str_contains;
use function strlen;
use function strtr;
use function substr;
use function unserialize;

class DatabaseStore implements CanFlushLocks, LockProvider, ProvidesReplicaReads, Store
{
    use InteractsWithTime;

    public const string DEFAULT_LOCK_TABLE = 'cache_locks';

    public const int MYSQL_IDENTIFIER_BYTES = 1020;

    private const int MYSQL_VALUE_BYTES = 16_777_215;

    private const int FOREVER_SECONDS = 315360000;

    // Limit the number of keys and bindings sent in one write or delete statement.
    private const int BATCH_SIZE = 250;

    /**
     * Create a new database store.
     *
     * @param array{int, int}|array{} $lockLottery
     * @param null|array<array-key, class-string>|bool $serializableClasses
     */
    public function __construct(
        protected readonly ConnectionResolverInterface $resolver,
        protected readonly ?string $connectionName,
        protected readonly string $table,
        protected readonly string $prefix = '',
        protected readonly string $lockTable = self::DEFAULT_LOCK_TABLE,
        protected readonly array $lockLottery = DatabaseLock::DEFAULT_LOTTERY,
        protected readonly int $defaultLockTimeoutInSeconds = DatabaseLock::DEFAULT_TIMEOUT_SECONDS,
        protected readonly array|bool|null $serializableClasses = null,
        protected readonly ?SerializableClassPolicy $serializableClassPolicy = null,
        protected readonly ?string $lockConnectionName = null,
    ) {
        ConnectionName::requireWritable($connectionName);
        ConnectionName::requireWritable($lockConnectionName);
    }

    /**
     * Get a fresh connection from the pool.
     */
    protected function connection(): ConnectionInterface
    {
        return $this->resolver->connection($this->connectionName ?? ConnectionName::requireWritable($this->resolver->getDefaultConnection()));
    }

    /**
     * Retrieve an item from the cache by key.
     */
    public function get(string $key): mixed
    {
        return $this->many([$key])[$key];
    }

    /**
     * Retrieve multiple items from the cache by key.
     *
     * Items not found in the cache will have a null value.
     */
    public function many(array $keys): array
    {
        return $this->readMany($keys, replica: false);
    }

    /** @internal */
    public function replicaStore(): ReplicaStore
    {
        return new ReplicaStore(
            fn (string $key): mixed => $this->readMany([$key], replica: true)[$key],
            fn (array $keys): array => $this->readMany($keys, replica: true),
        );
    }

    /**
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    private function readMany(array $keys, bool $replica): array
    {
        if ($keys === []) {
            return [];
        }

        $prefixedKeys = [];

        foreach ($keys as $key) {
            $prefixedKeys[$key] = $this->prefix . $key;
        }

        $query = $this->table()->whereIn('key', array_values($prefixedKeys));

        if ($replica) {
            $connection = $query->getConnection();
            if (! $connection->hasReadEndpoint()) {
                throw new InvalidArgumentException('Replica cache reads need a database connection with a read endpoint. Configure read on the base connection and omit ::write.');
            }

            $rows = $connection->usingReadPdo(static fn () => $query->get());
        } else {
            $rows = $query->useWritePdo()->get();
        }

        $currentTime = $this->currentTime();
        $live = [];
        $expired = [];

        foreach ($rows as $row) {
            if ($row->expiration > $currentTime) {
                $live[$row->key] ??= $row->value;
            } elseif (! $replica) {
                $expired[] = $row->key;
            }
        }

        unset($rows, $row);

        if ($expired !== []) {
            $this->forgetManyIfExpired($expired, prefixed: true);
        }

        $results = [];

        foreach ($prefixedKeys as $key => $prefixed) {
            $results[$key] = array_key_exists($prefixed, $live) ? $this->unserialize($live[$prefixed]) : null;
        }

        return $results;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     */
    public function put(string $key, mixed $value, int $seconds): bool
    {
        return $this->putMany([$key => $value], $seconds);
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, int $seconds): bool
    {
        if (empty($values)) {
            return true;
        }

        $query = $this->table();
        $grammar = $query->getGrammar();
        $expiration = $this->availableAt($seconds);
        $serializedValues = [];

        foreach ($values as $key => $value) {
            $serializedValues[] = $this->cacheRow($grammar, $this->prefix . $key, $this->serialize($value), $expiration);
        }

        // Identical-value upserts can report zero affected rows.
        $query->upsert($serializedValues, 'key');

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

        $expiration = $this->table()->useWritePdo()->where('key', $this->prefix . $key)->value('expiration');

        if ($expiration !== null && $expiration > $this->getTime()) {
            return false;
        }

        return $this->insertIfMissing($key, $value, $seconds ?? self::FOREVER_SECONDS, $expiration !== null);
    }

    private function insertIfMissing(string $key, mixed $value, int $seconds, bool $replaceExpired = false): bool
    {
        $query = $this->table();
        $row = $this->cacheRow($query->getGrammar(), $this->prefix . $key, $this->serialize($value), $this->availableAt($seconds));

        if ($replaceExpired && $query->where('key', $row['key'])
            ->where('expiration', '<=', $this->getTime())
            ->update(['value' => $row['value'], 'expiration' => $row['expiration']]) > 0) {
            return true;
        }

        // A concurrent prune can remove the expired row before the update.
        return $query->insertOrIgnore($row) > 0;
    }

    /** @return array{key: string, value: string, expiration: int} */
    private function cacheRow(Grammar $grammar, string $key, string $serialized, int $expiration): array
    {
        if ($grammar instanceof MySqlGrammar) {
            // INSERT IGNORE and non-strict writes can silently truncate either column.
            if (strlen($key) > self::MYSQL_IDENTIFIER_BYTES) {
                throw new InvalidArgumentException('Prefixed cache key is ' . strlen($key) . ' bytes. Maximum is ' . self::MYSQL_IDENTIFIER_BYTES . '.');
            }

            if (strlen($serialized) > self::MYSQL_VALUE_BYTES) {
                throw new InvalidArgumentException('Serialized cache value is ' . strlen($serialized) . ' bytes. Maximum is ' . self::MYSQL_VALUE_BYTES . '.');
            }
        } elseif (($grammar instanceof PostgresGrammar || $grammar instanceof SQLiteGrammar) && BinaryCodec::isBinary($serialized)) {
            $serialized = base64_encode($serialized);
        }

        return ['key' => $key, 'value' => $serialized, 'expiration' => $expiration];
    }

    /**
     * Increment the value of an item in the cache.
     */
    public function increment(string $key, int $value = 1): int|false
    {
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            $new = $this->incrementExisting($key, $value);

            if (! is_null($new)) {
                return $new;
            }

            // The locked read found no row, so skip the read that add() does first.
            if ($this->insertIfMissing($key, $value, self::FOREVER_SECONDS)) {
                return $value;
            }
        }

        return false;
    }

    private function incrementExisting(string $key, int $value): int|false|null
    {
        return $this->connection()->transaction(function ($connection) use ($key, $value) {
            $prefixed = $this->prefix . $key;

            $cache = $connection->table($this->table)
                ->where('key', $prefixed)
                ->lockForUpdate()
                ->first();

            // Returning null tells the caller to insert the missing item.
            if (is_null($cache)) {
                return null;
            }

            if ($cache->expiration <= $this->getTime()) {
                $connection->table($this->table)->where('key', $prefixed)->update([
                    'value' => $this->serialize($value),
                    'expiration' => $this->availableAt(self::FOREVER_SECONDS),
                ]);

                return $value;
            }

            // Avoid running application wakeup hooks while holding the row lock.
            $current = $this->unserialize($cache->value, allowClasses: false);
            $new = Counter::increment($current, $value);
            if ($new === false) {
                return false;
            }

            // Changing the value must not extend the item's lifetime.
            $connection->table($this->table)->where('key', $prefixed)->update([
                'value' => $this->serialize($new),
            ]);

            return $new;
        });
    }

    /**
     * Get the current system time.
     */
    protected function getTime(): int
    {
        return $this->currentTime();
    }

    /**
     * Store an item in the cache indefinitely.
     */
    public function forever(string $key, mixed $value): bool
    {
        return $this->put($key, $value, self::FOREVER_SECONDS);
    }

    /**
     * Store multiple items in the cache indefinitely with one upsert per chunk.
     *
     * @internal
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, bool>
     */
    public function foreverMany(array $values): array
    {
        $results = [];

        if (! $this->usesOwnMethod('forever') || ! $this->usesOwnMethod('put') || ! $this->usesOwnMethod('putMany')) {
            foreach ($values as $key => $value) {
                $results[$key] = $this->forever((string) $key, $value);
            }

            return $results;
        }

        foreach (array_chunk($values, self::BATCH_SIZE, true) as $chunk) {
            $results += array_fill_keys(array_keys($chunk), $this->putMany($chunk, self::FOREVER_SECONDS));
        }

        return $results;
    }

    public function supportsLocks(): bool
    {
        return true;
    }

    /**
     * Get a lock instance.
     */
    public function lock(string $name, int $seconds = 0, ?string $owner = null): DatabaseLock
    {
        return new DatabaseLock(
            $this->resolver,
            $this->lockConnectionName ?? $this->connectionName,
            $this->prefix . $name,
            $this->lockTable,
            $seconds,
            $owner,
            $this->lockLottery,
            $this->defaultLockTimeoutInSeconds
        );
    }

    /**
     * Restore a lock instance using the owner identifier.
     */
    public function restoreLock(string $name, string $owner): DatabaseLock
    {
        return $this->lock($name, 0, $owner);
    }

    /**
     * Adjust the expiration time of a cached item.
     */
    public function touch(string $key, int $seconds): bool
    {
        $now = $this->getTime();

        $expiration = $this->availableAt($seconds);
        $query = $this->table()
            ->where('key', '=', $this->getPrefix() . $key)
            ->where('expiration', '>', $now);

        if ($query->update(['expiration' => $expiration]) > 0) {
            return true;
        }

        // MySQL counts changed rows. An unchanged live deadline also succeeds.
        return $query->getGrammar() instanceof MySqlGrammar
            && $query->where('expiration', $expiration)->sharedLock()->exists();
    }

    /**
     * Remove an item from the cache.
     */
    public function forget(string $key): bool
    {
        return $this->forgetMany([$key]);
    }

    /**
     * Remove multiple items from the cache with one query per chunk.
     *
     * @internal
     *
     * @param array<array-key, string> $keys
     * @return list<bool>
     */
    public function forgetManyKeys(array $keys): array
    {
        if (! $this->usesOwnMethod('forget') || ! $this->usesOwnMethod('forgetMany')) {
            return array_map($this->forget(...), array_values($keys));
        }

        foreach (array_chunk(array_unique($keys), self::BATCH_SIZE) as $chunk) {
            $this->forgetMany($chunk);
        }

        return array_fill(0, count($keys), true);
    }

    /**
     * Determine whether batching preserves the store's per-key behavior.
     */
    private function usesOwnMethod(string $method): bool
    {
        return static::class === self::class || (new ReflectionMethod($this, $method))->class === self::class;
    }

    /**
     * Remove an item from the cache if it is expired.
     */
    public function forgetIfExpired(string $key): bool
    {
        return $this->forgetManyIfExpired([$key]);
    }

    /**
     * Remove multiple items from the cache.
     *
     * @param array<int, string> $keys
     */
    protected function forgetMany(array $keys): bool
    {
        $this->table()->whereIn('key', $this->keysForDeletion($keys))->delete();

        return true;
    }

    /**
     * Remove all expired items from the given set from the cache.
     *
     * @param array<int, string> $keys
     */
    protected function forgetManyIfExpired(array $keys, bool $prefixed = false): bool
    {
        $this->table()
            ->whereIn('key', $this->keysForDeletion($keys, $prefixed))
            ->where('expiration', '<=', $this->getTime())
            ->delete();

        return true;
    }

    /**
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    private function keysForDeletion(array $keys, bool $prefixed = false): array
    {
        if ($prefixed || $this->prefix === '') {
            return $keys;
        }

        return array_map(fn (string $key): string => $this->prefix . $key, $keys);
    }

    /**
     * Remove all items from the cache.
     */
    public function flush(): bool
    {
        return $this->flushTable($this->table());
    }

    /**
     * Determine if the store can currently flush locks.
     */
    public function supportsFlushingLocks(): bool
    {
        return $this->lockTable !== $this->table;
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

        return $this->flushTable($this->lockTable());
    }

    private function flushTable(Builder $query): bool
    {
        if ($this->prefix !== '') {
            $grammar = $query->getGrammar();
            $key = $grammar->wrap('key');

            if ($grammar instanceof MySqlGrammar) {
                $pattern = strtr($this->prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $query->whereRaw("{$key} like cast(? as binary) escape '!'", [$pattern]);
            } elseif ($grammar instanceof PostgresGrammar) {
                $query->whereRaw("starts_with({$key}, ?)", [$this->prefix]);
            } elseif ($grammar instanceof SQLiteGrammar) {
                // UTF-16le can interleave unrelated keys inside the index range.
                $query->where('key', '>=', $this->prefix)->whereRaw("instr({$key}, ?) = 1", [$this->prefix]);

                $lastByte = ord($this->prefix[-1]);
                if ($lastByte < 0x7F) {
                    $query->where('key', '<', substr($this->prefix, 0, -1) . chr($lastByte + 1));
                }
            } else {
                throw new RuntimeException('This database grammar cannot clear a cache prefix. Use dedicated tables with an empty prefix.');
            }
        }

        $query->delete();

        return true;
    }

    /**
     * Remove all expired entries from the cache.
     */
    public function pruneExpired(): int
    {
        $chunkSize = 1000;
        $query = $this->table()->identifiedBy('key')->where('expiration', '<=', $this->currentTime())->orderBy('expiration')->limit($chunkSize);
        $total = 0;

        do {
            $deleted = $query->delete();
            $total += $deleted;
        } while ($deleted === $chunkSize);

        return $total;
    }

    /**
     * Get a query builder for the cache table.
     */
    protected function table(): Builder
    {
        return $this->connection()->table($this->table);
    }

    /**
     * Get a query builder for the cache locks table.
     */
    protected function lockTable(): Builder
    {
        return $this->getLockConnection()->table($this->lockTable);
    }

    /**
     * Get the underlying database connection.
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->connection();
    }

    /**
     * Get the connection used to manage locks.
     */
    public function getLockConnection(): ConnectionInterface
    {
        return $this->lockConnectionName === null
            ? $this->connection()
            : $this->resolver->connection($this->lockConnectionName);
    }

    /**
     * Get the cache key prefix.
     */
    public function getPrefix(): string
    {
        return $this->prefix;
    }

    protected function serialize(mixed $value): string
    {
        return serialize($value);
    }

    protected function unserialize(string $value, bool $allowClasses = true): mixed
    {
        // Every serialized PHP value contains ':' or ';'. Base64 contains neither.
        if (! str_contains($value, ':') && ! str_contains($value, ';')) {
            $value = base64_decode($value);
        }

        if (! $allowClasses) {
            return unserialize($value, ['allowed_classes' => false]);
        }

        if ($this->serializableClassPolicy !== null) {
            return $this->serializableClassPolicy->unserialize($value);
        }

        if ($this->serializableClasses !== null) {
            return unserialize($value, ['allowed_classes' => $this->serializableClasses]);
        }

        return unserialize($value);
    }
}
