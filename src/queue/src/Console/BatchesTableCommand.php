<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\MigrationGeneratorCommand;
use Symfony\Component\Console\Attribute\AsCommand;

use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;

#[AsCommand(name: 'make:queue-batches-table', aliases: ['queue:batches-table'])]
class BatchesTableCommand extends MigrationGeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:queue-batches-table';

    /**
     * The console command name aliases.
     *
     * @var string[]
     */
    protected array $aliases = ['queue:batches-table'];

    /**
     * The console command description.
     */
    protected string $description = 'Create migrations for the batch database tables';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $config = $this->hypervel->make('config');
        $created = $this->createMissingMigrations([
            $this->migrationTableName() => $this->migrationStubFile(),
            $config->string('queue.batching.results_table') => __DIR__ . '/stubs/batch-results.stub',
            $config->string('queue.batching.deletions_table') => __DIR__ . '/stubs/batch-deletions.stub',
        ]);

        if (! $created) {
            $this->components->error('Migrations already exist.');

            return self::FAILURE;
        }

        $this->components->info('Migrations created successfully.');

        return self::SUCCESS;
    }

    /**
     * Get the migration table name.
     */
    protected function migrationTableName(): string
    {
        return $this->hypervel->make('config')->string('queue.batching.table');
    }

    /**
     * Get the path to the migration stub file.
     */
    protected function migrationStubFile(): string
    {
        return __DIR__ . '/stubs/batches.stub';
    }

    /**
     * Determine whether a migration for the table already exists.
     */
    protected function migrationExists(string $table): bool
    {
        if ($table !== 'job_batches') {
            return parent::migrationExists($table);
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ([
            join_paths(glob_quote($this->migrationPath()), '*_*_*_*_create_' . $table . '_table.php'),
            // Laravel applications may keep job_batches in the bundled jobs migration.
            join_paths(glob_quote($this->migrationPath()), '0001_01_01_000002_create_jobs_table.php'),
        ] as $path) {
            if ($this->matchingMigrationFiles($path) !== []) {
                return true;
            }
        }

        return false;
    }
}
