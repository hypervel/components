<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use Hypervel\Testbench\Foundation\Console\Actions\GeneratesFile;

use function Hypervel\Filesystem\join_paths;
use function realpath;
use function sprintf;

class CreateSqliteDbCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'package:create-sqlite-db
                                {--database=database.sqlite : Set the database name}
                                {--force : Overwrite the database file}
                                {--pretend : Outputs the operations but will not execute anything}';

    protected string $description = 'Create sqlite database file';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $filesystem): int
    {
        $databasePath = $this->hypervel->databasePath();

        /** @var bool $force */
        $force = $this->option('force');

        /** @var bool $pretending */
        $pretending = $this->option('pretend');

        if (! $pretending) {
            $filesystem->ensureDirectoryExists($databasePath);
        }

        $from = $filesystem->exists(join_paths($databasePath, 'database.sqlite.example'))
            ? join_paths($databasePath, 'database.sqlite.example')
            : (string) realpath(join_paths(__DIR__, 'Fixtures', 'database.sqlite.example'));

        $to = join_paths($databasePath, $this->databaseName());

        (new GeneratesFile(
            filesystem: $filesystem,
            components: $this->components,
            force: $force,
            pretending: $pretending,
        ))->handle($from, $to);

        return self::SUCCESS;
    }

    /**
     * Resolve the database name.
     */
    protected function databaseName(): string
    {
        /** @var null|string $database */
        $database = $this->option('database');

        if ($database === null || $database === '') {
            $database = 'database';
        }

        return sprintf('%s.sqlite', Str::before((string) $database, '.sqlite'));
    }
}
