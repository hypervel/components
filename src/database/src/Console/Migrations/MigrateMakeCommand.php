<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function is_null;
use function is_string;
use function sprintf;
use function trim;

#[AsCommand(name: 'make:migration')]
class MigrateMakeCommand extends BaseCommand implements PromptsForMissingInput
{
    use InteractsWithModules;

    // Laravel's deprecated --fullpath option is intentionally not ported.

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

    // Laravel's obsolete Composer dependency is intentionally not ported;
    // migration creation no longer dumps autoload.

    /**
     * Create a new migration install command instance.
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
        // It's possible for the developer to specify the tables to modify in this
        // schema operation. The developer may also specify if this table needs
        // to be freshly created so we can create the appropriate migrations.
        $name = Str::snake(trim($this->input->getArgument('name')));

        $table = $this->input->getOption('table');

        $create = $this->input->getOption('create') ?: false;

        // If no table was given as an option but a create option is given then we
        // will use the "create" option as the table name. This allows the devs
        // to pass a table name into this option as a short-cut for creating.
        if (! $table && is_string($create)) {
            $table = $create;

            $create = true;
        }

        // Next, we will attempt to guess the table name if this the migration has
        // "create" in the name. This will allow us to provide a convenient way
        // of creating migrations that create new tables for the application.
        if (! $table) {
            [$table, $create] = TableGuesser::guess($name);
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
        if (! is_null($targetPath = $this->input->getOption('path'))) {
            return ! $this->usingRealPath()
                ? $this->hypervel->basePath() . '/' . $targetPath
                : $targetPath;
        }

        return $this->localModule()?->path('database/migrations') ?? parent::getMigrationPath();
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
