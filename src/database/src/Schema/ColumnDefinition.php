<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Fluent;
use LogicException;

/**
 * @method $this after(?string $column) Place the column "after" another column (MySQL)
 * @method $this always(bool $value = true) Used as a modifier for generatedAs() (PostgreSQL)
 * @method $this autoIncrement() Set INTEGER columns as auto-increment (primary key)
 * @method $this change() Change the column
 * @method $this charset(string $charset) Specify a character set for the column (MySQL)
 * @method $this collation(string $collation) Specify a collation for the column
 * @method $this comment(string $comment) Add a comment to the column (MySQL/PostgreSQL)
 * @method $this default(mixed $value) Specify a "default" value for the column
 * @method $this first() Place the column "first" in the table (MySQL)
 * @method $this from(int $startingValue) Set the starting value of an auto-incrementing field (MySQL/PostgreSQL)
 * @method $this fulltext(bool|string $indexName = null) Add a fulltext index
 * @method $this generatedAs(string|Expression $expression = null) Create a SQL compliant identity column (PostgreSQL)
 * @method $this instant() Specify that algorithm=instant should be used for the column operation (MySQL)
 * @method $this index(bool|string $indexName = null) Add an index
 * @method $this invisible() Specify that the column should be invisible to "SELECT *" (MySQL)
 * @method $this lock(('default'|'exclusive'|'none'|'shared') $value) Specify the DDL lock mode for the column operation (MySQL)
 * @method $this nullable(bool $value = true) Allow NULL values to be inserted into the column
 * @method $this onUpdate(Expression|string $expression) Set the value the column takes when the row is updated (MySQL)
 * @method $this primary(bool $value = true) Add a primary index
 * @method $this spatialIndex(bool|string $indexName = null) Add a spatial index
 * @method $this vectorIndex(bool|string $indexName = null) Add a vector index
 * @method $this startingValue(int $startingValue) Set the starting value of an auto-incrementing field (MySQL/PostgreSQL)
 * @method $this storedAs(null|Expression|string $expression) Create a stored generated column (MariaDB/MySQL/PostgreSQL/SQLite)
 * @method $this storedAsJson(string $path) Create a stored generated column from a JSON path (MariaDB/MySQL/SQLite)
 * @method $this type(string $type) Specify a type for the column
 * @method $this unique(bool|string $indexName = null) Add a unique index
 * @method $this unsigned(bool $value = true) Set the INTEGER column as UNSIGNED if value is true (MySQL)
 * @method $this using(Expression|string $expression) Specify a casting expression when changing the column type (PostgreSQL)
 * @method $this useCurrent() Set the TIMESTAMP column to use CURRENT_TIMESTAMP as default value
 * @method $this useCurrentOnUpdate() Set the TIMESTAMP column to use CURRENT_TIMESTAMP when updating (MySQL)
 * @method $this virtualAs(null|Expression|string $expression) Create a virtual generated column (MariaDB/MySQL/PostgreSQL/SQLite)
 * @method $this virtualAsJson(string $path) Create a virtual generated column from a JSON path (MariaDB/MySQL/SQLite)
 *
 * @extends Fluent<string, mixed>
 */
class ColumnDefinition extends Fluent
{
    /**
     * Reject partial index modifiers on column definitions.
     */
    #[Unsupported('Chain it onto an index: $table->index(...)->whereNotNull(...).')]
    public function whereNotNull(string $column): never
    {
        throw new LogicException(
            'The [whereNotNull] modifier must be chained onto an index definition. Use [$table->index(...)->whereNotNull(...)].',
        );
    }
}
