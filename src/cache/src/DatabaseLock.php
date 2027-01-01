<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\RefreshableLock;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\DetectsConcurrencyErrors;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use InvalidArgumentException;
use Throwable;

use function count;
use function random_int;
use function strlen;

class DatabaseLock extends Lock implements RefreshableLock
{
    use DetectsConcurrencyErrors;

    public const array DEFAULT_LOTTERY = [2, 100];

    public const int DEFAULT_TIMEOUT_SECONDS = 86400;

    /**
     * The database connection resolver.
     */
    protected ConnectionResolverInterface $resolver;

    /**
     * The connection name.
     */
    protected ?string $connectionName;

    /**
     * The database table name.
     */
    protected string $table;

    /**
     * The prune probability odds.
     *
     * @var null|array{int, int}|array{}
     */
    protected ?array $lottery;

    /**
     * The default number of seconds that a lock should be held.
     */
    protected int $defaultTimeoutInSeconds;

    /**
     * Create a new lock instance.
     *
     * @param null|array{int, int}|array{} $lottery the prune probability odds, or null to disable automatic pruning
     */
    public function __construct(
        ConnectionResolverInterface $resolver,
        ?string $connectionName,
        string $name,
        string $table,
        int $seconds,
        ?string $owner = null,
        ?array $lottery = self::DEFAULT_LOTTERY,
        int $defaultTimeoutInSeconds = self::DEFAULT_TIMEOUT_SECONDS
    ) {
        if ($defaultTimeoutInSeconds < 1) {
            throw new InvalidArgumentException('The database lock timeout must be at least one second.');
        }

        parent::__construct($name, $seconds, $owner);

        $this->resolver = $resolver;
        $this->connectionName = ConnectionName::requireWritable($connectionName);
        $this->table = $table;
        $this->lottery = $lottery;
        $this->defaultTimeoutInSeconds = $defaultTimeoutInSeconds;
    }

    /**
     * Get a fresh connection from the pool.
     */
    protected function connection(): ConnectionInterface
    {
        return $this->resolver->connection($this->connectionName ?? ConnectionName::requireWritable($this->resolver->getDefaultConnection()));
    }

    /**
     * Attempt to acquire the lock.
     *
     * @throws Throwable
     */
    public function acquire(): bool
    {
        $connection = $this->connection();
        $grammar = $connection->getQueryGrammar();

        if ($grammar instanceof MySqlGrammar) {
            if (strlen($this->name) > DatabaseStore::MYSQL_IDENTIFIER_BYTES) {
                throw new InvalidArgumentException('Prefixed lock name is ' . strlen($this->name) . ' bytes. Maximum is ' . DatabaseStore::MYSQL_IDENTIFIER_BYTES . '.');
            }

            if (strlen($this->owner) > DatabaseStore::MYSQL_IDENTIFIER_BYTES) {
                throw new InvalidArgumentException('Lock owner is ' . strlen($this->owner) . ' bytes. Maximum is ' . DatabaseStore::MYSQL_IDENTIFIER_BYTES . '.');
            }
        }

        // Every SQLite write takes the database-wide write lock, even an insert that ignores the existing key or an
        // update that matches nothing, so a live lock held by another owner is refused with a read instead.
        if ($grammar instanceof SQLiteGrammar) {
            $owner = $connection->table($this->table)
                ->useWritePdo()
                ->where('key', $this->name)
                ->where('expiration', '>', $this->currentTime())
                ->value('owner');

            if ($owner !== null && $owner !== $this->owner) {
                return false;
            }
        }

        if ($this->lottery !== null && count($this->lottery) === 2 && random_int(1, $this->lottery[1]) <= $this->lottery[0]) {
            $this->pruneExpiredLocks();
        }

        $record = [
            'key' => $this->name,
            'owner' => $this->owner,
            'expiration' => $this->expiresAt(),
        ];

        $acquired = $connection->table($this->table)->insertOrIgnore($record) > 0;

        if (! $acquired) {
            $updated = $connection->table($this->table)
                ->where('key', $this->name)
                ->where(fn (Builder $query): Builder => $query->where('owner', $this->owner)
                    ->orWhere('expiration', '<=', $this->currentTime()))
                ->update([
                    'owner' => $this->owner,
                    'expiration' => $this->expiresAt(),
                ]);

            $acquired = $updated >= 1 || $this->ownsLockAfterUnchangedUpdate($connection);
        }

        return $acquired;
    }

    /**
     * Release the lock.
     *
     * @throws Throwable
     */
    public function release(): bool
    {
        $connection = $this->connection();

        try {
            return $connection->table($this->table)
                ->where('key', $this->name)
                ->where('owner', $this->owner)
                ->delete() > 0;
        } catch (Throwable $e) {
            // Inside a transaction the error may have aborted the transaction, so the caller must see it.
            if ($this->causedByConcurrencyError($e) && $connection->transactionLevel() === 0) {
                return true;
            }

            throw $e;
        }
    }

    /**
     * Releases this lock in disregard of ownership.
     */
    public function forceRelease(): void
    {
        $this->connection()->table($this->table)
            ->where('key', $this->name)
            ->delete();
    }

    /**
     * Delete locks that are past expiration.
     *
     * @throws Throwable
     */
    public function pruneExpiredLocks(): void
    {
        $connection = $this->connection();

        try {
            $connection->table($this->table)
                ->where('expiration', '<=', $this->currentTime())
                ->delete();
        } catch (Throwable $e) {
            // Inside a transaction the error may have aborted the transaction, so the caller must see it.
            if (! $this->causedByConcurrencyError($e) || $connection->transactionLevel() > 0) {
                throw $e;
            }
        }
    }

    /**
     * Return the owner value written into the driver for this lock.
     */
    protected function getCurrentOwner(): ?string
    {
        return $this->connection()->table($this->table)
            ->useWritePdo()
            ->where('key', $this->name)
            ->where('expiration', '>', $this->currentTime())
            ->first()
            ?->owner;
    }

    /**
     * Determine whether this owner holds the live lock after an update that changed no row.
     *
     * MySQL and MariaDB count only changed rows, so an owner writing the
     * expiration its lock already has, such as within the second it was
     * acquired, updates none. Other drivers count matched rows, so their
     * zero means the lock is not this owner's.
     */
    protected function ownsLockAfterUnchangedUpdate(ConnectionInterface $connection): bool
    {
        if (! $connection->getQueryGrammar() instanceof MySqlGrammar) {
            return false;
        }

        // A locking read on the writer cannot confirm ownership from an older snapshot;
        // MariaDB snapshot isolation may instead report a concurrency error, which must propagate.
        return $connection->table($this->table)
            ->sharedLock()
            ->where('key', $this->name)
            ->where('owner', $this->owner)
            ->where('expiration', '>', $this->currentTime())
            ->exists();
    }

    /**
     * Get the UNIX timestamp indicating when the lock should expire.
     */
    protected function expiresAt(?int $seconds = null): int
    {
        $seconds ??= $this->seconds;

        $lockTimeout = $seconds > 0 ? $seconds : $this->defaultTimeoutInSeconds;

        return $this->availableAt($lockTimeout);
    }

    /**
     * Refresh the lock's TTL if still owned by this process.
     *
     * A zero-second lock uses the default timeout so a crash cannot leave
     * an unreclaimable row. refresh(null) reapplies that timeout.
     *
     * @throws InvalidArgumentException If an explicit non-positive TTL is provided
     */
    public function refresh(?int $seconds = null): bool
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Refresh requires a positive TTL.');
        }

        $connection = $this->connection();

        $updated = $connection->table($this->table)
            ->where('key', $this->name)
            ->where('owner', $this->owner)
            ->where('expiration', '>', $this->currentTime())
            ->update([
                'expiration' => $this->expiresAt($seconds),
            ]);

        return $updated >= 1 || $this->ownsLockAfterUnchangedUpdate($connection);
    }

    /**
     * Get the number of seconds until the lock expires.
     */
    public function getRemainingLifetime(): ?float
    {
        $now = $this->currentTime();

        $lock = $this->connection()->table($this->table)
            ->useWritePdo()
            ->where('key', $this->name)
            ->where('expiration', '>', $now)
            ->first();

        if ($lock === null) {
            return null;
        }

        return (float) ($lock->expiration - $now);
    }

    /**
     * Get the name of the database connection being used to manage the lock.
     */
    public function getConnectionName(): ?string
    {
        return $this->connection()->getName();
    }
}
