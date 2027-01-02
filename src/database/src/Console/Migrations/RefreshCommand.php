<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Events\DatabaseRefreshed;
use Hypervel\Support\Arr;
use RuntimeException;

class RefreshCommand extends Command
{
    use ConfirmableTrait;
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'migrate:refresh
                    {--database= : The database connection to use}
                    {--force : Force the operation to run when in production}
                    {--path=* : The path(s) to the migrations files to be executed}
                    {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}
                    {--seed : Indicates if the seed task should be re-run}
                    {--seeder= : The class name of the root seeder}
                    {--step= : The number of migrations to be reverted & re-run}';

    /**
     * The console command description.
     */
    protected string $description = 'Reset and re-run all migrations';

    /**
     * Execute the console command.
     *
     * @throws RuntimeException
     */
    public function handle(): int
    {
        $database = $this->optionString('database');
        $path = $this->optionStrings('path');

        // A step that cannot be read must stop the command. Treating it as absent would reset every migration.
        $step = $this->optionInteger('step', minimum: 1);

        // A blank seeder must stop the command before any migration is rolled back.
        $this->optionString('seeder');

        if ($this->isProhibited() || ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        if ($step !== null) {
            $this->runRollback($database, $path, $step);
        } else {
            $this->runReset($database, $path);
        }

        // The refresh command is essentially just a brief aggregate of a few other of
        // the migration commands and just provides a convenient wrapper to execute
        // them in succession. We'll also see if we need to re-seed the database.
        if ($this->call('migrate', Arr::exceptValues([
            '--database' => $database,
            '--path' => $path,
            '--realpath' => $this->input->getOption('realpath'),
            '--force' => true,
        ], [null, false, []], strict: true)) !== self::SUCCESS) {
            throw new RuntimeException('Migration command failed while refreshing the database.');
        }

        if ($this->hypervel->bound(Dispatcher::class)) {
            $events = $this->hypervel->make(Dispatcher::class);

            if ($events->hasListeners(DatabaseRefreshed::class)) {
                $events->dispatch(new DatabaseRefreshed($database, $this->needsSeeding()));
            }
        }

        if ($this->needsSeeding()) {
            $this->runSeeder($database);
        }

        return self::SUCCESS;
    }

    /**
     * Run the rollback command.
     *
     * @param list<string> $path
     *
     * @throws RuntimeException
     */
    protected function runRollback(?string $database, array $path, int $step): void
    {
        if ($this->call('migrate:rollback', Arr::exceptValues([
            '--database' => $database,
            '--path' => $path,
            '--realpath' => $this->input->getOption('realpath'),
            '--step' => $step,
            '--force' => true,
        ], [null, false, []], strict: true)) !== self::SUCCESS) {
            throw new RuntimeException('Migration rollback failed while refreshing the database.');
        }
    }

    /**
     * Run the reset command.
     *
     * @param list<string> $path
     *
     * @throws RuntimeException
     */
    protected function runReset(?string $database, array $path): void
    {
        if ($this->call('migrate:reset', Arr::exceptValues([
            '--database' => $database,
            '--path' => $path,
            '--realpath' => $this->input->getOption('realpath'),
            '--force' => true,
        ], [null, false, []], strict: true)) !== self::SUCCESS) {
            throw new RuntimeException('Migration reset failed while refreshing the database.');
        }
    }

    /**
     * Determine if the developer has requested database seeding.
     */
    protected function needsSeeding(): bool
    {
        return $this->option('seed') || $this->optionString('seeder') !== null;
    }

    /**
     * Run the database seeder command.
     *
     * @throws RuntimeException
     */
    protected function runSeeder(?string $database): void
    {
        if ($this->call('db:seed', Arr::whereNotNull([
            '--database' => $database,
            '--class' => $this->optionString('seeder') ?? 'Database\Seeders\DatabaseSeeder',
            '--force' => true,
        ])) !== self::SUCCESS) {
            throw new RuntimeException('Database seeding failed after the database was refreshed.');
        }
    }
}
