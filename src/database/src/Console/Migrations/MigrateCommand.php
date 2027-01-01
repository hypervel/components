<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\ConfirmableTrait;
use Hypervel\Contracts\Console\Isolatable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\Events\SchemaLoaded;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Support\Arr;
use RuntimeException;
use Throwable;

use function array_keys;
use function array_map;
use function assert;
use function Hypervel\Prompts\confirm;
use function implode;
use function is_file;
use function sprintf;

class MigrateCommand extends BaseCommand implements Isolatable
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'migrate {--database= : The default database connection to use}
                {--force : Force the operation to run when in production}
                {--path=* : The path(s) to the migrations files to be executed}
                {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}
                {--schema-path= : The path to a schema dump file}
                {--schema-only : Only load the schema dump without running any migrations}
                {--pretend : Dump the SQL queries that would be run}
                {--seed : Indicates if the seed task should be re-run}
                {--seeder= : The class name of the root seeder}
                {--step : Force the migrations to be run so they can be rolled back individually}
                {--graceful : Return a successful exit code even if migrating or seeding fails}';

    /**
     * The console command description.
     */
    protected string $description = 'Run the database migrations';

    /**
     * The event dispatcher instance.
     */
    protected Dispatcher $dispatcher;

    /**
     * Create a new migration command instance.
     */
    public function __construct(Migrator $migrator, Dispatcher $dispatcher)
    {
        parent::__construct();

        $this->migrator = $migrator;
        $this->dispatcher = $dispatcher;
    }

    /**
     * Execute the console command.
     *
     * @throws Throwable
     */
    public function handle(): int
    {
        // A blank path is a mistake in the command, so it fails before the prompt and whatever --graceful allows.
        $database = $this->optionString('database');
        $this->optionStrings('path');
        $this->optionString('schema-path');
        $seeder = $this->optionString('seeder');

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        try {
            $this->runMigrations($database, $seeder);
        } catch (Throwable $e) {
            // A canceled run is not an error to report as success.
            if ($this->option('graceful') && ! Coroutine::causedByCancellation($e)) {
                $this->components->warn($e->getMessage());

                return self::SUCCESS;
            }

            throw $e;
        }

        return self::SUCCESS;
    }

    /**
     * Run the pending migrations.
     *
     * @throws RuntimeException
     */
    protected function runMigrations(?string $database, ?string $seeder): void
    {
        $paths = $this->getMigrationPaths();
        // A schema-only run loads one dump and runs no migrations, so only that connection is prepared.
        $connections = $this->migrator->getMigrationConnections(
            $this->option('schema-only') ? [] : $paths,
            $database,
        );
        $missingDatabases = $this->inspectMigrationConnections($connections);

        if ($missingDatabases !== []) {
            if ($this->option('pretend')) {
                throw new RuntimeException(sprintf(
                    'Cannot pretend migrations because databases are missing for connections [%s].',
                    implode(', ', array_keys($missingDatabases)),
                ));
            }

            $this->authorizeMissingDatabases($missingDatabases);
            $this->createMissingDatabases($missingDatabases);
        }

        $this->migrator->usingConnection($database, function () use ($paths, $database) {
            $this->prepareDatabase($database);

            // Next, we will check to see if a path option has been defined. If it has
            // we will use the path relative to the root of this installation folder
            // so that migrations may be run for any path within the applications.
            if (! $this->option('schema-only')) {
                $this->migrator->setOutput($this->output)
                    ->run($paths, [
                        'pretend' => $this->option('pretend'),
                        'step' => $this->option('step'),
                    ]);
            }
        });

        // Leave the DDL connection scope before resolving the seeder's default.
        if (($this->option('seed') || $seeder !== null) && ! $this->option('pretend')) {
            if ($this->call('db:seed', Arr::whereNotNull([
                '--database' => $database,
                '--class' => $seeder ?? 'Database\Seeders\DatabaseSeeder',
                '--force' => true,
            ])) !== self::SUCCESS) {
                throw new RuntimeException('Database seeding failed after migrations ran.');
            }
        }
    }

    /**
     * Authorize creation of all missing migration databases.
     *
     * @param array<array-key, Throwable> $missingDatabases
     */
    protected function authorizeMissingDatabases(array $missingDatabases): void
    {
        if ($this->option('force')) {
            return;
        }

        $connections = array_map(strval(...), array_keys($missingDatabases));

        if ($this->option('no-interaction')) {
            throw new RuntimeException(sprintf(
                'Missing databases for connections [%s] cannot be created in non-interactive mode without --force.',
                implode(', ', $connections),
            ));
        }

        $this->components->warn('The following database connections do not have a reachable database:');
        $this->components->bulletList($connections);

        if (! confirm('Would you like to create the missing databases?', default: true)) {
            $this->components->info('Operation cancelled. No database was created.');

            throw new RuntimeException('Databases were not created. Aborting migration.');
        }
    }

    /**
     * Prepare the migration database for running.
     */
    protected function prepareDatabase(?string $database): void
    {
        if (! $this->migrator->repositoryExists()) {
            $this->components->info('Preparing database.');

            $this->components->task('Creating migration table', function () use ($database) {
                return $this->callSilent('migrate:install', Arr::whereNotNull([
                    '--database' => $database,
                ])) === 0;
            });

            $this->newLine();
        }

        if (! $this->migrator->hasRunAnyMigrations() && ! $this->option('pretend')) {
            $this->loadSchemaState($database);
        }
    }

    /**
     * Load the schema state to seed the initial database schema structure.
     */
    protected function loadSchemaState(?string $database): void
    {
        $connection = $this->migrator->resolveConnection($database);

        // First, we will make sure that the schema file exists before we proceed
        // any further. If not, we will just continue with the standard migration
        // operation as normal without errors.
        if (! is_file($path = $this->schemaPath($connection))) {
            // A schema-only run has nothing else to build the database from.
            if ($this->option('schema-only')) {
                throw new RuntimeException("Schema dump [{$path}] does not exist.");
            }

            return;
        }

        $this->components->info('Loading stored database schemas.');

        $this->components->task($path, function () use ($connection, $path) {
            // Since the schema file will create the "migrations" table and reload it to its
            // proper state, we need to delete it here so we don't get an error that this
            // table already exists when the stored database schema file gets executed.
            $this->migrator->deleteRepository();

            $connection->getSchemaState()->handleOutputUsing(function ($type, $buffer) {
                $this->output->write($buffer);
            })->load($path);
        });

        $this->newLine();

        // Finally, we will fire an event that this schema has been loaded so developers
        // can perform any post schema load tasks that are necessary in listeners for
        // this event, which may seed the database tables with some necessary data.
        if ($this->dispatcher->hasListeners(SchemaLoaded::class)) {
            $this->dispatcher->dispatch(new SchemaLoaded($connection, $path));
        }
    }

    /**
     * Get the path to the stored schema for the given connection.
     */
    protected function schemaPath(Connection $connection): string
    {
        if (($path = $this->optionString('schema-path')) !== null) {
            return $path;
        }

        // usingConnection() sets the routed name before loading a dump.
        $name = $this->migrator->getConnection();
        assert($name !== null);

        return $this->defaultSchemaPath($name);
    }
}
