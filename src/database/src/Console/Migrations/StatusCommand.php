<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Database\Migrations\Migrator;
use Hypervel\Support\Collection;
use Hypervel\Support\Stringable;
use Override;

use function count;
use function in_array;

class StatusCommand extends BaseCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'migrate:status
                    {--database= : The database connection to use}
                    {--pending= : Only list pending migrations}
                    {--path=* : The path(s) to the migrations files to use}
                    {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}';

    /**
     * The console command description.
     */
    protected string $description = 'Show the status of each migration';

    /**
     * Create a new migration status command instance.
     */
    public function __construct(Migrator $migrator)
    {
        parent::__construct();

        $this->migrator = $migrator;
    }

    /**
     * Configure the command's default values.
     */
    #[Override]
    protected function configureDefaults(): void
    {
        // Defaults to false (not null) so that handle() can distinguish "not passed
        // at all" from "passed with no value", which can't be expressed as a literal
        // boolean default in the signature above.
        $this->getDefinition()->getOption('pending')->setDefault(false);
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $paths = $this->getMigrationPaths();

        // A bare --pending only filters the list. A value is the exit code to return while migrations are pending.
        $pending = $this->option('pending');
        $pendingOnly = $pending !== false;
        $pendingExitCode = $pending === false || $pending === null
            ? null
            : $this->optionInteger('pending', minimum: 1, maximum: 255);

        return $this->migrator->usingConnection($this->option('database'), function () use ($paths, $pendingOnly, $pendingExitCode) {
            if (! $this->migrator->repositoryExists()) {
                $this->components->error('Migration table not found.');

                return self::FAILURE;
            }

            $ran = $this->migrator->getRepository()->getRan();

            $batches = $this->migrator->getRepository()->getMigrationBatches();

            $migrations = $this->getStatusFor($ran, $batches, $paths)
                ->when($pendingOnly, fn ($collection) => $collection->filter(function ($migration) {
                    return (new Stringable($migration[1]))->contains('Pending');
                }));

            if (count($migrations) > 0) {
                $this->newLine();

                $this->components->twoColumnDetail('<fg=gray>Migration name</>', '<fg=gray>Batch / Status</>');

                $migrations
                    ->each(
                        fn ($migration) => $this->components->twoColumnDetail($migration[0], $migration[1])
                    );

                $this->newLine();
            } elseif ($pendingOnly) {
                $this->components->info('No pending migrations');
            } else {
                $this->components->info('No migrations found');
            }

            // An exit code implies the filter, so any row left is a pending migration.
            return $pendingExitCode !== null && $migrations->isNotEmpty() ? $pendingExitCode : self::SUCCESS;
        });
    }

    /**
     * Get the status for the given run migrations.
     *
     * @param array<int, string> $ran
     * @param array<string, int|numeric-string> $batches
     * @param string[] $paths
     * @return Collection<string, array{string, string}>
     */
    protected function getStatusFor(array $ran, array $batches, array $paths): Collection
    {
        $hasPending = false;

        return (new Collection($this->migrator->getMigrationFiles($paths)))
            ->map(function (string $migration) use ($ran, $batches, &$hasPending): array {
                $migrationName = $this->migrator->getMigrationName($migration);

                if (in_array($migrationName, $ran, true)) {
                    $status = '[' . $batches[$migrationName] . '] <fg=green;options=bold>Ran</>';
                } elseif (! $hasPending && $this->migrator->shouldSkip($migration)) {
                    $status = '<fg=gray;options=bold>Skipped</>';
                } else {
                    $hasPending = true;

                    $status = '<fg=yellow;options=bold>Pending</>';
                }

                return [$migrationName, $status];
            });
    }
}
