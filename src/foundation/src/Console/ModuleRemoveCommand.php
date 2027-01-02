<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\ModuleRegistry;

use function Hypervel\Prompts\confirm;
use function implode;
use function in_array;
use function realpath;
use function str_starts_with;

class ModuleRemoveCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'module:remove
                    {name : The name of the module}
                    {--force : Remove the module without confirmation}';

    /**
     * The console command description.
     */
    protected string $description = 'Remove a local module from the application';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $files, ModuleRegistry $registry, Composer $composer): int
    {
        $name = (string) $this->argument('name');
        $module = $registry->find($name);

        if ($module === null) {
            $this->components->error("Module [{$name}] is not installed.");

            return self::FAILURE;
        }

        if (! $module->local) {
            $this->components->error(
                "Module [{$module->name}] is installed as a vendor package. Remove it with [composer remove {$module->package}]."
            );

            return self::FAILURE;
        }

        $root = realpath($this->hypervel->projectPath());
        if ($module->path() === $root) {
            $this->components->error("Module [{$module->name}] is the root package and cannot be removed.");

            return self::FAILURE;
        }

        if ($root === false || ! str_starts_with($module->path(), $root . DIRECTORY_SEPARATOR)) {
            $this->components->error(
                "Module [{$module->name}] is outside the application at [{$module->path()}]. Remove it with [composer remove {$module->package}] and delete the directory yourself."
            );

            return self::FAILURE;
        }

        $dependents = [];

        foreach ($registry->all() as $other) {
            if (in_array($module->name, $other->requires, true)
                || in_array($module->name, $other->devRequires, true)) {
                $dependents[] = $other->name;
            }
        }

        if ($dependents !== []) {
            $this->components->error(
                "Module [{$module->name}] cannot be removed because it is required by: " . implode(', ', $dependents) . '.'
            );

            return self::FAILURE;
        }

        if (! $this->option('force') && ! confirm(
            "Remove module [{$module->name}]? This will delete [{$module->path()}] and leave its database tables untouched.",
            default: false,
        )) {
            $this->components->warn('Command cancelled.');

            return self::FAILURE;
        }

        $composerOutput = '';

        // Run Composer before deleting the directory; hide its output unless it fails because
        // package:discover runs before the directory is removed and would warn it is uninstalled.
        $removed = $composer->removePackages(
            [$module->package],
            output: function (string $type, string $line) use (&$composerOutput): void {
                $composerOutput .= $line;
            },
        );

        if (! $removed) {
            if ($composerOutput !== '') {
                $this->output->write($composerOutput);
            }

            $this->components->error("Failed to remove [{$module->package}] with Composer.");

            return self::FAILURE;
        }

        if (! $files->deleteDirectory($module->path())) {
            $this->components->error(
                "Module [{$module->name}] was removed from Composer, but its directory [{$module->path()}] could not be deleted. Delete it manually."
            );

            return self::FAILURE;
        }

        $this->components->info("Module [{$module->name}] removed successfully.");

        return self::SUCCESS;
    }
}
