<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Closure;
use Hypervel\Database\Connection;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Query\Builder;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use stdClass;

use function array_chunk;
use function array_last;
use function count;
use function implode;
use function intdiv;
use function preg_match;
use function str_starts_with;
use function strtolower;

/**
 * Read a group in key order. Each fetch can move between the writer and
 * a caught-up replica, so only materialized rows leave the source callback.
 *
 * @internal
 */
class TenantExportQuery
{
    private ?string $estimate = null;

    /**
     * Describe the selected columns, including repeated ledger fields.
     *
     * @param Closure(Connection): Builder $query
     * @param list<string> $keys
     * @param list<array<string, array{name: string, type: string, type_name: string, nullable: bool}>> $projections
     */
    public function __construct(
        private Closure $query,
        private array $keys,
        private int $chunkSize,
        private int $chunkBytes,
        TenantArchiveRowCodec $codec,
        Connection $connection,
        string $label,
        array $projections,
        string $qualifier = '',
    ) {
        if ($keys === [] || $chunkSize === 1) {
            return;
        }

        $driver = $connection->getDriverName();
        $maximum = 0;
        $fixed = 0;
        $variable = [];
        foreach ($projections as $columns) {
            foreach ($codec->schemaColumnsFor($driver, $columns, $label) as $descriptor) {
                $column = $columns[$descriptor['name']];
                $kind = $descriptor['kind'];
                $allowance = match ($kind) {
                    'integer' => 20,
                    'boolean' => 1,
                    'float' => 32,
                    default => null,
                };

                // SQLite's type declarations do not enforce storage class or width.
                $width = $driver === 'sqlite' ? null : ($allowance ?? self::columnWidth($column['type_name'], $column['type']));
                $maximum = $width === null || $maximum === null ? null : $maximum + $width;
                if ($allowance !== null && $driver !== 'sqlite') {
                    $fixed += $allowance;
                    continue;
                }

                $variable[] = [$column['name'], $kind];
            }
        }

        if ($maximum !== null && $maximum <= intdiv($chunkBytes, $chunkSize)) {
            return;
        }

        $grammar = $connection->getQueryGrammar();
        $lengths = [];
        foreach ($variable as [$name, $kind]) {
            $field = $grammar->wrap($qualifier . $name);
            $length = match ($driver) {
                'sqlite' => "length(cast({$field} as blob))",
                'pgsql' => $kind === 'binary' ? "octet_length({$field})" : "octet_length(cast({$field} as text))",
                default => "octet_length({$field})",
            };
            $lengths[] = "coalesce({$length}, 0)";
        }

        // A flat sum on a wide table can exceed SQLite's expression depth.
        $parts = [(string) $fixed];
        foreach (array_chunk($lengths, 100) as $terms) {
            $parts[] = '(' . implode(' + ', $terms) . ')';
        }
        $this->estimate = implode(' + ', $parts);
    }

    /**
     * Return an enforced byte bound for a non-numeric column when known.
     */
    private static function columnWidth(string $name, string $type): ?int
    {
        if (preg_match('/^(?:char|varchar|character|character varying)\((\d+)\)$/iD', $type, $matches)) {
            return 4 * (int) $matches[1];
        }
        if (preg_match('/^(?:binary|varbinary)\((\d+)\)$/iD', $type, $matches)) {
            return (int) $matches[1];
        }

        return match (strtolower($name)) {
            'uuid' => 36,
            'date', 'datetime', 'timestamp', 'timestamptz', 'time', 'timetz' => 64,
            default => null,
        };
    }

    /**
     * Consume every range in a sizing window before asking for more keys.
     *
     * @param null|list<mixed> $after
     * @return iterable<array<string, mixed>>
     */
    public function rows(TenantExportSource $source, ?array $after): iterable
    {
        if ($this->keys === [] && $after !== null) {
            return;
        }

        do {
            if ($this->estimate === null) {
                $page = $this->fetch($source, $after);
                $more = $this->keys !== [] && count($page) === $this->chunkSize;
                foreach ($page as $record) {
                    yield (array) $record;
                }
                if ($more) {
                    // @phpstan-ignore argument.type (a full page is not empty)
                    $after = $this->key(array_last($page));
                }
                unset($page, $record);
                continue;
            }

            $window = $this->fetch($source, $after, sizing: true);
            $count = count($window);
            $more = $count === $this->chunkSize;
            for ($index = 0; $index < $count;) {
                $bytes = (int) $window[$index++]->archive_bytes;
                while ($index < $count) {
                    $next = (int) $window[$index]->archive_bytes;
                    if ($next > $this->chunkBytes - $bytes) {
                        break;
                    }
                    $bytes += $next;
                    ++$index;
                }
                $endpoint = $this->key($window[$index - 1], sizing: true);
                do {
                    $page = $this->fetch($source, $after, $endpoint);
                    foreach ($page as $record) {
                        yield (array) $record;
                    }

                    // Retention can empty a range. A full page, on the other hand,
                    // may stop before the endpoint if the source changed.
                    $full = count($page) === $this->chunkSize;
                    // @phpstan-ignore argument.type (a full page is not empty)
                    $after = $full ? $this->key(array_last($page)) : $endpoint;
                    unset($page, $record);
                } while ($full && $after !== $endpoint);
            }
            unset($window);
        } while ($more);
    }

    /**
     * Read the ordered database values used by the next comparison.
     *
     * @return list<mixed>
     */
    private function key(object $record, bool $sizing = false): array
    {
        $values = [];
        foreach ($this->keys as $index => $key) {
            $column = $sizing || str_starts_with($key, 'target.') ? "identity_{$index}" : $key;
            $values[] = $record->{$column};
        }

        return $values;
    }

    /**
     * Fetch a key window or its payload through the same constrained query.
     *
     * @param null|list<mixed> $after
     * @param null|list<mixed> $through
     * @return array<int, stdClass>
     */
    private function fetch(TenantExportSource $source, ?array $after, ?array $through = null, bool $sizing = false): array
    {
        return $source->read(function (Connection $connection) use ($after, $through, $sizing): array {
            $query = ($this->query)($connection);
            if ($sizing) {
                $selection = [];
                foreach ($this->keys as $index => $column) {
                    $selection[] = "{$column} as identity_{$index}";
                }
                $query->select($selection)->selectRaw($this->estimate . ' as archive_bytes');
            }

            if ($after !== null) {
                $this->bound($query, $after, false);
            }
            if ($through !== null) {
                $this->bound($query, $through, true);
            }

            foreach ($this->keys as $column) {
                $query->orderBy($column);
            }

            return $query->limit($this->chunkSize)->get()->all();
        });
    }

    /**
     * Apply an exclusive lower or inclusive upper keyset bound.
     *
     * @param list<mixed> $values
     */
    private function bound(Builder $query, array $values, bool $upper, int $index = 0): void
    {
        $column = $this->keys[$index];
        if ($index === count($this->keys) - 1) {
            $query->where($column, $upper ? '<=' : '>', $values[$index]);
            return;
        }

        if (! $query->getConnection() instanceof MySqlConnection) {
            $query->whereRowValues($this->keys, $upper ? '<=' : '>', $values);
            return;
        }

        // MySQL and MariaDB can read every preceding key for tuple inequalities.
        $query->where(function (Builder $range) use ($column, $values, $upper, $index): void {
            $range->where($column, $upper ? '<' : '>', $values[$index]);
            $range->orWhere(function (Builder $equal) use ($column, $values, $upper, $index): void {
                $equal->where($column, $values[$index]);
                $this->bound($equal, $values, $upper, $index + 1);
            });
        });
    }
}
