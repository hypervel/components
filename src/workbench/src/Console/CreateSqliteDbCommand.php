<?php

declare(strict_types=1);

namespace Hypervel\Workbench\Console;

use Hypervel\Console\Command;

class CreateSqliteDbCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'workbench:create-sqlite-db
                                {--database=database.sqlite : Set the database name}
                                {--force : Overwrite the database file}
                                {--pretend : Outputs the operations but will not execute anything}';

    protected string $description = 'Create sqlite database file';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->call('package:create-sqlite-db', [
            '--database' => $this->option('database'),
            '--force' => $this->option('force'),
            '--pretend' => $this->option('pretend'),
        ]);
    }
}
