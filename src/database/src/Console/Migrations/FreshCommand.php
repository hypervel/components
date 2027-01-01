<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Support\Arr;
use RuntimeException;

use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function is_file;

class FreshCommand extends BaseCommand
{
    use ConfirmableTrait;
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'migrate:fresh
                    {--database= : The default database connection to use}
                    {--drop-views : Drop all tables and views}
                    {--drop-types : Drop all tables and types (Postgres only)}
                    {--force : Force the operation to run when in production}
                    {--path=* : The path(s) to the migrations files to be executed}
                    {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}
                    {--schema-path= : The path to a schema dump file}
                    {--schema-only : Only load the schema dump without running any migrations}
                    {--seed : Indicates if the seed task should be re-run}
                    {--seeder= : The class name of the root seeder}
                    {--step : Force the migrations to be run so they can be rolled back individually}';

    /**
     * The console command description.
     */
    protected string $description = 'Drop all tables from migration connections and re-run all migrations';

    /**
     * Create a new fresh command instance.
     */
    public function __construct(Migrator $migrator)
    {
        parent::__construct();

        $this->migrator = $migrator;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $database = $this->optionString('database');
        $schemaPath = $this->optionString('schema-path');
        // A blank seeder must stop the command before any table is dropped.
        $this->optionString('seeder');
        $paths = $this->getMigrationPaths();
        // A schema-only refresh loads one dump and runs no migrations, so only that connection is rebuilt.
        $connections = $this->migrator->getMigrationConnections($this->option('schema-only') ? [] : $paths, $database);

        if ($this->option('schema-only')) {
            // Check the dump before any database is created or wiped. Migrate then loads this exact file.
            $schemaPath ??= $this->defaultSchemaPath($connections[0]);

            if (! is_file($schemaPath)) {
                $this->components->error("Schema dump [{$schemaPath}] does not exist.");

                return self::FAILURE;
            }
        }

        $missingDatabases = $this->inspectMigrationConnections($connections);
        $preExistingConnections = array_values(array_diff($connections, array_keys($missingDatabases)));

        if ($preExistingConnections !== []) {
            $this->components->warn('The following database connections will be wiped:');
            $this->components->bulletList($preExistingConnections);
        }

        if ($missingDatabases !== []) {
            $this->components->warn('The following database connections will be created:');
            $this->components->bulletList(array_map(strval(...), array_keys($missingDatabases)));
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->createMissingDatabases($missingDatabases);

        foreach ($preExistingConnections as $connection) {
            $this->components->task("Dropping all tables on [{$connection}]", function () use ($connection): bool {
                if ($this->callSilent('db:wipe', Arr::exceptValues([
                    '--database' => $connection,
                    '--drop-views' => $this->option('drop-views'),
                    '--drop-types' => $this->option('drop-types'),
                    '--force' => true,
                ], [null, false, []], strict: true)) !== self::SUCCESS) {
                    throw new RuntimeException("Database wipe failed for connection [{$connection}].");
                }

                return true;
            });
        }

        FreshDatabaseConnections::current()?->record(
            $this->hypervel->make('db'),
            $connections,
            $this->option('drop-views'),
            $this->option('drop-types'),
        );

        $this->newLine();

        if ($this->call('migrate', Arr::exceptValues([
            '--database' => $database,
            '--path' => $this->input->getOption('path'),
            '--realpath' => $this->input->getOption('realpath'),
            '--schema-path' => $schemaPath,
            '--schema-only' => $this->option('schema-only'),
            '--force' => true,
            '--step' => $this->option('step'),
        ], [null, false, []], strict: true)) !== self::SUCCESS) {
            throw new RuntimeException('Migration command failed while refreshing the databases.');
        }

        if ($this->hypervel->bound(Dispatcher::class)) {
            $events = $this->hypervel->make(Dispatcher::class);

            if ($events->hasListeners(DatabaseRefreshed::class)) {
                $events->dispatch(new DatabaseRefreshed($database, $this->needsSeeding()));
            }
        }

        if ($this->needsSeeding()) {
            $this->runSeeder($database);
        }

        return self::SUCCESS;
    }

    /**
     * Determine if the developer has requested database seeding.
     */
    protected function needsSeeding(): bool
    {
        return $this->option('seed') || $this->optionString('seeder') !== null;
    }

    /**
     * Run the database seeder command.
     */
    protected function runSeeder(?string $database): void
    {
        if ($this->call('db:seed', Arr::whereNotNull([
            '--database' => $database,
            '--class' => $this->optionString('seeder') ?? 'Database\Seeders\DatabaseSeeder',
            '--force' => true,
        ])) !== self::SUCCESS) {
            throw new RuntimeException('Database seeding failed after the databases were refreshed.');
        }
    }
}
