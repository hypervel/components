<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Processors;

use Hypervel\Database\Query\Builder;
use Override;

use function array_map;
use function array_values;
use function in_array;
use function is_numeric;
use function str_contains;
use function strtolower;

class MySqlProcessor extends Processor
{
    // REMOVED: Laravel's deprecated processColumnListing() forwarding is omitted;
    // use processColumns() for column metadata.

    /**
     * Process an "insert get ID" query.
     *
     * @param array<array-key, mixed> $values
     */
    #[Override]
    public function processInsertGetId(Builder $query, string $sql, array $values, ?string $sequence = null): int|string
    {
        // @phpstan-ignore arguments.count (MySqlConnection::insert() accepts $sequence param)
        $query->getConnection()->insert($sql, $values, $sequence);

        return $this->normalizeInsertId($query->getConnection()->getLastInsertId());
    }

    #[Override]
    public function processColumns(array $results, string $sql = ''): array
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => $result->name,
                'type_name' => $result->type_name,
                'type' => $result->type,
                'collation' => $result->collation,
                'nullable' => $result->nullable === 'YES',
                ...$this->columnDefaults($result->default, $result->type_name, $result->extra),
                'auto_increment' => $result->extra === 'auto_increment',
                'comment' => $result->comment ?: null,
                'generation' => $result->expression ? [
                    'type' => match ($result->extra) {
                        'STORED GENERATED' => 'stored',
                        'VIRTUAL GENERATED' => 'virtual',
                        default => null,
                    },
                    'expression' => $result->expression,
                ] : null,
            ];
        }, $results);
    }

    /**
     * Get the database default and the text of its value when it is a literal.
     *
     * @return array{default: null|string, default_literal: null|string}
     */
    protected function columnDefaults(?string $default, string $typeName, string $extra): array
    {
        $literal = null;

        // MySQL returns decoded text, but its catalog can replace a character with '?'.
        if ($default !== null && ! str_contains($extra, 'DEFAULT_GENERATED') && ! str_contains($default, '?')) {
            $literal = in_array($typeName, self::TEXT_TYPES, true)
                ? $default
                : $this->numericDefault($default, $typeName);
        }

        return ['default' => $default, 'default_literal' => $literal];
    }

    #[Override]
    protected function numericDefault(string $default, string $typeName): ?string
    {
        // MySQL and MariaDB preserve DOUBLE precision but round FLOAT defaults.
        if ($typeName === 'double' && is_numeric($default)) {
            return $default;
        }

        return parent::numericDefault($default, $typeName);
    }

    #[Override]
    public function processIndexes(array $results): array
    {
        $indexes = [];

        foreach ($results as $result) {
            $result = (object) $result;

            $indexes[$result->name] ??= [
                'name' => $name = strtolower($result->name),
                'columns' => [],
                'key_columns' => [],
                'type' => strtolower($result->type),
                'unique' => (bool) $result->unique,
                'primary' => $name === 'primary',
                'partial' => false,
            ];

            $indexes[$result->name]['key_columns'][] = $result->column_name;
        }

        foreach ($indexes as &$index) {
            // A partial column list would falsely identify a functional index as a plain one.
            $index['columns'] = in_array(null, $index['key_columns'], true) ? [] : $index['key_columns'];
        }

        return array_values($indexes);
    }

    #[Override]
    public function processForeignKeys(array $results): array
    {
        $foreignKeys = [];

        foreach ($results as $result) {
            $result = (object) $result;

            $foreignKeys[$result->name] ??= [
                'name' => $result->name,
                'columns' => [],
                'foreign_schema' => $result->foreign_schema,
                'foreign_table' => $result->foreign_table,
                'foreign_columns' => [],
                'on_update' => strtolower($result->on_update),
                'on_delete' => strtolower($result->on_delete),
            ];

            $foreignKeys[$result->name]['columns'][] = $result->column_name;
            $foreignKeys[$result->name]['foreign_columns'][] = $result->foreign_column_name;
        }

        return array_values($foreignKeys);
    }
}
