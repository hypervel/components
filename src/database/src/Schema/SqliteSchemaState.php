<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Support\Collection;
use LogicException;
use Override;
use SensitiveParameter;

use function array_column;
use function array_map;
use function array_merge;
use function implode;

class SqliteSchemaState extends SchemaState
{
    /**
     * Dump the database's schema into a file.
     */
    #[Override]
    public function dump(Connection $connection, string $path): void
    {
        // Virtual tables create their shadow tables again when they are loaded.
        $shadowTables = (new Collection($this->connection->selectFromWriteConnection('pragma main.table_list')))
            ->where('type', 'shadow')
            ->pluck('name')
            ->flip();

        // Each stored statement is read whole, in the order .schema prints, so no filtering can reach into its literals.
        $statements = $this->connection->selectFromWriteConnection(<<<'SQL'
            select name, sql from main.sqlite_master
            where sql is not null and name not like 'sqlite\_%' escape '\'
            order by rowid
            SQL);

        $schema = '';

        foreach ($statements as $statement) {
            $statement = (object) $statement;

            if ($shadowTables->has($statement->name)) {
                continue;
            }

            $schema .= $statement->sql . ";\n";
        }

        $schema .= PHP_EOL;

        if ($this->migrationTable !== null && $this->migrationTable !== '') {
            $schema .= $this->migrationData();
        }

        $this->files->replace($path, $schema);
    }

    protected function migrationData(): string
    {
        // A separate sqlite3 process cannot see an in-memory database.
        $name = $this->getMigrationTable();
        $columns = $this->connection->selectFromWriteConnection("select name from pragma_table_info(?, 'main')", [$name]);

        if ($columns === []) {
            return '';
        }

        $grammar = $this->connection->getQueryGrammar();
        $table = $grammar->wrapIdentifier($name);
        $columns = array_map($grammar->wrapIdentifier(...), array_column($columns, 'name'));
        $values = implode(" || ',' || ", array_map(static fn (string $column): string => "quote({$column})", $columns));
        $insert = "INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES(';
        $sql = '';

        foreach ($this->connection->selectFromWriteConnection("select {$values} as row_values from main.{$table}") as $row) {
            $sql .= $insert . ((object) $row)->row_values . ");\n";
        }

        return $sql;
    }

    /**
     * Load the given schema file into the database.
     */
    #[Override]
    public function load(string $path): void
    {
        $database = $this->connection->getDatabaseName();

        if (SQLiteDatabase::isInMemory($database)) {
            if (! $this->connection instanceof PdoConnection) {
                throw new LogicException('In-memory SQLite schema loading requires a PDO-backed connection.');
            }

            $this->connection->getPdo()->exec($this->files->get($path));

            return;
        }

        $process = $this->makeProcess($this->baseCommand() . ' < "${:HYPERVEL_LOAD_PATH}"');

        $process->mustRun(null, array_merge($this->baseVariables($this->connection->getConfig()), [
            'HYPERVEL_LOAD_PATH' => $path,
        ]));
    }

    /**
     * Get the base sqlite command arguments as a string.
     */
    protected function baseCommand(): string
    {
        return 'sqlite3 "${:HYPERVEL_LOAD_DATABASE}"';
    }

    /**
     * Get the base variables for a dump / load command.
     */
    #[Override]
    protected function baseVariables(#[SensitiveParameter] array $config): array
    {
        return array_map(strval(...), [
            'HYPERVEL_LOAD_DATABASE' => $config['database'],
        ]);
    }
}
