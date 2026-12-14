<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema\Grammars;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Fluent;
use Override;

use function in_array;
use function sprintf;
use function strtolower;

class MariaDbGrammar extends MySqlGrammar
{
    /**
     * Compile the query to determine the columns.
     *
     * MariaDB stores JSON columns as LONGTEXT with a JSON_VALID check constraint.
     */
    #[Override]
    public function compileColumns(?string $schema, string $table): string
    {
        $isJson = "c.data_type = 'longtext' and exists (select 1 from information_schema.check_constraints k "
            . 'where k.constraint_schema = %1$s and k.table_name = %2$s '
            . "and k.check_clause in (concat('json_valid(`', replace(c.column_name, '`', '``'), '`)'), "
            . "concat('json_valid(\"', replace(c.column_name, '\"', '\"\"'), '\")')))";

        return sprintf(
            "select c.column_name as `name`, if({$isJson}, 'json', c.data_type) as `type_name`, "
            . "if({$isJson}, 'json', c.column_type) as `type`, "
            . 'c.collation_name as `collation`, c.is_nullable as `nullable`, '
            . 'c.column_default as `default`, c.column_comment as `comment`, '
            . 'c.generation_expression as `expression`, c.extra as `extra` '
            . 'from information_schema.columns c where c.table_schema = %1$s and c.table_name = %2$s '
            . 'order by c.ordinal_position asc',
            $schema !== null ? $this->quoteString($schema) : 'schema()',
            $this->quoteString($table)
        );
    }

    /**
     * Create the column definition for a uuid type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeUuid(Fluent $column): string
    {
        return 'uuid';
    }

    /**
     * Create the column definition for a spatial Geometry type.
     *
     * @param Fluent<string, *> $column
     */
    protected function typeGeometry(Fluent $column): string
    {
        $subtype = $column->subtype ? strtolower($column->subtype) : null;

        if (! in_array($subtype, ['point', 'linestring', 'polygon', 'geometrycollection', 'multipoint', 'multilinestring', 'multipolygon'])) {
            $subtype = null;
        }

        return sprintf(
            '%s%s',
            $subtype ?? 'geometry',
            $column->srid ? ' ref_system_id=' . $column->srid : ''
        );
    }

    /**
     * Compile a vector index key command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileVectorIndex(Blueprint $blueprint, Fluent $command): string
    {
        return sprintf(
            'alter table %s add %s %s(%s) %s%s',
            $this->wrapTable($blueprint),
            'vector index',
            $this->wrap($command->index),
            $this->columnize($command->columns),
            $command->operatorClass ?? '',
            $command->lock ? ', lock=' . $command->lock : ''
        );
    }

    /**
     * Compile a drop vector index command.
     *
     * @param Fluent<string, *> $command
     */
    public function compileDropVectorIndex(Blueprint $blueprint, Fluent $command): string
    {
        return $this->compileDropIndex($blueprint, $command);
    }

    /**
     * Wrap the given JSON selector.
     */
    protected function wrapJsonSelector(string $value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        // Match Query\Grammars\MariaDbGrammar so generated columns return objects/arrays and match query indexes.
        return 'coalesce(json_value(' . $field . $path . '), json_query(' . $field . $path . '))';
    }
}
