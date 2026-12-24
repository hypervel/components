<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Processors;

use Hypervel\Database\Query\Builder;

use function array_map;
use function is_int;

class Processor
{
    /**
     * Process the results of a "select" query.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param Builder<*, *, *> $query
     * @param array<TKey, TValue> $results
     * @return array<TKey, TValue>
     */
    public function processSelect(Builder $query, array $results): array
    {
        return $results;
    }

    /**
     * Process an "insert get ID" query.
     *
     * @param array<array-key, mixed> $values
     */
    public function processInsertGetId(Builder $query, string $sql, array $values, ?string $sequence = null): int|string
    {
        $query->getConnection()->insert($sql, $values);

        return $this->normalizeInsertId($query->getConnection()->getLastInsertId($sequence));
    }

    /**
     * Convert decimal IDs to integers only when the conversion preserves the exact ID.
     *
     * @internal
     */
    public function normalizeInsertId(int|string $id): int|string
    {
        if (is_int($id)) {
            return $id;
        }

        $integer = (int) $id;

        return (string) $integer === $id ? $integer : $id;
    }

    /**
     * Process the results of a schemas query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, path: null|string, default: bool}>
     */
    public function processSchemas(array $results): array
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => $result->name,
                'path' => $result->path ?? null, // SQLite Only...
                'default' => (bool) $result->default,
            ];
        }, $results);
    }

    /**
     * Process the results of a tables query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, schema: null|string, schema_qualified_name: string, size: null|int, comment: null|string, collation: null|string, engine: null|string, partition_of: null|string}>
     */
    public function processTables(array $results): array
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => $result->name,
                'schema' => $result->schema ?? null,
                'schema_qualified_name' => isset($result->schema) ? $result->schema . '.' . $result->name : $result->name,
                'size' => isset($result->size) ? (int) $result->size : null,
                'comment' => $result->comment ?? null, // MySQL and PostgreSQL
                'collation' => $result->collation ?? null, // MySQL only
                'engine' => $result->engine ?? null, // MySQL only
                'partition_of' => $result->partition_of ?? null, // PostgreSQL only
            ];
        }, $results);
    }

    /**
     * Process the results of a views query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, schema: null|string, schema_qualified_name: string, definition: string}>
     */
    public function processViews(array $results): array
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => $result->name,
                'schema' => $result->schema ?? null,
                'schema_qualified_name' => isset($result->schema) ? $result->schema . '.' . $result->name : $result->name,
                'definition' => $result->definition,
            ];
        }, $results);
    }

    /**
     * Process the results of a types query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, schema: string, schema_qualified_name: string, type: null|string, category: null|string, implicit: bool}>
     */
    public function processTypes(array $results): array
    {
        return $results;
    }

    /**
     * Process the results of a columns query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, type: string, type_name: string, collation: null|string, nullable: bool, default: mixed, auto_increment: bool, comment: null|string, generation: null|array{type: null|string, expression: null|string}}>
     */
    public function processColumns(array $results, string $sql = ''): array
    {
        return $results;
    }

    /**
     * Process the results of an indexes query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, columns: list<string>, key_columns: list<null|string>, type: null|string, unique: bool, primary: bool, partial: bool}>
     */
    public function processIndexes(array $results): array
    {
        return $results;
    }

    /**
     * Process the results of a foreign keys query.
     *
     * @param list<mixed> $results
     * @return list<array{name: null|string, columns: list<string>, foreign_schema: null|string, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}>
     */
    public function processForeignKeys(array $results): array
    {
        return $results;
    }

    /**
     * Process the results of a partitions query.
     *
     * @param list<mixed> $results
     * @return list<array{name: string, schema: string, schema_qualified_name: string, bounds: string}>
     */
    public function processPartitions(array $results): array
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => $result->name,
                'schema' => $result->schema,
                'schema_qualified_name' => $result->schema . '.' . $result->name,
                'bounds' => $result->bounds,
            ];
        }, $results);
    }
}
