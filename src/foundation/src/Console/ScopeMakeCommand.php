<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

use function is_dir;

class ScopeMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:scope
                    {name : The name of the scope}
                    {--f|force : Create the class even if the scope already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new scope class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Scope';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/scope.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return is_dir($this->sourcePath('Models')) ? $rootNamespace . '\Models\Scopes' : $rootNamespace . '\Scopes';
    }
}
