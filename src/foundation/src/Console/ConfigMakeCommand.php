<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;

class ConfigMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:config
                    {name : The name of the config}
                    {--f|force : Create the configuration file even if it already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new configuration file';

    /**
     * The type of file being generated.
     */
    protected string $type = 'Config';

    /**
     * The console command name aliases.
     *
     * @var string[]
     */
    protected array $aliases = ['config:make'];

    protected function generatesClass(): bool
    {
        return false;
    }

    /**
     * Get the destination file path.
     */
    protected function getPath(string $name): string
    {
        return $this->configPath(Str::finish($this->argument('name'), '.php'));
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/config.stub');
    }

    /**
     * Prompt for missing input arguments using the returned questions.
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'name' => 'What should the configuration file be named?',
        ];
    }
}
