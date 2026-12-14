<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\MigrationGeneratorCommand;
use Symfony\Component\Console\Attribute\AsCommand;

use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;

#[AsCommand(name: 'make:queue-failed-table', aliases: ['queue:failed-table'])]
class FailedTableCommand extends MigrationGeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:queue-failed-table';

    /**
     * The console command name aliases.
     *
     * @var string[]
     */
    protected array $aliases = ['queue:failed-table'];

    /**
     * The console command description.
     */
    protected string $description = 'Create a migration for the failed queue jobs database table';

    /**
     * Get the migration table name.
     */
    protected function migrationTableName(): string
    {
        return $this->hypervel->make('config')->string('queue.failed.table');
    }

    /**
     * Get the path to the migration stub file.
     */
    protected function migrationStubFile(): string
    {
        return __DIR__ . '/stubs/failed_jobs.stub';
    }

    /**
     * Determine whether a migration for the table already exists.
     */
    protected function migrationExists(string $table): bool
    {
        if ($table !== 'failed_jobs') {
            return parent::migrationExists($table);
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ([
            join_paths(glob_quote($this->migrationPath()), '*_*_*_*_create_' . $table . '_table.php'),
            // Laravel applications may keep failed_jobs in the bundled jobs migration.
            join_paths(glob_quote($this->migrationPath()), '0001_01_01_000002_create_jobs_table.php'),
        ] as $path) {
            if ($this->matchingMigrationFiles($path) !== []) {
                return true;
            }
        }

        return false;
    }
}
