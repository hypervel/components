<?php

declare(strict_types=1);

namespace Hypervel\Database;

use DateTimeInterface;
use Exception;
use Hypervel\Database\Query\Grammars\PostgresGrammar;
use Hypervel\Database\Query\Processors\PostgresProcessor;
use Hypervel\Database\Schema\Grammars\PostgresGrammar as PostgresSchemaGrammar;
use Hypervel\Database\Schema\PostgresBuilder;
use Hypervel\Database\Schema\PostgresSchemaState;
use Hypervel\Filesystem\Filesystem;
use InvalidArgumentException;
use Override;
use PDO;
use PDOStatement;
use RuntimeException;
use Stringable;

use function array_map;
use function array_values;
use function bin2hex;
use function explode;
use function is_bool;
use function is_null;
use function is_string;
use function json_encode;
use function preg_match;
use function str_contains;
use function version_compare;

class PostgresConnection extends PdoConnection
{
    /**
     * Get a human-readable name for the given connection driver.
     */
    public function getDriverTitle(): string
    {
        return 'PostgreSQL';
    }

    /**
     * Get the default database driver name.
     */
    protected function getDefaultDriverName(): string
    {
        return 'pgsql';
    }

    /**
     * Escape a binary value for safe SQL embedding.
     */
    protected function escapeBinary(string $value): string
    {
        $hex = bin2hex($value);

        return "'\\x{$hex}'::bytea";
    }

    /**
     * Escape a bool value for safe SQL embedding.
     */
    protected function escapeBool(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    /**
     * Prepare the query bindings for execution.
     */
    public function prepareBindings(array $bindings): array
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = $value->format($format ??= $this->getQueryGrammar()->getDateFormat());
            } elseif (is_bool($value)) {
                $bindings[$key] = ($emulated ??= $this->usesEmulatedPrepares())
                    ? ($value ? 'true' : 'false')
                    : (int) $value;
            }
        }

        return $bindings;
    }

    #[Override]
    public function bindValues(PDOStatement $statement, array $bindings): void
    {
        // @TODO Remove when minimum PHP and Swoole versions both reject NUL in PDO_PGSQL text bindings (php/php-src#24238).
        foreach ($bindings as $key => $value) {
            if ($value instanceof Stringable && ! $value instanceof BinaryParameter) {
                $bindings[$key] = $value = (string) $value;
            }

            if (is_string($value) && str_contains($value, "\0")) {
                throw new InvalidArgumentException('PostgreSQL text cannot contain NUL bytes. Use BinaryParameter for binary data.');
            }
        }

        parent::bindValues($statement, $bindings);
    }

    /**
     * Determine if the active PDO configuration uses emulated prepares.
     */
    protected function usesEmulatedPrepares(): bool
    {
        $config = $this->latestReadWriteTypeUsed() === 'read'
            && $this->readConnectionConfig !== []
                ? $this->readConnectionConfig
                : $this->config;

        // The PDO option, then the named setting, then the framework's default. A connector that changes
        // the mode only through its own default options cannot be seen from here.
        return (bool) ($config['options'][PDO::ATTR_EMULATE_PREPARES] ?? $config['emulate_prepares'] ?? false);
    }

    /**
     * Determine if the given database exception was caused by a unique constraint violation.
     */
    protected function isUniqueConstraintError(Exception $exception): bool
    {
        return $exception->getCode() === '23505';
    }

    /**
     * Extract the index and columns that caused a unique constraint violation.
     *
     * @return array{index: null|string, columns: list<string>}
     */
    protected function parseUniqueConstraintViolation(Exception $exception): array
    {
        [$index, $columns] = [null, []];

        if (preg_match('#unique constraint "([^"]+)"#i', $message = $exception->getMessage(), $matches)) {
            $index = $matches[1];
        }

        if (preg_match('#Key \(([^)]+)\)=#i', $message, $matches)) {
            $columns = array_map(trim(...), explode(',', $matches[1]));
        }

        return ['columns' => $columns, 'index' => $index];
    }

    #[Override]
    public function supportsSkipLocked(): bool
    {
        return true;
    }

    /**
     * Resolve the maximum number of bindings supported by one statement.
     */
    protected function resolveMaxBindings(): int
    {
        return 65_535;
    }

    /**
     * Get the ID of the last committed transaction.
     */
    public function getLastCommitId(): string
    {
        // pg_current_wal_lsn() can precede an acknowledged asynchronous commit. The insert position covers it;
        // at a page boundary it points past the next page header, which a replica passes with the next WAL record.
        return $this->usingWritePdo(fn () => $this->scalar('select pg_current_wal_insert_lsn()'));
    }

    /**
     * Calculate the commit ID for a set of commit IDs that includes all of them.
     *
     * @param string[] $values
     *
     * @throws RuntimeException
     */
    public function mergeCommitIds(array $values): string
    {
        if ($values === []) {
            throw new RuntimeException("The list of commit IDs can't be empty.");
        }

        // LSNs are linear, so the newest one includes all older ones...
        return $this->scalar('select value::pg_lsn from json_array_elements_text(?) order by 1 desc limit 1', [json_encode(array_values($values))]);
    }

    /**
     * Determine if the given commit ID has been applied.
     *
     * @throws RuntimeException
     */
    public function hasCommitId(string $value, int $wait = 0): bool
    {
        if ($wait > 0) {
            // Check the server that runs the wait; getServerVersion() would also contact the primary.
            if (version_compare($this->getPdoForSelect()->getAttribute(PDO::ATTR_SERVER_VERSION), '19', '<')) {
                throw new RuntimeException('The PostgreSQL version does not support waiting for a commit ID. PostgreSQL 19 or newer is required.');
            }

            $status = $this->scalar("wait for lsn {$this->escapeString($value)} with (timeout {$this->escapeString("{$wait}s")}, no_throw)");

            // A primary can't wait for its own LSNs, so fall back to the immediate check...
            if ($status !== 'not in recovery') {
                return $status === 'success';
            }
        }

        return (bool) $this->scalar('select case when pg_is_in_recovery() then pg_last_wal_replay_lsn() else pg_current_wal_insert_lsn() end >= ?::pg_lsn', [$value]);
    }

    /**
     * Get the default query grammar instance.
     */
    protected function getDefaultQueryGrammar(): PostgresGrammar
    {
        return new PostgresGrammar($this);
    }

    /**
     * Get a schema builder instance for the connection.
     */
    public function getSchemaBuilder(): PostgresBuilder
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new PostgresBuilder($this);
    }

    /**
     * Get the default schema grammar instance.
     */
    protected function getDefaultSchemaGrammar(): PostgresSchemaGrammar
    {
        return new PostgresSchemaGrammar($this);
    }

    /**
     * Get the schema state for the connection.
     */
    #[Override]
    public function getSchemaState(?Filesystem $files = null, ?callable $processFactory = null): PostgresSchemaState
    {
        return new PostgresSchemaState($this, $files, $processFactory);
    }

    /**
     * Get the default post processor instance.
     */
    protected function getDefaultPostProcessor(): PostgresProcessor
    {
        // Shared by every connection, as in Connection::getDefaultPostProcessor().
        static $processor = new PostgresProcessor;

        return $processor;
    }
}
