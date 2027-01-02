<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Closure;
use Generator;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\Grammars\Grammar as QueryGrammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Throwable;
use UnitEnum;

interface ConnectionInterface
{
    /**
     * Begin a fluent query against a database table.
     *
     * @param Closure|Builder|EloquentBuilder<*>|Relation<*, *, *>|Expression|UnitEnum|string $table
     */
    public function table(Closure|Builder|EloquentBuilder|Relation|Expression|UnitEnum|string $table, ?string $as = null): Builder;

    /**
     * Get a new query builder instance.
     */
    public function query(): Builder;

    /**
     * Get a new raw query expression.
     */
    public function raw(string|int|float $value): Expression;

    /**
     * Escape a value for safe SQL embedding.
     */
    public function escape(mixed $value, bool $binary = false): string;

    /**
     * Run a select statement and return a single result.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed;

    /**
     * Run a select statement and return the first column of the first row.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws MultipleColumnsSelectedException
     */
    public function scalar(string $query, array $bindings = [], bool $useReadPdo = true): mixed;

    /**
     * Run a select statement against the database.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     * @return array<array-key, mixed>
     */
    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array;

    /**
     * Run a select statement against the database and return a generator.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     * @return Generator<int, mixed>
     */
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator;

    /**
     * Run an insert statement against the database.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function insert(string $query, array $bindings = []): bool;

    /**
     * Get the last insert ID.
     */
    public function getLastInsertId(?string $sequence = null): int|string;

    /**
     * Run an update statement against the database.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function update(string $query, array $bindings = []): int;

    /**
     * Run a delete statement against the database.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function delete(string $query, array $bindings = []): int;

    /**
     * Execute an SQL statement and return the boolean result.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function statement(string $query, array $bindings = []): bool;

    /**
     * Run an SQL statement and get the number of rows affected.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function affectingStatement(string $query, array $bindings = []): int;

    /**
     * Run a raw, unprepared query against the connection.
     */
    public function unprepared(string $query): bool;

    /**
     * Prepare the query bindings for execution.
     *
     * @param array<array-key, mixed> $bindings
     * @return array<array-key, mixed>
     */
    public function prepareBindings(array $bindings): array;

    /**
     * Execute a Closure within a transaction.
     *
     * @template TReturn
     *
     * @param Closure(static): TReturn $callback
     * @return TReturn
     *
     * @throws Throwable
     */
    public function transaction(Closure $callback, int $attempts = 1): mixed;

    /**
     * Start a new database transaction.
     */
    public function beginTransaction(): void;

    /**
     * Commit the active database transaction.
     */
    public function commit(): void;

    /**
     * Rollback the active database transaction.
     */
    public function rollBack(?int $toLevel = null): void;

    /**
     * Get the number of active transactions.
     *
     * @phpstan-impure
     */
    public function transactionLevel(): int;

    /**
     * Determine whether the connection has an active physical transaction.
     *
     * @phpstan-impure
     */
    public function inTransaction(): bool;

    /**
     * Determine whether this connection has a transaction that delays after-commit callbacks.
     *
     * @phpstan-impure
     */
    public function hasApplicableTransaction(): bool;

    /**
     * Execute the callback after a transaction commits.
     */
    public function afterCommit(callable $callback): void;

    /**
     * Execute the callback after commit, or immediately when no transaction exists.
     */
    public function afterCommitOrNow(callable $callback): void;

    /**
     * Execute the callback after a transaction rolls back.
     */
    public function afterRollBack(callable $callback): void;

    /**
     * Execute the given callback in "dry run" mode.
     *
     * @param Closure(static): mixed $callback
     * @return list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}>
     */
    public function pretend(Closure $callback): array;

    /**
     * Get the name of the connected database.
     */
    public function getDatabaseName(): string;

    /**
     * Get the connection name.
     */
    public function getName(): ?string;

    /**
     * Get the database connection with its read / write type.
     */
    public function getNameWithReadWriteType(): ?string;

    /**
     * Get the connection name to retain when subsequent operations may write.
     */
    public function getWritableName(): ?string;

    /**
     * Whether this connection can route reads separately from writes.
     */
    public function hasReadEndpoint(): bool;

    /**
     * @template TReturn
     * @param Closure($this): TReturn $callback
     * @return TReturn
     */
    public function usingReadPdo(Closure $callback): mixed;

    /**
     * Get the database driver name (e.g. "mysql", "pgsql", "sqlite").
     */
    public function getDriverName(): string;

    /**
     * Get a human-readable name for the database driver.
     */
    public function getDriverTitle(): string;

    /**
     * Get the number of open connections to the database.
     */
    public function threadCount(): ?int;

    /**
     * Run a callback without the table prefix on the connection.
     *
     * @template TReturn
     *
     * @param Closure($this): TReturn $callback
     * @return TReturn
     */
    public function withoutTablePrefix(Closure $callback): mixed;

    /**
     * Retain the physical database session for the duration of the callback.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public function withPinnedSession(Closure $callback, bool $reconnect = true): mixed;

    /**
     * Get a schema builder instance for the connection.
     */
    public function getSchemaBuilder(): SchemaBuilder;

    /**
     * Get the query grammar used by the connection.
     */
    public function getQueryGrammar(): QueryGrammar;

    /**
     * Get the query post processor used by the connection.
     */
    public function getPostProcessor(): Processor;

    /**
     * Get the table prefix for the connection.
     */
    public function getTablePrefix(): string;

    /**
     * Get the database server version.
     */
    public function getServerVersion(): string;

    /**
     * Get an option from the configuration options.
     *
     * @return ($option is null ? array<string, mixed> : mixed)
     */
    public function getConfig(?string $option = null): mixed;

    /**
     * Run a select statement against the database using the write connection.
     *
     * @param array<array-key, mixed> $bindings
     * @return array<array-key, mixed>
     */
    public function selectFromWriteConnection(string $query, array $bindings = []): array;

    /**
     * Indicate if any records have been modified.
     */
    public function recordsHaveBeenModified(bool $value = true): void;

    /**
     * Disconnect from the underlying driver resources.
     */
    public function disconnect(): void;
}
