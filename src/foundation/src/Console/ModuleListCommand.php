<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Json;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

use function array_flip;
use function array_map;
use function basename;
use function implode;
use function trim;

#[AsCommand(name: 'module:list')]
class ModuleListCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'module:list
                    {--json : Output the module list as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'List all application modules';

    /**
     * Execute the console command.
     */
    public function handle(ModuleRegistry $registry, PackageManifest $manifest): int
    {
        $modulesPath = $this->hypervel->basePath(trim($this->hypervel->make('config')->string('modules.path'), '/'));
        $outdated = array_flip($manifest->outdatedModules());
        $uninstalled = $manifest->uninstalledModules($modulesPath);
        $basePrefix = $this->hypervel->basePath() . DIRECTORY_SEPARATOR;

        $rows = [];

        foreach ($registry->all() as $module) {
            $rows[] = [
                'name' => $module->name,
                'package' => $module->package,
                'version' => $module->version,
                'path' => Str::replaceStart($basePrefix, '', $module->path()),
                'requires' => $module->requires,
                'status' => $registry->isEnabled($module->name) ? 'enabled' : 'disabled',
                'local' => $module->local,
                'outdated' => isset($outdated[$module->package]),
            ];
        }

        foreach ($uninstalled as $package => $directory) {
            $rows[] = [
                'name' => basename($package),
                'package' => $package,
                'version' => null,
                'path' => Str::replaceStart($basePrefix, '', $directory),
                'requires' => [],
                'status' => 'not installed',
                'local' => true,
                'outdated' => false,
            ];
        }

        if ($this->option('json')) {
            $this->output->writeln(Json::encode($rows), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->components->info('No modules found.');
        } else {
            $this->table(
                ['Name', 'Package', 'Version', 'Path', 'Requires', 'Status'],
                array_map(fn (array $row): array => [
                    $row['name'],
                    $row['package'],
                    $row['version'] ?? '-',
                    $row['path'],
                    $row['requires'] === [] ? '-' : implode(', ', $row['requires']),
                    $this->formatStatus($row['status'], $row['outdated']),
                ], $rows),
            );
        }

        if ($outdated !== [] || $uninstalled !== []) {
            $this->components->warn('Some modules are out of date or not installed. Run [php artisan module:sync] to sync them.');
        }

        if (($unknownDisabled = $registry->unknownDisabled()) !== []) {
            $this->components->warn('Disabled modules not installed: ' . implode(', ', $unknownDisabled) . '.');
        }

        return self::SUCCESS;
    }

    /**
     * Format the module status for console table output.
     */
    protected function formatStatus(string $status, bool $outdated): string
    {
        if ($outdated) {
            return "<fg=yellow>{$status}, outdated</>";
        }

        return match ($status) {
            'enabled' => '<fg=green>enabled</>',
            'disabled' => '<fg=gray>disabled</>',
            default => '<fg=red>not installed</>',
        };
    }
}
