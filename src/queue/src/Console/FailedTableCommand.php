<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\MigrationGeneratorCommand;
use Symfony\Component\Console\Attribute\AsCommand;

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
}
