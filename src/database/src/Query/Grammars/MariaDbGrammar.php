<?php

declare(strict_types=1);

namespace Hypervel\Database\Query\Grammars;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Query\Builder;
use Hypervel\Database\Query\JoinLateralClause;
use Hypervel\Support\Attributes\Unsupported;
use Override;
use RuntimeException;

class MariaDbGrammar extends MySqlGrammar
{
    /**
     * Compile the query timeout for a complete select statement.
     */
    #[Override]
    protected function compileSelectTimeout(Builder $query, string $sql): string
    {
        return $query->timeout === null
            ? $sql
            : 'SET STATEMENT max_statement_time=' . $query->timeout . ' FOR ' . $sql;
    }

    /**
     * Compile an insert statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     */
    #[Override]
    public function compileInsertReturning(Builder $query, array $values, array $returning): string
    {
        return $this->compileInsert($query, $values) . ' returning ' . $this->columnize($returning);
    }

    /**
     * Determine if the grammar supports insert statements with a returning clause.
     */
    #[Override]
    public function supportsInsertReturning(): bool
    {
        return true;
    }

    /**
     * Compile an insert or ignore statement with a returning clause into SQL.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, Expression|string> $returning
     * @param null|array<array-key, Expression|string> $uniqueBy
     *
     * @throws RuntimeException
     */
    #[Override]
    public function compileInsertOrIgnoreReturning(Builder $query, array $values, array $returning, ?array $uniqueBy): string
    {
        if ($uniqueBy !== null) {
            throw new RuntimeException('This database engine does not support unique columns for insert or ignore with returning.');
        }

        return $this->compileInsertOrIgnore($query, $values) . ' returning ' . $this->columnize($returning);
    }

    /**
     * Compile a "lateral join" clause.
     */
    #[Unsupported]
    public function compileJoinLateral(JoinLateralClause $join, string $expression): string
    {
        throw new RuntimeException('This database engine does not support lateral joins.');
    }

    /**
     * Compile a "JSON value cast" statement into SQL.
     */
    public function compileJsonValueCast(string $value): string
    {
        return "json_query({$value}, '$')";
    }

    /**
     * Compile a query to get the number of open connections for a database.
     */
    public function compileThreadCount(): string
    {
        return 'select variable_value as `Value` from information_schema.global_status where variable_name = \'THREADS_CONNECTED\'';
    }

    /**
     * Compile a vector distance expression for the given column.
     */
    public function compileVectorDistanceExpression(Expression|string $column): string
    {
        return "vec_distance_cosine({$this->wrap($column)}, vec_fromtext(?))";
    }

    /**
     * Determine if the grammar supports vector distance queries.
     */
    public function supportsVectorDistance(): bool
    {
        return true;
    }

    /**
     * Determine whether to use a legacy group limit clause for MySQL < 8.0.
     */
    public function useLegacyGroupLimit(Builder $query): bool
    {
        return false;
    }

    /**
     * Compile one JSON boolean membership comparison.
     */
    protected function compileJsonBooleanInValue(string $column, bool $value): string
    {
        // JSON_VALUE exposes booleans as 1/0. Retain the selector's generated-column index while checking the original JSON type.
        // JSON_TYPE needs the raw JSON value, without this grammar's binary cast.
        return '(' . $this->wrap($column) . ' = ' . $this->quoteString($value ? '1' : '0')
            . ' and json_type(' . parent::wrapJsonBooleanSelector($column) . ") = 'BOOLEAN')";
    }

    /**
     * Determine if text compared with the given column needs the collation of a JSON value.
     */
    #[Override]
    protected function needsJsonValueCollation(Expression|string $column): bool
    {
        // MariaDB's JSON_VALUE results compare with text under its binary collations too.
        return false;
    }

    /**
     * Wrap the given JSON selector.
     */
    protected function wrapJsonSelector(string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        // json_value() returns null for objects and arrays, so fall back to json_query()...
        return 'coalesce(json_value(' . $field . $path . '), json_query(' . $field . $path . '))';
    }

    /**
     * Wrap the given JSON selector for boolean values.
     */
    protected function wrapJsonBooleanSelector(string $value): string
    {
        // Unlike Laravel's inherited MySQL selector, prevent MariaDB from unquoting and coercing JSON values.
        return 'cast(' . parent::wrapJsonBooleanSelector($value) . ' as binary)';
    }

    /**
     * Wrap the given JSON boolean value.
     */
    protected function wrapJsonBooleanValue(string $value): string
    {
        return $this->quoteString($value);
    }
}
