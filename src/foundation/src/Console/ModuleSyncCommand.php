<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Composer;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function in_array;
use function is_array;
use function is_string;
use function preg_replace;
use function rtrim;
use function trim;

#[AsCommand(name: 'module:sync')]
class ModuleSyncCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'module:sync';

    /**
     * The console command description.
     */
    protected string $description = 'Install and update local modules with Composer';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $files, PackageManifest $manifest, Composer $composer): int
    {
        if (in_array('*', PackageManifest::packagesToIgnoreFromComposer($files, $this->hypervel->basePath()), true)) {
            $this->components->error(
                'Modules are found through package discovery, which is disabled by ["*"] in composer.json [extra.hypervel.dont-discover].'
            );

            return self::FAILURE;
        }

        $modulesPath = trim(Str::replaceStart('./', '', $this->hypervel->make('config')->string('modules.path')), '/');
        $uninstalled = $manifest->uninstalledModules($this->hypervel->basePath($modulesPath));
        $outdated = $manifest->outdatedModules();

        if ($uninstalled === [] && $outdated === []) {
            $this->components->info('All modules are in sync.');

            return self::SUCCESS;
        }

        $this->ensurePathRepository($files, $composer, "{$modulesPath}/*");

        $installedPackages = array_keys($uninstalled);
        $packages = [...$installedPackages, ...$outdated];

        $succeeded = $composer->requirePackages(
            array_map(fn (string $package): string => "{$package}:*", $packages),
            output: $this->output,
        );

        if (! $succeeded) {
            $this->components->error('Failed to sync modules with Composer.');

            return self::FAILURE;
        }

        // Composer rebuilt the manifest in its own process; refresh the container's instance so
        // callers running in the same process (such as doctor --fix) see the updated metadata.
        $manifest->build();

        foreach ($installedPackages as $package) {
            $this->components->twoColumnDetail($package, '<fg=green;options=bold>INSTALLED</>');
        }

        foreach ($outdated as $package) {
            $this->components->twoColumnDetail($package, '<fg=yellow;options=bold>UPDATED</>');
        }

        $this->newLine();
        $this->components->info('Modules synced successfully.');

        return self::SUCCESS;
    }

    /**
     * Add the modules path repository to root composer.json when missing.
     */
    protected function ensurePathRepository(Filesystem $files, Composer $composer, string $url): void
    {
        $composerFile = $this->hypervel->basePath('composer.json');

        if ($this->hasPathRepository(Json::decode($files->get($composerFile)), $url)) {
            return;
        }

        $composer->modify(function (array $data) use ($url): array {
            $repository = [
                'type' => 'path',
                'url' => $url,
                'options' => ['symlink' => true],
            ];

            if (! isset($data['repositories']) || ! is_array($data['repositories'])) {
                $data['repositories'] = [$repository];

                return $data;
            }

            if (array_is_list($data['repositories'])) {
                $data['repositories'][] = $repository;

                return $data;
            }

            $key = 'modules';
            $suffix = 1;

            while (array_key_exists($key, $data['repositories'])) {
                $key = "modules-{$suffix}";
                ++$suffix;
            }

            $data['repositories'][$key] = $repository;

            return $data;
        });
    }

    /**
     * Determine whether the root composer data already contains the path repository.
     *
     * @param array<string, mixed> $composer
     */
    protected function hasPathRepository(array $composer, string $url): bool
    {
        $repositories = $composer['repositories'] ?? null;

        if (! is_array($repositories)) {
            return false;
        }

        foreach ($repositories as $repository) {
            if (! is_array($repository)) {
                continue;
            }

            if (($repository['type'] ?? null) === 'path'
                && is_string($repository['url'] ?? null)
                && preg_replace('#^\./#', '', rtrim($repository['url'], '/')) === $url) {
                return true;
            }
        }

        return false;
    }
}
