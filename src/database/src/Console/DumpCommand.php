<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Events\MigrationsPruned;
use Hypervel\Database\Events\SchemaDumped;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Database\Schema\SchemaState;
use Hypervel\Filesystem\Filesystem;

use function dirname;
use function realpath;
use function str_starts_with;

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
    public function handle(
        ConnectionResolverInterface $connections,
        Dispatcher $dispatcher,
        Repository $config,
        Filesystem $files,
        MigrationTarget $target,
    ): int {
        $path = $this->optionString('path');

        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        // Dump the connection that migrations run on, which `migrate` loads the dump into.
        $connection = $connections->connection(
            $target->resolve($this->optionString('database'))
        );

        $path ??= $this->hypervel->databasePath('schema/' . $connection->getName() . '-schema.sql');
        $migrations = $this->hypervel->databasePath('migrations');

        $files->ensureDirectoryExists(dirname($path));

        if ($this->option('prune') && ($pruned = realpath($migrations)) !== false) {
            // Pruning removes the whole directory, so a dump written inside it, directly or through a link,
            // would be deleted with the migrations.
            $destination = ($existing = realpath($path)) === false ? realpath(dirname($path)) : dirname($existing);

            if (str_starts_with($destination . DIRECTORY_SEPARATOR, $pruned . DIRECTORY_SEPARATOR)) {
                $this->fail("The dump path [{$path}] is inside [{$migrations}], which --prune removes. Choose a path outside it.");
            }
        }

        $this->schemaState($connection, $config->string('database.migrations.table'))->dump($connection, $path);

        if ($dispatcher->hasListeners(SchemaDumped::class)) {
            $dispatcher->dispatch(new SchemaDumped($connection, $path));
        }

        $info = 'Database schema dumped';

        if ($this->option('prune')) {
            $files->deleteDirectory($migrations);

            // A missing directory has nothing to prune, so only one that is still there is a failure.
            if ($files->isDirectory($migrations)) {
                $this->fail("The schema was dumped, but the migrations in [{$migrations}] could not be removed.");
            }

            $info .= ' and pruned';

            if ($dispatcher->hasListeners(MigrationsPruned::class)) {
                $dispatcher->dispatch(new MigrationsPruned($connection, $migrations));
            }
        }

        $this->components->info($info . ' successfully.');

        return self::SUCCESS;
    }

    /**
     * Create a schema state instance for the given connection.
     */
    protected function schemaState(Connection $connection, string $migrationTable): SchemaState
    {
        return $connection->getSchemaState()
            ->withMigrationTable($this->option('without-migration-data') ? null : $migrationTable)
            ->handleOutputUsing(function ($type, $buffer) {
                $this->output->write($buffer);
            });
    }
}
