<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use Hypervel\Testbench\Foundation\Console\Actions\GeneratesFile;
use InvalidArgumentException;

use function Hypervel\Filesystem\join_paths;
use function is_string;
use function realpath;
use function trim;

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
        $to = join_paths($databasePath, $this->databaseName());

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
        $database = $this->option('database');
        $name = is_string($database) ? Str::chopEnd($database, '.sqlite') : '';
        if (trim($name) === '') {
            throw new InvalidArgumentException('Supply a SQLite filename for --database or omit the option.');
        }

        return $name . '.sqlite';
    }
}
