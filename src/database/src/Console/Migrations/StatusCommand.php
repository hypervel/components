<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Database\Migrations\Migrator;
use Override;

use function array_filter;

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
        $database = $this->optionString('database');
        $paths = $this->getMigrationPaths();

        // A bare --pending only filters the list. A value is the exit code to return while migrations are pending.
        $pending = $this->option('pending');
        $pendingOnly = $pending !== false;
        $pendingExitCode = $pending === false || $pending === null
            ? null
            : $this->optionInteger('pending', minimum: 1, maximum: 255);

        return $this->migrator->usingConnection($database, function () use ($paths, $pendingOnly, $pendingExitCode) {
            if (! $this->migrator->repositoryExists()) {
                $this->components->error('Migration table not found.');

                return self::FAILURE;
            }

            $migrations = $this->getStatusFor($this->migrator->getRepository()->getMigrationBatches(), $paths);

            if ($pendingOnly) {
                $migrations = array_filter($migrations, static fn (array $migration): bool => $migration['status'] === 'pending');
            }

            if ($migrations !== []) {
                $this->newLine();

                $this->components->twoColumnDetail('<fg=gray>Migration name</>', '<fg=gray>Batch / Status</>');

                foreach ($migrations as $migration) {
                    $this->components->twoColumnDetail($migration['name'], match ($migration['status']) {
                        'ran' => '[' . $migration['batch'] . '] <fg=green;options=bold>Ran</>',
                        'skipped' => '<fg=gray;options=bold>Skipped</>',
                        'pending' => '<fg=yellow;options=bold>Pending</>',
                    });
                }

                $this->newLine();
            } elseif ($pendingOnly) {
                $this->components->info('No pending migrations');
            } else {
                $this->components->info('No migrations found');
            }

            // An exit code implies the filter, so any row left is a pending migration.
            return $pendingExitCode !== null && $migrations !== [] ? $pendingExitCode : self::SUCCESS;
        });
    }

    /**
     * Get the status of each migration file, in the order the migrator runs them.
     *
     * @param array<string, int|numeric-string> $batches the batch of every completed migration, by name
     * @param string[] $paths
     * @return list<array{name: string, status: 'pending'|'ran'|'skipped', batch: null|int|numeric-string}>
     */
    protected function getStatusFor(array $batches, array $paths): array
    {
        $hasPending = false;
        $statuses = [];

        foreach ($this->migrator->getMigrationFiles($paths) as $migration) {
            $migrationName = $this->migrator->getMigrationName($migration);

            if (isset($batches[$migrationName])) {
                $status = 'ran';
            } elseif (! $hasPending && $this->migrator->shouldSkip($migration)) {
                $status = 'skipped';
            } else {
                $hasPending = true;

                $status = 'pending';
            }

            $statuses[] = ['name' => $migrationName, 'status' => $status, 'batch' => $batches[$migrationName] ?? null];
        }

        return $statuses;
    }
}
