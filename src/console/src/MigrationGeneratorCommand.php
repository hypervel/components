<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Filesystem\Filesystem;
use Symfony\Component\Console\Input\InputOption;

use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;

abstract class MigrationGeneratorCommand extends Command
{
    use InteractsWithModules;

    /**
     * Create a new migration generator command instance.
     */
    public function __construct(
        protected Filesystem $files
    ) {
        parent::__construct();

        // Added to the definition so every subclass has it, however it declares its own options.
        $this->getDefinition()->addOption(new InputOption(
            'module',
            'M',
            InputOption::VALUE_REQUIRED,
            'The module to create the migration in'
        ));
    }

    /**
     * Get the migration table name.
     */
    abstract protected function migrationTableName(): string;

    /**
     * Get the path to the migration stub file.
     */
    abstract protected function migrationStubFile(): string;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $table = $this->migrationTableName();

        if ($this->migrationExists($table)) {
            $this->components->error('Migration already exists.');

            return self::FAILURE;
        }

        $this->createBaseMigration($table);

        return self::SUCCESS;
    }

    /**
     * Create the missing table migrations and report whether any were written.
     *
     * @param array<string, string> $stubs stub paths keyed by table name
     */
    protected function createMissingMigrations(array $stubs): bool
    {
        $created = false;

        foreach ($stubs as $table => $stub) {
            if ($this->migrationExists($table)) {
                $this->components->warn("Migration for [{$table}] table already exists.");
                continue;
            }

            $this->createBaseMigration($table, $stub);
            $created = true;
        }

        return $created;
    }

    /**
     * Create a base migration file for the table.
     */
    protected function createBaseMigration(string $table, ?string $stubPath = null): string
    {
        $path = $this->hypervel->make('migration.creator')->create(
            'create_' . $table . '_table',
            $this->migrationPath(),
            $table,
            true,
            $stubPath ?? $this->migrationStubFile(),
        );

        $this->components->info("Migration [{$path}] created successfully.");

        return $path;
    }

    /**
     * Determine whether a migration for the table already exists.
     */
    protected function migrationExists(string $table): bool
    {
        return $this->files->glob(
            join_paths(glob_quote($this->migrationPath()), '*_*_*_*_create_' . glob_quote($table) . '_table.php')
        ) !== [];
    }

    /**
     * Get the directory that holds the migration: the selected module's, or the application's.
     */
    protected function migrationPath(): string
    {
        if ($module = $this->localModule()) {
            return $this->hypervel->make(GeneratorPaths::class)->migrationDirectory($module);
        }

        return $this->hypervel->databasePath('migrations');
    }
}
