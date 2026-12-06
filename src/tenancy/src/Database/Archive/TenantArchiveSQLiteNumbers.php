<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\PdoConnection;

use function array_chunk;
use function array_fill;
use function array_values;
use function count;
use function implode;

class TenantArchiveSQLiteNumbers
{
    /**
     * Project expected numbers as SQLite stores them before comparing an archive batch.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<array-key, array<string, mixed>> $rows
     * @return array<array-key, array<string, mixed>>
     */
    public static function project(ConnectionInterface $connection, TenantArchiveRowCodec $codec, array $columns, array $rows, string $label): array
    {
        $literals = [];
        $uses = [];

        foreach ($rows as $index => $row) {
            foreach ($row as $name => $value) {
                $affinity = $codec->sqliteComparisonAffinity($columns[$name], $value, $label);
                if ($affinity !== null) {
                    $literals[$value] = $value;
                    $uses[$value][] = [$index, $name, $affinity];
                }
            }
        }

        if ($literals === []) {
            return $rows;
        }

        $limit = $connection instanceof PdoConnection ? $connection->maxBindings() : PdoConnection::DEFAULT_MAX_BINDINGS;
        foreach (array_chunk(array_values($literals), $limit) as $batch) {
            $values = implode(', ', array_fill(0, count($batch), '(?)'));
            $converted = $connection->selectFromWriteConnection(
                "select column1 as literal, cast(column1 as numeric) as numeric_value, cast(column1 as real) as real_value from (values {$values})",
                $batch,
            );

            foreach ($converted as $number) {
                foreach ($uses[$number->literal] as [$index, $name, $affinity]) {
                    $stored = $affinity === 'real' ? $number->real_value : $number->numeric_value;
                    $rows[$index][$name] = $codec->exportValue('sqlite', $label, $columns[$name], $stored);
                }
            }
        }

        return $rows;
    }
}
