<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Composer;
use Hypervel\Support\ServiceProvider;

use function in_array;

class ProviderMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:provider
                    {name : The name of the provider}
                    {--f|force : Create the class even if the provider already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new service provider class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Provider';

    protected function generate(): void
    {
        parent::generate();

        $provider = $this->qualifyClass($this->getNameInput());
        $module = $this->localModule();
        $this->pending[] = function () use ($module, $provider): void {
            if ($module === null && ! $this->paths()->package) {
                $path = $this->hypervel->getBootstrapProvidersPath();
                if (! ServiceProvider::addProviderToBootstrapFile($provider, $path)) {
                    $this->fail("Created [{$provider}] but could not register it. Missing [{$path}].");
                }

                return;
            }

            $this->registerProvider($module?->path() ?? $this->hypervel->projectPath(), $provider);

            if ($module && $module->path() !== $this->paths()->root) {
                $this->call('module:sync');
            }
        };
    }

    private function registerProvider(string $root, string $provider): void
    {
        (new Composer($this->files, $root))->modify(function (array $composer) use ($provider): array {
            $providers = $composer['extra']['hypervel']['providers'] ?? [];

            if (! in_array($provider, $providers, true)) {
                $providers[] = $provider;
            }

            $composer['extra']['hypervel']['providers'] = $providers;

            return $composer;
        });
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/provider.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Providers';
    }
}
