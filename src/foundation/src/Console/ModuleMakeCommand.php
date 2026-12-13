<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_keys;
use function array_values;
use function dirname;
use function file_exists;
use function in_array;
use function preg_match;
use function str_replace;
use function trim;

#[AsCommand(name: 'make:module')]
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
    public function handle(Filesystem $files, ModuleRegistry $registry): int
    {
        $rawName = trim((string) $this->argument('name'));

        if (! preg_match('/^[A-Za-z][A-Za-z0-9]*(?:[-_][A-Za-z0-9]+)*$/', $rawName)) {
            $this->components->error("Module name [{$rawName}] must be a valid package and namespace segment.");

            return self::FAILURE;
        }

        $studlyName = Str::studly($rawName);
        $name = Str::kebab($studlyName);

        if (in_array('*', PackageManifest::packagesToIgnoreFromComposer($files, $this->hypervel->basePath()), true)) {
            $this->components->error(
                'Modules are found through package discovery, which is disabled by ["*"] in composer.json [extra.hypervel.dont-discover].'
            );

            return self::FAILURE;
        }

        $config = $this->hypervel->make('config');
        $modulesPath = trim($config->string('modules.path'), '/');
        $vendor = trim($config->string('modules.vendor'), '/');
        $baseNamespace = trim($config->string('modules.namespace'), '\\');
        $directory = $this->hypervel->basePath("{$modulesPath}/{$name}");

        if ($registry->has($name)) {
            $this->components->error("Module [{$name}] already exists.");

            return self::FAILURE;
        }

        if ($files->exists($directory)) {
            $this->components->error("Module directory [{$modulesPath}/{$name}] already exists.");

            return self::FAILURE;
        }

        $package = "{$vendor}/{$name}";
        $namespace = "{$baseNamespace}\\{$studlyName}";
        $providerClass = "{$studlyName}ServiceProvider";
        $provider = "{$namespace}\\Providers\\{$providerClass}";

        $this->writeStub(
            $files,
            $this->resolveStubPath('module.composer.stub', __DIR__ . '/stubs/module.composer.stub'),
            "{$directory}/composer.json",
            [
                '{{ package }}' => $package,
                '{{ name }}' => $name,
                '{{ studlyName }}' => $studlyName,
                '{{ namespace }}' => str_replace('\\', '\\\\', $namespace),
                '{{ provider }}' => str_replace('\\', '\\\\', $provider),
            ],
        );

        $this->writeStub(
            $files,
            $this->resolveStubPath('provider.stub', __DIR__ . '/stubs/provider.stub'),
            "{$directory}/src/Providers/{$providerClass}.php",
            [
                '{{ namespace }}' => "{$namespace}\\Providers",
                '{{namespace}}' => "{$namespace}\\Providers",
                'DummyNamespace' => "{$namespace}\\Providers",
                '{{ class }}' => $providerClass,
                '{{class}}' => $providerClass,
                'DummyClass' => $providerClass,
            ],
        );

        $this->writeStub(
            $files,
            $this->resolveStubPath('module.routes.stub', __DIR__ . '/stubs/module.routes.stub'),
            "{$directory}/routes/web.php",
            [
                '{{ package }}' => $package,
                '{{ name }}' => $name,
                '{{ studlyName }}' => $studlyName,
                '{{ namespace }}' => $namespace,
                '{{ provider }}' => $provider,
            ],
        );

        $this->writeStub(
            $files,
            $this->resolveStubPath('seeder.stub', __DIR__ . '/../../../database/src/Console/Seeds/stubs/seeder.stub'),
            "{$directory}/database/seeders/DatabaseSeeder.php",
            [
                '{{ namespace }}' => "{$namespace}\\Database\\Seeders",
                '{{namespace}}' => "{$namespace}\\Database\\Seeders",
                'DummyNamespace' => "{$namespace}\\Database\\Seeders",
                '{{ class }}' => 'DatabaseSeeder',
                '{{class}}' => 'DatabaseSeeder',
                'DummyClass' => 'DatabaseSeeder',
            ],
        );

        foreach (['src/Models', 'database/factories', 'database/migrations', 'tests/Feature', 'tests/Unit'] as $subdirectory) {
            $files->ensureDirectoryExists("{$directory}/{$subdirectory}");
            $files->put("{$directory}/{$subdirectory}/.gitkeep", '');
        }

        $syncResult = $this->call('module:sync');

        if ($syncResult !== self::SUCCESS) {
            return $syncResult;
        }

        $this->components->info("Module [{$name}] created successfully.");

        return self::SUCCESS;
    }

    /**
     * Resolve the stub path, preferring a published stub in the application.
     */
    protected function resolveStubPath(string $name, string $default): string
    {
        return file_exists($customPath = $this->hypervel->basePath("stubs/{$name}"))
            ? $customPath
            : $default;
    }

    /**
     * Write a stub file to the target path with the given replacements.
     *
     * @param array<string, string> $replacements
     */
    protected function writeStub(Filesystem $files, string $stubPath, string $targetPath, array $replacements): void
    {
        $files->ensureDirectoryExists(dirname($targetPath));

        $files->put(
            $targetPath,
            str_replace(array_keys($replacements), array_values($replacements), $files->get($stubPath)),
        );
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
