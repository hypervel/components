<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use Hypervel\Testbench\Foundation\Console\Actions\DeleteFiles;
use InvalidArgumentException;

use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;
use function is_string;
use function trim;

class DropSqliteDbCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'package:drop-sqlite-db
                                {--database=database.sqlite : Set the database name}
                                {--all : Delete all SQLite databases}
                                {--pretend : Outputs the operations but will not execute anything}';

    protected string $description = 'Drop sqlite database file';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $filesystem): int
    {
        /** @var bool $pretending */
        $pretending = $this->option('pretend');

        $databasePath = $this->hypervel->databasePath();

        (new DeleteFiles(
            filesystem: $filesystem,
            components: $this->components,
            pretending: $pretending,
        ))->handle(
            match ($this->option('all')) {
                true => $filesystem->glob(glob_quote($databasePath) . '/*.sqlite') ?: [],
                default => [join_paths($databasePath, $this->databaseName())],
            }
        );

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
