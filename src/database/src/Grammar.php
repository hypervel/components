<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Macroable;
use ReflectionMethod;
use RuntimeException;
use Stringable;

use function array_map;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_float;
use function is_scalar;
use function preg_split;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stripos;
use function strrpos;
use function substr_replace;

abstract class Grammar
{
    use Macroable;

    /**
     * The connection used for escaping values.
     */
    protected Connection $connection;

    /**
     * Whether each grammar class inherits the methods parameterize() does without.
     *
     * @var array<class-string<self>, bool>
     */
    protected static array $defaultParameters = [];

    /**
     * @var array<class-string<self>, bool>
     */
    private static array $inheritedWrapSegments = [];

    private bool $canWrapDirectly = false;

    /**
     * Create a new grammar instance.
     */
    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->canWrapDirectly = self::$inheritedWrapSegments[static::class]
            ??= (new ReflectionMethod(static::class, 'wrapSegments'))->class === self::class;
    }

    /**
     * Wrap an array of values.
     *
     * @param array<Expression|string> $values
     * @return array<string>
     */
    public function wrapArray(array $values): array
    {
        return array_map($this->wrap(...), $values);
    }

    /**
     * Wrap a table in keyword identifiers.
     */
    public function wrapTable(Expression|string $table, ?string $prefix = null): string
    {
        if ($this->isExpression($table)) {
            return $this->getValue($table);
        }

        $prefix ??= $this->connection->getTablePrefix();

        // If the table being wrapped has an alias we'll need to separate the pieces
        // so we can prefix the table and then wrap each of the segments on their
        // own and then join these both back together using the "as" connector.
        if (stripos($table, ' as ') !== false) {
            return $this->wrapAliasedTable($table, $prefix);
        }

        // If the table being wrapped has a custom schema name specified, we need to
        // prefix the last segment as the table name then wrap each segment alone
        // and eventually join them both back together using the dot connector.
        if (($position = strrpos($table, '.')) !== false) {
            $table = substr_replace($table, '.' . $prefix, $position, 1);

            return implode('.', array_map($this->wrapValue(...), explode('.', $table)));
        }

        return $this->wrapValue($prefix . $table);
    }

    /**
     * Wrap a single identifier in keyword identifiers.
     */
    public function wrapIdentifier(string $value): string
    {
        return $this->wrapValue($value);
    }

    /**
     * Wrap a value in keyword identifiers.
     */
    public function wrap(Expression|string $value): string
    {
        if ($this->isExpression($value)) {
            return $this->getValue($value);
        }

        // If the value being wrapped has a column alias we will need to separate out
        // the pieces so we can wrap each of the segments of the expression on its
        // own, and then join these both back together using the "as" connector.
        if (stripos($value, ' as ') !== false) {
            return $this->wrapAliasedValue($value);
        }

        // If the given value is a JSON selector we will wrap it differently than a
        // traditional value. We will need to split this path and wrap each part
        // wrapped, etc. Otherwise, we will simply wrap the value as a string.
        if ($this->isJsonSelector($value)) {
            return $this->wrapJsonSelector($value);
        }

        if ($this->canWrapDirectly && ! str_contains($value, '.')) {
            return $this->wrapValue($value);
        }

        return $this->wrapSegments(explode('.', $value));
    }

    /**
     * Wrap a value that has an alias.
     */
    protected function wrapAliasedValue(string $value): string
    {
        $segments = preg_split('/\s+as\s+/i', $value);

        // @phpstan-ignore offsetAccess.nonOffsetAccessible (the caller found the AS separator), offsetAccess.nonOffsetAccessible (the caller found the AS separator)
        return $this->wrap($segments[0]) . ' as ' . $this->wrapValue($segments[1]);
    }

    /**
     * Wrap a table that has an alias.
     */
    protected function wrapAliasedTable(string $value, ?string $prefix = null): string
    {
        $segments = preg_split('/\s+as\s+/i', $value);

        $prefix ??= $this->connection->getTablePrefix();

        // @phpstan-ignore offsetAccess.nonOffsetAccessible (the caller found the AS separator), offsetAccess.nonOffsetAccessible (the caller found the AS separator)
        return $this->wrapTable($segments[0], $prefix) . ' as ' . $this->wrapValue($prefix . $segments[1]);
    }

    /**
     * Wrap the given value segments.
     *
     * @param list<string> $segments
     */
    protected function wrapSegments(array $segments): string
    {
        // Unlike Laravel, the table is the segment before the column, so a schema-qualified column
        // prefixes its table and not its schema. A plain loop, as this runs for every identifier.
        if (count($segments) === 1) {
            return $this->wrapValue($segments[0]);
        }

        $table = count($segments) - 2;

        foreach ($segments as $key => $segment) {
            $segments[$key] = $key === $table
                ? $this->wrapTable($segment)
                : $this->wrapValue($segment);
        }

        return implode('.', $segments);
    }

    /**
     * Wrap a single string in keyword identifiers.
     */
    protected function wrapValue(string $value): string
    {
        if ($value !== '*') {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /**
     * Wrap the given JSON selector.
     *
     * @throws RuntimeException
     */
    protected function wrapJsonSelector(string $value): string
    {
        throw new RuntimeException('This database engine does not support JSON operations.');
    }

    /**
     * Determine if the given string is a JSON selector.
     */
    protected function isJsonSelector(string $value): bool
    {
        return str_contains($value, '->');
    }

    /**
     * Convert an array of column names into a delimited string.
     *
     * @param array<Expression|scalar|Stringable> $columns
     */
    public function columnize(array $columns): string
    {
        $wrapped = [];

        foreach ($columns as $column) {
            // Laravel wraps the columns through array_map(), which turns numbers and Stringable values into strings.
            $wrapped[] = $this->wrap(
                is_scalar($column) || ($column instanceof Stringable && ! $this->isExpression($column)) ? (string) $column : $column
            );
        }

        return implode(', ', $wrapped);
    }

    /**
     * Create query parameter place-holders for an array.
     *
     * @param array<array-key, mixed> $values
     */
    public function parameterize(array $values): string
    {
        $parameters = [];

        // A grammar with its own parameter() or isExpression() is asked about each value.
        if (! (static::$defaultParameters[static::class] ??= (new ReflectionMethod(static::class, 'parameter'))->class === self::class
            && (new ReflectionMethod(static::class, 'isExpression'))->class === self::class)) {
            foreach ($values as $value) {
                $parameters[] = $this->parameter($value);
            }

            return implode(', ', $parameters);
        }

        foreach ($values as $value) {
            if ($value instanceof Expression) {
                foreach ($values as $item) {
                    $parameters[] = $item instanceof Expression ? $this->getValue($item) : '?';
                }

                return implode(', ', $parameters);
            }
        }

        // Bound values all become the same placeholder.
        return $values === [] ? '' : '?' . str_repeat(', ?', count($values) - 1);
    }

    /**
     * Get the appropriate query parameter place-holder for a value.
     */
    public function parameter(mixed $value): string
    {
        return $this->isExpression($value) ? $this->getValue($value) : '?';
    }

    /**
     * Quote the given string literal.
     *
     * @param array<string>|string $value
     */
    public function quoteString(string|array $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, __FUNCTION__], $value));
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * Escape a value for safe SQL embedding.
     */
    public function escape(string|float|int|bool|null $value, bool $binary = false): string
    {
        return $this->connection->escape($value, $binary);
    }

    /**
     * Determine if the given value is a raw expression.
     *
     * @phpstan-assert-if-true Expression $value
     */
    public function isExpression(mixed $value): bool
    {
        return $value instanceof Expression;
    }

    /**
     * Render an expression or scalar as SQL text.
     */
    public function getValue(Expression|string|int|float $expression): string
    {
        if ($this->isExpression($expression)) {
            $expression = $expression->getValue($this);
        }

        return is_float($expression) ? Number::toString($expression) : (string) $expression;
    }

    /**
     * Get the format for database stored dates.
     */
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s';
    }

    // REMOVED: Laravel's deprecated grammar table-prefix forwarding is omitted;
    // use the connection's getTablePrefix() and setTablePrefix() methods.

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$defaultParameters = [];
        self::$inheritedWrapSegments = [];
        static::flushMacros();
    }
}
