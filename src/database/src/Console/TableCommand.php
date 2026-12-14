<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Number;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function array_search;
use function count;
use function Hypervel\Prompts\search;
use function is_null;
use function json_encode;
use function str_contains;
use function strtolower;

#[AsCommand(name: 'db:table')]
class TableCommand extends DatabaseInspectionCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'db:table
                            {table? : The name of the table}
                            {--database= : The database connection}
                            {--json : Output the table information as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'Display information about the given database table';

    /**
     * Execute the console command.
     */
    public function handle(ConnectionResolverInterface $connections): int
    {
        $connection = $connections->connection($this->input->getOption('database'));
        $tables = (new Collection($connection->getSchemaBuilder()->getTables()))
            ->keyBy('schema_qualified_name')->all();

        $tableNames = (new Collection($tables))->keys();

        $tableName = $this->argument('table') ?: search(
            'Which table would you like to inspect?',
            fn (string $query) => $tableNames
                ->filter(fn ($table) => str_contains(strtolower($table), strtolower($query)))
                ->values()
                ->all()
        );

        $table = $tables[$tableName] ?? (new Collection($tables))->when(
            Arr::wrap($connection->getSchemaBuilder()->getCurrentSchemaListing()
                ?? $connection->getSchemaBuilder()->getCurrentSchemaName()),
            fn (Collection $collection, array $currentSchemas) => $collection->sortBy(
                function (array $table) use ($currentSchemas) {
                    $index = array_search($table['schema'], $currentSchemas);

                    return $index === false ? PHP_INT_MAX : $index;
                }
            )
        )->firstWhere('name', $tableName);

        if (! $table) {
            $this->components->warn("Table [{$tableName}] doesn't exist.");

            return self::FAILURE;
        }

        [$columns, $indexes, $foreignKeys] = $connection->withoutTablePrefix(function ($connection) use ($table) {
            $schema = $connection->getSchemaBuilder();
            $tableName = $table['schema_qualified_name'];

            return [
                $this->columns($schema, $tableName),
                $this->indexes($schema, $tableName),
                $this->foreignKeys($schema, $tableName),
            ];
        });

        $data = [
            'table' => [
                'schema' => $table['schema'],
                'name' => $table['name'],
                'schema_qualified_name' => $table['schema_qualified_name'],
                'columns' => count($columns),
                'size' => $table['size'],
                'comment' => $table['comment'],
                'collation' => $table['collation'],
                'engine' => $table['engine'],
            ],
            'columns' => $columns,
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];

        $this->display($data);

        return self::SUCCESS;
    }

    /**
     * Get the information regarding the table's columns.
     *
     * @return Collection<int, array{column: string, attributes: Collection<int, string>, default: mixed, type: string}>
     */
    protected function columns(Builder $schema, string $table): Collection
    {
        return (new Collection($schema->getColumns($table)))->map(fn ($column) => [
            'column' => $column['name'],
            'attributes' => $this->getAttributesForColumn($column),
            'default' => $column['default'],
            'type' => $column['type'],
        ]);
    }

    /**
     * Get the attributes for a table column.
     *
     * @param array{type_name: string, generation: null|array{type: null|string, expression: null|string}, auto_increment: bool, nullable: bool, collation: null|string, ...} $column
     * @return Collection<int, string>
     */
    protected function getAttributesForColumn(array $column): Collection
    {
        return (new Collection([
            $column['type_name'],
            $column['generation'] ? $column['generation']['type'] : null,
            $column['auto_increment'] ? 'autoincrement' : null,
            $column['nullable'] ? 'nullable' : null,
            $column['collation'],
        ]))->filter();
    }

    /**
     * Get the information regarding the table's indexes.
     *
     * @return Collection<int, array{name: string, columns: Collection<int, string>, key_columns: Collection<int, null|string>, attributes: Collection<int, string>}>
     */
    protected function indexes(Builder $schema, string $table): Collection
    {
        return (new Collection($schema->getIndexes($table)))->map(fn ($index) => [
            'name' => $index['name'],
            'columns' => new Collection($index['columns']),
            'key_columns' => new Collection($index['key_columns']),
            'attributes' => $this->getAttributesForIndex($index),
        ]);
    }

    /**
     * Get the attributes for a table index.
     *
     * @param array{type: null|string, key_columns: list<null|string>, unique: bool, primary: bool, partial: bool, ...} $index
     * @return Collection<int, string>
     */
    protected function getAttributesForIndex(array $index): Collection
    {
        return (new Collection([
            $index['type'],
            count($index['key_columns']) > 1 ? 'compound' : null,
            $index['unique'] && ! $index['primary'] ? 'unique' : null,
            $index['primary'] ? 'primary' : null,
            $index['partial'] ? 'partial' : null,
        ]))->filter();
    }

    /**
     * Get the information regarding the table's foreign keys.
     *
     * @return Collection<int, array{name: null|string, columns: Collection<int, string>, foreign_schema: null|string, foreign_table: string, foreign_columns: Collection<int, string>, on_update: null|string, on_delete: null|string}>
     */
    protected function foreignKeys(Builder $schema, string $table): Collection
    {
        return (new Collection($schema->getForeignKeys($table)))->map(fn ($foreignKey) => [
            'name' => $foreignKey['name'],
            'columns' => new Collection($foreignKey['columns']),
            'foreign_schema' => $foreignKey['foreign_schema'],
            'foreign_table' => $foreignKey['foreign_table'],
            'foreign_columns' => new Collection($foreignKey['foreign_columns']),
            'on_update' => $foreignKey['on_update'],
            'on_delete' => $foreignKey['on_delete'],
        ]);
    }

    /**
     * Render the table information.
     *
     * @param array<string, mixed> $data
     */
    protected function display(array $data): void
    {
        $this->option('json') ? $this->displayJson($data) : $this->displayForCli($data);
    }

    /**
     * Render the table information as JSON.
     *
     * @param array<string, mixed> $data
     */
    protected function displayJson(array $data): void
    {
        // Formatting would strip console style tags, and backslashes before < or >, from column defaults and comments.
        $this->output->writeln(json_encode($data, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Render the table information formatted for the CLI.
     *
     * @param array<string, mixed> $data
     */
    protected function displayForCli(array $data): void
    {
        [$table, $columns, $indexes, $foreignKeys] = [
            $data['table'], $data['columns'], $data['indexes'], $data['foreign_keys'],
        ];

        $this->newLine();

        $this->components->twoColumnDetail('<fg=green;options=bold>' . $table['schema_qualified_name'] . '</>', $table['comment'] ? '<fg=gray>' . OutputFormatter::escape($table['comment']) . '</>' : null);
        $this->components->twoColumnDetail('Columns', $table['columns']);

        if (! is_null($table['size'])) {
            $this->components->twoColumnDetail('Size', Number::fileSize($table['size'], 2));
        }

        if ($table['engine']) {
            $this->components->twoColumnDetail('Engine', $table['engine']);
        }

        if ($table['collation']) {
            $this->components->twoColumnDetail('Collation', $table['collation']);
        }

        $this->newLine();

        if ($columns->isNotEmpty()) {
            $this->components->twoColumnDetail('<fg=green;options=bold>Column</>', 'Type');

            $columns->each(function ($column) {
                $this->components->twoColumnDetail(
                    $column['column'] . ' <fg=gray>' . $column['attributes']->implode(', ') . '</>',
                    (! is_null($column['default']) ? '<fg=gray>' . OutputFormatter::escape($column['default']) . '</> ' : '') . $column['type']
                );
            });

            $this->newLine();
        }

        if ($indexes->isNotEmpty()) {
            $this->components->twoColumnDetail('<fg=green;options=bold>Index</>');

            $indexes->each(function ($index) {
                $this->components->twoColumnDetail(
                    $index['name'] . ' <fg=gray>' . $index['key_columns']->map(fn (?string $column): string => $column ?? '(expression)')->implode(', ') . '</>',
                    $index['attributes']->implode(', ')
                );
            });

            $this->newLine();
        }

        if ($foreignKeys->isNotEmpty()) {
            $this->components->twoColumnDetail('<fg=green;options=bold>Foreign Key</>', 'On Update / On Delete');

            $foreignKeys->each(function ($foreignKey) {
                $this->components->twoColumnDetail(
                    $foreignKey['name'] . ' <fg=gray;options=bold>' . $foreignKey['columns']->implode(', ') . ' references ' . $foreignKey['foreign_columns']->implode(', ') . ' on ' . $foreignKey['foreign_table'] . '</>',
                    $foreignKey['on_update'] . ' / ' . $foreignKey['on_delete'],
                );
            });

            $this->newLine();
        }
    }
}
