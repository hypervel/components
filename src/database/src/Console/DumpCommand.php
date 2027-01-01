<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Events\MigrationsPruned;
use Hypervel\Database\Events\SchemaDumped;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\Schema\SchemaState;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Config;

use function dirname;

class DumpCommand extends Command
{
    use Prohibitable;

    /**
     * The console command name.
     */
    protected ?string $signature = 'schema:dump
                {--database= : The database connection to use}
                {--path= : The path where the schema dump file should be stored}
                {--prune : Delete all existing migration files}
                {--without-migration-data : Dump the schema without the migration data}';

    /**
     * The console command description.
     */
    protected string $description = 'Dump the given database schema';

    /**
     * Execute the console command.
     */
    public function handle(ConnectionResolverInterface $connections, Dispatcher $dispatcher): int
    {
        $path = $this->optionString('path');

        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        // Dump the connection that migrations run on, which `migrate` loads the dump into.
        $connection = $connections->connection(
            Migrator::resolveMigrationConnectionName($this->input->getOption('database'))
        );

        $this->schemaState($connection)->dump(
            $connection,
            $path = $this->path($connection, $path)
        );

        if ($dispatcher->hasListeners(SchemaDumped::class)) {
            $dispatcher->dispatch(new SchemaDumped($connection, $path));
        }

        $info = 'Database schema dumped';

        if ($this->option('prune')) {
            (new Filesystem)->deleteDirectory(
                $path = database_path('migrations'),
                preserve: false
            );

            $info .= ' and pruned';

            if ($dispatcher->hasListeners(MigrationsPruned::class)) {
                $dispatcher->dispatch(new MigrationsPruned($connection, $path));
            }
        }

        $this->components->info($info . ' successfully.');

        return self::SUCCESS;
    }

    /**
     * Create a schema state instance for the given connection.
     */
    protected function schemaState(Connection $connection): SchemaState
    {
        $migrationTable = Config::string('database.migrations.table');

        if ($this->option('without-migration-data')) {
            $migrationTable = null;
        }

        return $connection->getSchemaState()
            ->withMigrationTable($migrationTable)
            ->handleOutputUsing(function ($type, $buffer) {
                $this->output->write($buffer);
            });
    }

    /**
     * Get the path that the dump should be written to.
     *
     * @param null|string $path the supplied path, or null for the connection's default dump
     */
    protected function path(Connection $connection, ?string $path): string
    {
        return tap($path ?? database_path('schema/' . $connection->getName() . '-schema.sql'), function ($path) {
            (new Filesystem)->ensureDirectoryExists(dirname($path));
        });
    }
}
