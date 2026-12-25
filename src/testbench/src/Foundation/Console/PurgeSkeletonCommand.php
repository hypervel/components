<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Testbench\Contracts\Config as ConfigContract;
use Hypervel\Testbench\Foundation\Actions\DeleteVendorSymlink;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\Workbench\Actions\RemoveAssetSymlinkFolders;
use Throwable;

use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;
use function str_contains;

class PurgeSkeletonCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'package:purge-skeleton
                                {--pretend : Outputs the operations but will not execute anything}';

    protected string $description = 'Purge skeleton folder to original state';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $filesystem, ConfigContract $config): int
    {
        /** @var bool $pretending */
        $pretending = $this->option('pretend');

        $failed = false;

        $run = function (callable $action) use (&$failed): void {
            try {
                $action();
            } catch (Throwable $throwable) {
                $failed = true;
                $this->components?->error($throwable->getMessage());
            }
        };

        $runCommand = new Actions\RunCommand(
            console: $this,
            components: $this->components,
            pretending: $pretending,
        );

        foreach (['config:clear', 'event:clear', 'route:clear', 'view:clear'] as $command) {
            $run(static fn () => $runCommand->handle($command));
        }

        // The symlink removals report nothing, so a dry run skips them rather than describing them.
        if (! $pretending) {
            $run(static fn () => (new RemoveAssetSymlinkFolders($filesystem, $config))->handle());
        }

        ['files' => $files, 'directories' => $directories] = $config->getPurgeAttributes();

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (selects the environment file to delete)
        $environmentFile = Env::get('TESTBENCH_ENVIRONMENT_FILENAME', '.env');

        $run(fn () => (new Actions\DeleteFiles(
            filesystem: $filesystem,
            pretending: $pretending,
        ))->handle(
            (new Collection([
                $environmentFile,
                "{$environmentFile}.backup",
                join_paths('bootstrap', 'cache', 'testbench.yaml'),
                join_paths('bootstrap', 'cache', 'testbench.yaml.backup'),
                // @phpstan-ignore argument.type (the variable holds the environment file name)
            ]))->map(fn (string $file) => $this->hypervel->basePath($file))
        ));

        $run(fn () => (new Actions\DeleteFiles(
            filesystem: $filesystem,
            pretending: $pretending,
        ))->handle(
            (new LazyCollection(function () use ($filesystem) {
                yield $this->hypervel->databasePath('database.sqlite');
                yield $filesystem->glob(glob_quote($this->hypervel->basePath('routes')) . '/testbench-*.php') ?: [];
                yield $filesystem->glob(glob_quote($this->hypervel->storagePath('app/public')) . '/*') ?: [];
                yield $filesystem->glob(glob_quote($this->hypervel->storagePath('app')) . '/*') ?: [];
                yield $filesystem->glob(glob_quote($this->hypervel->storagePath('framework/sessions')) . '/*') ?: [];
            }))->flatten()
        ));

        $run(fn () => (new Actions\DeleteFiles(
            filesystem: $filesystem,
            components: $this->components,
            pretending: $pretending,
        ))->handle(
            (new LazyCollection($files))
                ->map(fn (string $file) => str_contains($file, '*')
                    ? ($filesystem->glob(join_paths(glob_quote($this->hypervel->basePath()), $file)) ?: [])
                    : $this->hypervel->basePath($file))
                ->flatten()
        ));

        $run(fn () => (new Actions\DeleteDirectories(
            filesystem: $filesystem,
            components: $this->components,
            pretending: $pretending,
        ))->handle(
            (new Collection($directories))
                ->map(fn (string $directory) => str_contains($directory, '*')
                    ? ($filesystem->glob(join_paths(glob_quote($this->hypervel->basePath()), $directory)) ?: [])
                    : $this->hypervel->basePath($directory))
                ->flatten()
        ));

        if (! $pretending) {
            TerminatingConsole::before(function (): void {
                (new DeleteVendorSymlink)->handle($this->hypervel);
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
