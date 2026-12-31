<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\PostgresConnector;
use Override;
use SensitiveParameter;
use Symfony\Component\Process\Process;

use function array_first;
use function array_map;
use function array_merge;
use function is_array;
use function str_ends_with;
use function str_replace;

class PostgresSchemaState extends SchemaState
{
    /**
     * Dump the database's schema into a file.
     */
    #[Override]
    public function dump(Connection $connection, string $path): void
    {
        $this->files->replaceUsing($path, function (string $temporaryPath): void {
            $command = $this->baseDumpCommand();
            $commands = [$command . ' --schema-only > "${:HYPERVEL_LOAD_PATH}"'];
            $variables = $this->baseVariables($this->connection->getConfig());
            $variables['HYPERVEL_LOAD_PATH'] = $temporaryPath;

            if ($this->hasMigrationTable()) {
                $commands[] = $command . ' -t "${:HYPERVEL_LOAD_MIGRATION_TABLE}" --data-only >> "${:HYPERVEL_LOAD_PATH}"';
                $variables['HYPERVEL_LOAD_MIGRATION_TABLE'] = $this->getMigrationTable();
            }

            foreach ($commands as $dump) {
                $process = $this->makeProcess($dump);
                $process->mustRun($this->guardProcessOutput($process, $this->output), $variables);
            }
        });
    }

    /**
     * Load the given schema file into the database.
     */
    #[Override]
    public function load(string $path): void
    {
        $command = 'pg_restore --no-owner --no-acl --clean --if-exists --host="${:HYPERVEL_LOAD_HOST}" --port="${:HYPERVEL_LOAD_PORT}" --username="${:HYPERVEL_LOAD_USER}" --dbname="${:HYPERVEL_LOAD_DATABASE}" "${:HYPERVEL_LOAD_PATH}"';
        $output = null;

        if (str_ends_with($path, '.sql')) {
            $command = 'psql --file="${:HYPERVEL_LOAD_PATH}" --host="${:HYPERVEL_LOAD_HOST}" --port="${:HYPERVEL_LOAD_PORT}" --username="${:HYPERVEL_LOAD_USER}" --dbname="${:HYPERVEL_LOAD_DATABASE}"';

            // psql continues after statement errors with exit code 0; stderr carries the diagnostics.
            $output = function (string $type, string $buffer): void {
                if ($type === Process::ERR) {
                    ($this->output)($type, $buffer);
                }
            };
        }

        $process = $this->makeProcess($command);

        $process->mustRun($this->guardProcessOutput($process, $output), array_merge($this->baseVariables($this->connection->getConfig()), [
            'HYPERVEL_LOAD_PATH' => $path,
        ]));
    }

    /**
     * Get the name of the application's migration table.
     */
    #[Override]
    protected function getMigrationTable(): string
    {
        // @phpstan-ignore argument.type (called only when the migration table exists, so its name and schema are known)
        [$schema, $table] = $this->connection->getSchemaBuilder()->parseSchemaAndTable($this->migrationTable, withDefaultSchema: true);

        // pg_dump folds unquoted names and treats unquoted dots and pattern characters specially.
        // @phpstan-ignore argument.type (called only when the migration table exists, so its name and schema are known)
        return '"' . str_replace('"', '""', $schema) . '"."'
            . str_replace('"', '""', $this->connection->getTablePrefix() . $table) . '"';
    }

    /**
     * Get the base dump command arguments for PostgreSQL as a string.
     */
    protected function baseDumpCommand(): string
    {
        return 'pg_dump --no-owner --no-acl --host="${:HYPERVEL_LOAD_HOST}" --port="${:HYPERVEL_LOAD_PORT}" --username="${:HYPERVEL_LOAD_USER}" --dbname="${:HYPERVEL_LOAD_DATABASE}"';
    }

    /**
     * Get the base variables for a dump / load command.
     */
    #[Override]
    protected function baseVariables(#[SensitiveParameter] array $config): array
    {
        $config['host'] ??= '';

        $variables = [
            'HYPERVEL_LOAD_HOST' => is_array($config['host']) ? array_first($config['host']) : $config['host'],
            'HYPERVEL_LOAD_PORT' => $config['connect_via_port'] ?? $config['port'] ?? '',
            'HYPERVEL_LOAD_USER' => $config['username'] ?? '',
            'PGPASSWORD' => $config['password'] ?? '',
        ];

        $variables += PostgresConnector::sslEnvironment($config);
        $variables['HYPERVEL_LOAD_DATABASE'] = $config['connect_via_database'] ?? $config['database'];

        return array_map(strval(...), $variables);
    }
}
