<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\DetectsConcurrencyErrors;
use Hypervel\Database\Query\Builder;
use Hypervel\RateLimiter\Concerns\CalculatesRateLimits;
use Hypervel\RateLimiter\Contracts\PrunableStore;
use Hypervel\RateLimiter\Contracts\Store;
use InvalidArgumentException;
use LogicException;
use Throwable;
use UnexpectedValueException;

use function array_column;
use function array_fill;
use function array_unique;
use function array_values;
use function count;
use function end;
use function implode;
use function is_int;
use function is_string;
use function max;
use function preg_match;
use function rtrim;
use function sort;
use function sprintf;
use function strcasecmp;

class DatabaseStore implements PrunableStore, Store
{
    use CalculatesRateLimits;
    use DetectsConcurrencyErrors;

    protected const int MAX_PRUNE_CHUNK_SIZE = 10_000;

    /**
     * Create a new database rate limiter store.
     */
    public function __construct(
        protected ConnectionResolverInterface $connections,
        protected ?string $connectionName,
        protected string $table,
    ) {
        ConnectionName::requireWritable($connectionName);
    }

    private function connection(): ConnectionInterface
    {
        return $this->connections->connection(
            $this->connectionName ?? ConnectionName::requireWritable($this->connections->getDefaultConnection())
        );
    }

    /**
     * Atomically consume capacity from an admission policy.
     */
    public function consume(string $key, AdmissionPolicy $policy): LimitResult
    {
        $connection = $this->connection();
        $this->ensureCanMutate($connection);

        return $this->mutateState($connection, $key, fn (
            int $now,
            int &$value,
            int &$secondaryValue,
            int &$expiresAt,
        ): LimitResult => $this->calculateConsume($policy, $now, $value, $secondaryValue, $expiresAt));
    }

    /**
     * Consume all policies together, leaving capacity unchanged on denial.
     */
    public function consumeMany(array $policies): array
    {
        if ($policies === []) {
            return [];
        }

        $connection = $this->connection();
        $this->ensureCanMutate($connection);
        $keys = array_values(array_unique(array_column($policies, 'key')));
        sort($keys, SORT_STRING);
        $driver = $connection->getDriverName();
        $clock = $this->clockExpression($driver);

        if ($clock !== null) {
            [$now, $stored] = $this->readStates($connection, $clock, $keys);
            $states = [];

            foreach ($keys as $key) {
                $states[$key] = $stored[$key] ?? [0, 0, 0];
            }

            $results = $this->calculateMany($policies, $now, $states);

            if (end($results)->denied() || $this->compareAndSetStates($connection, $driver, $keys, $stored, $states)) {
                return $results;
            }
        }

        $results = $connection->transaction(function (ConnectionInterface $connection) use ($keys, $policies): ?array {
            $states = [];

            // Acquire locks in key order even when callers list policies differently.
            foreach ($keys as $key) {
                $state = $this->stateForUpdate($connection, $key);

                if ($state === null) {
                    return null;
                }

                $states[$key] = $state;
            }

            return $this->consumeStates($connection, $policies, $states);
        }, attempts: 3);

        if ($results !== null) {
            return $results;
        }

        // Release missing-row gap locks before initialization, as for scalar consumes.
        // Initialize every key inside the transaction so clear/prune cannot remove it.
        return $connection->transaction(function (ConnectionInterface $connection) use ($keys, $policies): array {
            $states = [];

            foreach ($keys as $key) {
                $states[$key] = $this->initializeStateRowForUpdate($connection, $key);
            }

            return $this->consumeStates($connection, $policies, $states);
        }, attempts: 3);
    }

    /**
     * Calculate a locked group and persist its accepted state.
     *
     * @param non-empty-list<array{key: string, policy: AdmissionPolicy}> $policies
     * @param array<string, array{int, int, int}> $states
     * @return non-empty-list<LimitResult>
     */
    protected function consumeStates(ConnectionInterface $connection, array $policies, array $states): array
    {
        $results = $this->calculateMany($policies, $this->currentDatabaseTimeInMicroseconds($connection), $states);

        if (end($results)->allowed()) {
            foreach ($states as $key => $values) {
                $this->writeState($connection, (string) $key, ...$values);
            }
        }

        return $results;
    }

    /**
     * Atomically extend a cooldown block.
     */
    public function block(string $key, int $durationMicroseconds): CooldownResult
    {
        $connection = $this->connection();
        $this->ensureCanMutate($connection);

        return $this->mutateState($connection, $key, fn (
            int $now,
            int &$value,
            int &$secondaryValue,
            int &$expiresAt,
        ): CooldownResult => $this->calculateCooldownBlock($durationMicroseconds, $now, $value, $secondaryValue, $expiresAt));
    }

    /**
     * Inspect a policy without mutating its state.
     */
    public function inspect(
        string $key,
        AdmissionPolicy|Backoff|Cooldown $policy,
    ): LimitResult|BackoffResult|CooldownResult {
        $connection = $this->connection();
        $clock = $this->clockExpression($connection->getDriverName());

        if ($clock === null) {
            $row = $connection->table($this->table)
                ->useWritePdo()
                ->where('key', $key)
                ->first();
            $now = $this->currentDatabaseTimeInMicroseconds($connection);
            $state = $row === null ? null : $this->stateFromRow($row);
        } else {
            [$now, $states] = $this->readStates($connection, $clock, [$key]);
            $state = $states[$key] ?? null;
        }

        return $this->calculateInspection($policy, $now, ...($state ?? [0, 0, 0]));
    }

    /**
     * Record a failure against a backoff policy.
     */
    public function recordFailure(string $key, Backoff $backoff): BackoffResult
    {
        $connection = $this->connection();
        $this->ensureCanMutate($connection);

        return $this->mutateState($connection, $key, fn (
            int $now,
            int &$value,
            int &$secondaryValue,
            int &$expiresAt,
        ): BackoffResult => $this->calculateFailure($backoff, $now, $value, $secondaryValue, $expiresAt));
    }

    /**
     * Clear the state for a physical limiter key.
     */
    public function clear(string $key): bool
    {
        $connection = $this->connection();
        $this->ensureCanMutate($connection);

        // Replaying a delete after a lost reply could clear a new charge for the same key.
        return $connection->withPinnedSession(
            fn (): bool => $connection->table($this->table)->where('key', $key)->delete() > 0,
            reconnect: false,
        );
    }

    /**
     * Prune expired state in bounded batches.
     */
    public function pruneExpired(int $chunkSize = 1000): int
    {
        if ($chunkSize < 1 || $chunkSize > self::MAX_PRUNE_CHUNK_SIZE) {
            throw new InvalidArgumentException(sprintf(
                'The rate limiter prune chunk size must be between 1 and %d.',
                self::MAX_PRUNE_CHUNK_SIZE,
            ));
        }

        $connection = $this->connection();
        $this->ensureCanMutate($connection);
        $cutoff = $this->currentDatabaseTimeInMicroseconds($connection);
        $pruned = 0;

        do {
            $keys = [];

            foreach ($connection->table($this->table)
                ->useWritePdo()
                ->where('expires_at', '<=', $cutoff)
                ->limit($chunkSize)
                ->pluck('key') as $key) {
                if (! is_string($key)) {
                    throw new UnexpectedValueException('The stored database rate limiter key is invalid.');
                }

                $keys[] = $key;
            }

            if ($keys === []) {
                break;
            }

            $pruned += $connection->withPinnedSession(
                fn (): int => $connection->table($this->table)
                    ->whereIn('key', $keys)
                    ->where('expires_at', '<=', $cutoff)
                    ->delete(),
                reconnect: false,
            );
        } while (count($keys) === $chunkSize);

        return $pruned;
    }

    /**
     * Mutate the state of a physical limiter key.
     *
     * The decision is made from the committed row and written only if the row is still as it was read.
     * When another request changes it first, the mutation runs again under a row lock.
     *
     * @template TResult of BackoffResult|CooldownResult|LimitResult
     * @param Closure(int, int, int, int): TResult $callback
     * @return TResult
     */
    protected function mutateState(
        ConnectionInterface $connection,
        string $key,
        Closure $callback,
    ): BackoffResult|CooldownResult|LimitResult {
        $driver = $connection->getDriverName();
        $clock = $this->clockExpression($driver);

        if ($clock !== null) {
            [$now, $states] = $this->readStates($connection, $clock, [$key]);
            $stored = $states[$key] ?? null;
            [$value, $secondaryValue, $expiresAt] = $stored ?? [0, 0, 0];
            $result = $callback($now, $value, $secondaryValue, $expiresAt);
            $state = [$value, $secondaryValue, $expiresAt];

            if (! $this->shouldWriteState($result, $stored ?? [0, 0, 0], $state)
                || $this->writeSingleState($connection, $driver, $key, $stored, $state)) {
                return $result;
            }
        }

        $mutate = function (ConnectionInterface $connection, int $value, int $secondaryValue, int $expiresAt) use ($key, $callback): BackoffResult|CooldownResult|LimitResult {
            $stored = [$value, $secondaryValue, $expiresAt];
            $result = $callback(
                $this->currentDatabaseTimeInMicroseconds($connection),
                $value,
                $secondaryValue,
                $expiresAt,
            );

            if ($this->shouldWriteState($result, $stored, [$value, $secondaryValue, $expiresAt])) {
                $this->writeState($connection, $key, $value, $secondaryValue, $expiresAt);
            }

            return $result;
        };

        $result = $connection->transaction(function (ConnectionInterface $connection) use ($key, $mutate): BackoffResult|CooldownResult|LimitResult|null {
            $stored = $this->stateForUpdate($connection, $key);

            return $stored === null ? null : $mutate($connection, ...$stored);
        }, attempts: 3);

        if ($result !== null) {
            return $result;
        }

        // End the missing-row transaction so InnoDB releases its gap lock before
        // initialization. PostgreSQL shares this path so every non-SQLite driver
        // uses the same initialization order.
        return $connection->transaction(
            fn (ConnectionInterface $connection): BackoffResult|CooldownResult|LimitResult => $mutate(
                $connection,
                ...$this->initializeStateRowForUpdate($connection, $key),
            ),
            attempts: 3,
        );
    }

    /**
     * Determine whether a decision left state that has to be stored.
     *
     * @param array{int, int, int} $stored
     * @param array{int, int, int} $state
     */
    protected function shouldWriteState(
        BackoffResult|CooldownResult|LimitResult $result,
        array $stored,
        array $state,
    ): bool {
        return $state !== $stored && ! ($result instanceof LimitResult && $result->denied());
    }

    /**
     * Read the stored state of the given keys and the database clock in one statement, without a lock.
     *
     * @param list<string> $keys
     * @return array{int, array<string, array{int, int, int}>}
     */
    protected function readStates(ConnectionInterface $connection, string $clock, array $keys): array
    {
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable($this->table);
        $key = 'rate_limiter_state.' . $grammar->wrap('key');

        // The one-row derived table returns the clock even when no key is stored.
        $rows = $connection->select(
            "select {$key}, rate_limiter_state.value, rate_limiter_state.secondary_value, rate_limiter_state.expires_at, {$clock} as database_time"
                . " from (select 1) as rate_limiter_clock left join {$table} as rate_limiter_state on {$key} in ("
                . implode(', ', array_fill(0, count($keys), '?')) . ')',
            $keys,
            useReadPdo: false,
        );
        $now = 0;
        $states = [];

        foreach ($rows as $row) {
            $now = max($now, $this->integerValue($row->database_time ?? null, 'current_time'));

            if ($row->key !== null) {
                // PostgreSQL pads a char column to its full width when reading it.
                $states[rtrim($row->key, ' ')] = $this->stateFromRow($row);
            }
        }

        return [$this->databaseTime($now), $states];
    }

    /**
     * Store a single key's state without automatic retries.
     *
     * A replay after a lost reply would look like a competing write and charge the key again.
     *
     * @param null|array{int, int, int} $stored
     * @param array{int, int, int} $state
     */
    private function writeSingleState(ConnectionInterface $connection, string $driver, string $key, ?array $stored, array $state): bool
    {
        try {
            return $connection->withPinnedSession(
                fn (): bool => $this->compareAndSetState($connection, $driver, $key, $stored, $state),
                reconnect: false,
            );
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception)
                && $this->causedByConcurrencyError($exception)
                && $connection->transactionLevel() === 0
            ) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * Store state for a key only if its row is still as it was read.
     *
     * @param null|array{int, int, int} $stored the state read earlier, or null when no row existed
     * @param array{int, int, int} $state
     */
    protected function compareAndSetState(
        ConnectionInterface $connection,
        string $driver,
        string $key,
        ?array $stored,
        array $state,
    ): bool {
        $values = [
            'value' => $state[0],
            'secondary_value' => $state[1],
            'expires_at' => $state[2],
        ];

        if ($stored === null) {
            return $connection->table($this->table)->insertOrIgnore(['key' => $key, ...$values]) === 1;
        }

        $unchanged = static fn (Builder $query): Builder => $query
            ->where('key', $key)
            ->where('value', $stored[0])
            ->where('secondary_value', $stored[1])
            ->where('expires_at', $stored[2]);
        $query = $connection->table($this->table);

        // A plain update that loses on PostgreSQL waits for the winner, then logs and flushes
        // a lock on the new row version before finding it changed. Skipping a locked row avoids both.
        $query = $driver === 'pgsql'
            ? $query->whereIn('key', fn (Builder $locked): Builder => $unchanged(
                $locked->select('key')->from($this->table)
            )->lockForUpdate()->skipLocked())
            : $unchanged($query);

        return $query->update($values) === 1;
    }

    /**
     * Store the state of a group only if every row is still as it was read.
     *
     * @param list<string> $keys in the order locks are taken
     * @param array<string, array{int, int, int}> $stored
     * @param array<string, array{int, int, int}> $states
     */
    protected function compareAndSetStates(
        ConnectionInterface $connection,
        string $driver,
        array $keys,
        array $stored,
        array $states,
    ): bool {
        if (count($keys) === 1) {
            return $this->writeSingleState($connection, $driver, $keys[0], $stored[$keys[0]] ?? null, $states[$keys[0]]);
        }

        $connection->beginTransaction();
        $written = true;
        $committing = false;

        try {
            foreach ($keys as $key) {
                if (! $this->compareAndSetState($connection, $driver, $key, $stored[$key] ?? null, $states[$key])) {
                    $written = false;

                    break;
                }
            }

            if ($written) {
                $committing = true;
                $connection->commit();
            }
        } catch (Throwable $exception) {
            try {
                $connection->rollBack();
            } catch (Throwable $cleanup) {
                throw Coroutine::preferCancellation($exception, $cleanup);
            }

            if (! $committing
                && ! Coroutine::causedByCancellation($exception)
                && $this->causedByConcurrencyError($exception)
                && $connection->transactionLevel() === 0
            ) {
                return false;
            }

            throw $exception;
        }

        if (! $written) {
            $connection->rollBack();
        }

        return $written;
    }

    /**
     * Return an empty state row for a physical limiter key.
     *
     * @return array{key: string, value: int, secondary_value: int, expires_at: int}
     */
    protected function emptyStateRow(string $key): array
    {
        return [
            'key' => $key,
            'value' => 0,
            'secondary_value' => 0,
            'expires_at' => 0,
        ];
    }

    /**
     * Insert an empty state row if the key does not exist.
     */
    protected function insertStateRow(ConnectionInterface $connection, string $key): void
    {
        $connection->table($this->table)->insertOrIgnore($this->emptyStateRow($key));
    }

    /**
     * Initialize and lock state for a missing non-SQLite physical limiter key.
     *
     * @return array{int, int, int}
     */
    protected function initializeStateRowForUpdate(ConnectionInterface $connection, string $key): array
    {
        $connection->table($this->table)->upsert(
            $this->emptyStateRow($key),
            'key',
            ['key' => $key],
        );

        $state = $this->findStateForUpdate($connection, $key);

        // The upsert created or exclusively locked the row, so a concurrent clear or
        // prune cannot remove it before this transaction's locking read.
        if ($state === null) {
            throw new UnexpectedValueException('The database rate limiter state row could not be read after insertion.');
        }

        return $state;
    }

    /**
     * Lock and read state, initializing SQLite state under its writer lock.
     *
     * @return null|array{int, int, int}
     */
    protected function stateForUpdate(ConnectionInterface $connection, string $key): ?array
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return $this->findStateForUpdate($connection, $key);
        }

        // SQLite ignores FOR UPDATE, so writing first acquires its database writer lock.
        $this->insertStateRow($connection, $key);
        $state = $this->findStateForUpdate($connection, $key);

        if ($state === null) {
            throw new UnexpectedValueException('The database rate limiter state row could not be read after insertion.');
        }

        return $state;
    }

    /**
     * Find and lock numeric state for a physical limiter key.
     *
     * @return null|array{int, int, int}
     */
    protected function findStateForUpdate(ConnectionInterface $connection, string $key): ?array
    {
        $row = $connection->table($this->table)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->stateFromRow($row);
    }

    /**
     * Get and validate numeric state from a database row.
     *
     * @return array{int, int, int}
     */
    protected function stateFromRow(object $row): array
    {
        return [
            $this->integerValue($row->value ?? null, 'value'),
            $this->integerValue($row->secondary_value ?? null, 'secondary_value'),
            $this->integerValue($row->expires_at ?? null, 'expires_at'),
        ];
    }

    /**
     * Write numeric state for a physical limiter key.
     */
    protected function writeState(
        ConnectionInterface $connection,
        string $key,
        int $value,
        int $secondaryValue,
        int $expiresAt,
    ): void {
        $connection->table($this->table)
            ->where('key', $key)
            ->update([
                'value' => $value,
                'secondary_value' => $secondaryValue,
                'expires_at' => $expiresAt,
            ]);
    }

    /**
     * Ensure the connection can safely mutate limiter state.
     */
    protected function ensureCanMutate(ConnectionInterface $connection): void
    {
        if ($connection->transactionLevel() > 0) {
            throw new LogicException(
                'Database rate limiter mutations cannot run inside an active transaction on the selected connection. '
                . 'Configure a dedicated rate limiter connection or call the limiter outside the transaction.'
            );
        }

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $isolationLevel = $connection->getConfig('isolation_level');

        // At stronger isolation levels, PostgreSQL can abort a locking read after a
        // concurrent update commits, exhausting the limiter's transaction attempts.
        if ($isolationLevel !== null
            && (! is_string($isolationLevel) || strcasecmp($isolationLevel, 'read committed') !== 0)) {
            $connectionName = $connection->getName() ?? $this->connectionName ?? 'default';

            throw new InvalidArgumentException(
                "PostgreSQL database rate limiter connection [{$connectionName}] must use READ COMMITTED transaction isolation."
            );
        }
    }

    /**
     * Get the authoritative current time in epoch microseconds.
     */
    private function currentDatabaseTimeInMicroseconds(ConnectionInterface $connection): int
    {
        $clock = $this->clockExpression($connection->getDriverName());

        return $this->databaseTime($clock === null
            ? $this->currentTimeInMicroseconds()
            : $connection->scalar('SELECT ' . $clock, useReadPdo: false));
    }

    /**
     * Get the SQL expression for the server's current time in epoch microseconds.
     *
     * SQLite has no server clock and returns null.
     */
    private function clockExpression(string $driver): ?string
    {
        return match ($driver) {
            // SYSDATE() is read when the row is, so it is never behind the clock of the request that wrote the row.
            'mysql', 'mariadb' => 'FLOOR(UNIX_TIMESTAMP(SYSDATE(6)) * 1000000)',
            'pgsql' => 'FLOOR(EXTRACT(EPOCH FROM clock_timestamp()) * 1000000)::bigint',
            'sqlite' => null,
            default => throw new InvalidArgumentException(sprintf(
                'Database driver [%s] is not supported by the rate limiter.',
                $driver,
            )),
        };
    }

    /**
     * Validate a current time read from the database.
     */
    private function databaseTime(mixed $value): int
    {
        $timestamp = $this->integerValue($value, 'current_time');

        if ($timestamp <= 0) {
            throw new UnexpectedValueException('The database rate limiter clock returned an invalid timestamp.');
        }

        return $timestamp;
    }

    /**
     * Normalize an exact non-negative integer returned by a database driver.
     */
    private function integerValue(mixed $value, string $column): int
    {
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1) {
            $integer = (int) $value;

            if ((string) $integer !== $value) {
                throw new UnexpectedValueException(
                    "The stored database rate limiter [{$column}] value is invalid."
                );
            }

            $value = $integer;
        }

        if (! is_int($value) || $value < 0 || $value > AdmissionPolicy::MAX_INTEGER) {
            throw new UnexpectedValueException(
                "The stored database rate limiter [{$column}] value is invalid."
            );
        }

        return $value;
    }
}
