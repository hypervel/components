<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_keys;
use function implode;
use function trim;

#[AsCommand(name: 'package:discover')]
class PackageDiscoverCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'package:discover';

    /**
     * The console command description.
     */
    protected string $description = 'Rebuild the cached package manifest';

    /**
     * Execute the console command.
     */
    public function handle(PackageManifest $manifest): void
    {
        $this->components->info('Discovering packages');

        $manifest->build();

        (new Collection($manifest->manifest))
            ->keys()
            ->each(fn ($description) => $this->components->task($description))
            ->whenNotEmpty(fn () => $this->newLine());

        $config = $this->hypervel->make('config');
        $modulesPath = $this->hypervel->basePath(trim($config->string('modules.path'), '/'));

        foreach ($manifest->outdatedModules() as $package) {
            $this->components->warn("Module [{$package}] is out of date. Run [php artisan module:sync] to update it.");
        }

        foreach (array_keys($manifest->uninstalledModules($modulesPath)) as $package) {
            $this->components->warn("Module [{$package}] is not installed. Run [php artisan module:sync] to install it.");
        }

        // Build a fresh registry from the rebuilt manifest rather than using the container's
        // singleton, which was built from the previous manifest before discovery ran.
        $registry = new ModuleRegistry(
            $manifest->modules(),
            $manifest->vendorPath,
            $config->array('modules.disabled'),
        );

        if (($unknown = $registry->unknownDisabled()) !== []) {
            $this->components->warn('Disabled modules not installed: ' . implode(', ', $unknown) . '.');
        }
    }
}
