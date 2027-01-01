<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Console\GeneratorPaths;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;

use function in_array;
use function preg_match;
use function str_replace;
use function strtr;
use function trim;

class ModuleMakeCommand extends Command implements PromptsForMissingInput
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:module {name : The name of the module}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new module';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $files, ModuleRegistry $registry, GeneratorPaths $paths): int
    {
        $rawName = trim((string) $this->argument('name'));

        if (! preg_match('/^[A-Za-z][A-Za-z0-9]*(?:[-_][A-Za-z0-9]+)*$/', $rawName)) {
            $this->components->error("Module name [{$rawName}] must be a valid package and namespace segment.");

            return self::FAILURE;
        }

        $studlyName = Str::studly($rawName);
        $name = Str::kebab($studlyName);

        if (in_array('*', PackageManifest::packagesToIgnoreFromComposer($files, $this->hypervel->projectPath()), true)) {
            $this->components->error(
                'Modules are found through package discovery, which is disabled by ["*"] in composer.json [extra.hypervel.dont-discover].'
            );

            return self::FAILURE;
        }

        $config = $this->hypervel->make('config');
        $modulesPath = trim($config->string('modules.path'), '/');
        $vendor = trim($config->string('modules.vendor'), '/');
        $baseNamespace = trim($config->string('modules.namespace'), '\\');
        $directory = $this->hypervel->projectPath("{$modulesPath}/{$name}");

        $paths->ensureDestination($directory);

        if ($registry->has($name)) {
            $this->components->error("Module [{$name}] already exists.");

            return self::FAILURE;
        }

        if ($files->exists($directory)) {
            $this->components->error("Module directory [{$modulesPath}/{$name}] already exists.");

            return self::FAILURE;
        }

        $stub = $files->get($paths->stub(__DIR__ . '/stubs/module.composer.stub'));
        $namespace = "{$baseNamespace}\\{$studlyName}";
        $composer = strtr($stub, [
            '{{ package }}' => "{$vendor}/{$name}",
            '{{ name }}' => $name,
            '{{ studlyName }}' => $studlyName,
            '{{ namespace }}' => str_replace('\\', '\\\\', $namespace),
        ]);

        $files->ensureDirectoryExists($directory);
        $files->replace("{$directory}/composer.json", $composer);

        $syncResult = $this->call('module:sync');

        if ($syncResult !== self::SUCCESS) {
            return $syncResult;
        }

        $this->components->info("Module [{$name}] created successfully.");

        return self::SUCCESS;
    }

    /**
     * Prompt for missing input arguments using the returned questions.
     *
     * @return array<string, array{string, string}>
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'name' => ['What should the module be named?', 'E.g. Blog'],
        ];
    }
}
