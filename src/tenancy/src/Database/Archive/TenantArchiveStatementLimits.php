<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\PdoConnection;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use PDO;
use WeakMap;

use function array_values;
use function count;
use function intdiv;
use function is_bool;
use function is_int;
use function is_string;
use function max;
use function strlen;

/**
 * Size converted statements within one delivery. A new writer session
 * can have a different packet limit even on the same logical connection.
 *
 * @internal
 */
class TenantArchiveStatementLimits implements Transient
{
    /** @var WeakMap<PDO, int> */
    private WeakMap $packets;

    /**
     * Read the packet limit from the session that will execute the statement.
     */
    public function packetLimit(MySqlConnection $connection): int
    {
        $this->packets ??= new WeakMap;

        return $this->packets[$connection->getPdo()] ??= (int) $connection->scalar(
            'select @@SESSION.max_allowed_packet',
            useReadPdo: false,
        );
    }

    /**
     * Keep each lookup or insert within the binding, byte and packet limits.
     *
     * @param iterable<int, array<string, mixed>> $rows
     * @param list<mixed> $fixedBindings
     * @return iterable<array<int, array<string, mixed>>>
     */
    public function batches(
        ConnectionInterface $connection,
        iterable $rows,
        int $targetBytes,
        int $singleSqlBytes,
        int $additionalSqlBytes,
        array $fixedBindings,
        string $table,
        string $operation,
    ): iterable {
        $maxBindings = $connection instanceof PdoConnection
            ? $connection->maxBindings()
            : PdoConnection::DEFAULT_MAX_BINDINGS;
        $maxBindings -= count($fixedBindings);
        $limit = $connection instanceof MySqlConnection ? $this->packetLimit($connection) : PHP_INT_MAX;

        // Allow for command fields and, per binding, the type, length,
        // null bitmap or literal delimiters. Only the hard limit needs
        // space for a possible second byte per escaped string byte.
        $base = 16 + $singleSqlBytes + self::bindingBytes($fixedBindings);
        $batch = [];
        $bytes = $base;
        $bindings = 0;

        foreach ($rows as $index => $row) {
            $size = self::bindingBytes($row);
            $next = $bytes + $size + ($batch === [] ? 0 : $additionalSqlBytes);

            if ($batch !== [] && (
                $bindings + count($row) > $maxBindings
                || $next > $targetBytes
                || 2 * $next >= $limit
            )) {
                yield $batch;
                $batch = [];
                $bindings = 0;
                $next = $base + $size;
            }

            if ($connection instanceof MySqlConnection && 2 * $next >= $limit) {
                self::ensureFits($connection, $table, $operation, $singleSqlBytes, [...$fixedBindings, ...array_values($row)], $limit);
            }

            $batch[$index] = $row;
            $bytes = $next;
            $bindings += count($row);
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Check the final Eloquent insert after creation listeners have run.
     *
     * @param array<string, mixed> $attributes
     */
    public function ensureRootFits(MySqlConnection $connection, string $table, array $attributes): void
    {
        $query = $connection->table($table);
        $sql = $query->getGrammar()->compileInsert($query, [$attributes]);
        $limit = $this->packetLimit($connection);

        if (2 * (16 + strlen($sql) + self::bindingBytes($attributes)) >= $limit) {
            self::ensureFits($connection, $table, 'insert', strlen($sql), array_values($attributes), $limit);
        }
    }

    /**
     * Estimate the size of the bound data without quoting large strings.
     *
     * @param array<array-key, mixed> $bindings
     */
    private static function bindingBytes(array $bindings): int
    {
        $bytes = 12 * count($bindings);

        foreach ($bindings as $value) {
            $bytes += match (true) {
                is_string($value) => strlen($value),
                $value instanceof BinaryParameter => strlen($value->value),
                is_bool($value) => 1,
                $value === null => 0,
                default => 32,
            };
        }

        return $bytes;
    }

    /**
     * Refine a borderline singleton using the writer's prepare mode.
     *
     * @param list<mixed> $bindings
     */
    private static function ensureFits(
        MySqlConnection $connection,
        string $table,
        string $operation,
        int $sqlBytes,
        array $bindings,
        int $limit,
    ): void {
        $pdo = $connection->getPdo();
        $bindings = $connection->prepareBindings($bindings);
        $count = count($bindings);
        $bytes = 1 + $sqlBytes;

        if ($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
            $bytes -= $count;
            foreach ($bindings as $value) {
                $bytes += match (true) {
                    $value === null => 4,
                    is_int($value) => strlen((string) $value),
                    $value instanceof BinaryParameter => strlen($pdo->quote($value->value, PDO::PARAM_LOB)),
                    default => strlen($pdo->quote((string) $value)),
                };
            }
        } else {
            // Prepare and execute are separate packets. The latter starts
            // with a 10-byte command, null bitmap, new-types flag and types.
            $execute = 11 + intdiv($count + 7, 8) + 2 * $count;
            foreach ($bindings as $value) {
                if ($value === null) {
                    continue;
                }
                if (is_int($value)) {
                    $execute += PHP_INT_SIZE;
                    continue;
                }

                $length = strlen($value instanceof BinaryParameter ? $value->value : (string) $value);
                $execute += $length + match (true) {
                    $length < 251 => 1,
                    $length < 65536 => 3,
                    $length < 16777216 => 4,
                    default => 9,
                };
            }
            $bytes = max($bytes, $execute);
        }

        if ($bytes >= $limit) {
            throw TenantImportException::packetTooLarge($table, $operation, $bytes, $limit);
        }
    }
}
