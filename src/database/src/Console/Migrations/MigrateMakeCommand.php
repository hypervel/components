<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Console\GeneratorPaths;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Support\Str;

use function ltrim;
use function sprintf;
use function trim;

class MigrateMakeCommand extends BaseCommand implements PromptsForMissingInput
{
    use InteractsWithModules;

    /**
     * The console command signature.
     */
    protected ?string $signature = 'make:migration {name : The name of the migration}
        {--create= : The table to be created}
        {--table= : The table to migrate}
        {--path= : The location where the migration file should be created}
        {--M|module= : The module to create the migration in}
        {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new migration file';

    /**
     * The migration creator instance.
     */
    protected MigrationCreator $creator;

    /**
     * Create a new migration make command instance.
     */
    public function __construct(MigrationCreator $creator)
    {
        parent::__construct();

        $this->creator = $creator;
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $name = Str::snake(trim($this->argument('name')));
        $table = $this->optionString('table');
        $createTable = $this->optionString('create');

        if ($createTable !== null && $table !== null) {
            $this->fail('Use --create for a new table or --table for an existing one.');
        }

        if ($createTable === null && $table === null) {
            [$table, $create] = TableGuesser::guess($name) ?? [null, false];
        } else {
            $table ??= $createTable;
            $create = $createTable !== null;
        }

        $this->writeMigration($name, $table, $create);
    }

    /**
     * Write the migration file to disk.
     */
    protected function writeMigration(string $name, ?string $table, bool $create): void
    {
        $file = $this->creator->create(
            $name,
            $this->getMigrationPath(),
            $table,
            $create
        );

        $this->components->info(sprintf('Migration [%s] created successfully.', $file));
    }

    /**
     * Get migration path (either specified by '--path' option, the selected module's, or default location).
     */
    protected function getMigrationPath(): string
    {
        $paths = $this->hypervel->make(GeneratorPaths::class);
        $target = $this->optionString('path');
        if ($target === null) {
            return $paths->migrationDirectory($this->localModule());
        }

        if ($this->optionString('module') !== null) {
            $this->fail('Choose either --module or --path for the migration directory.');
        }

        $path = $this->usingRealPath() ? $target : $paths->root . '/' . ltrim($target, '/');
        $paths->ensureDestination($path);

        return $path;
    }

    /**
     * Prompt for missing input arguments using the returned questions.
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'name' => ['What should the migration be named?', 'E.g. create_flights_table'],
        ];
    }
}
