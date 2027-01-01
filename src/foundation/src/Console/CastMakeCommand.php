<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

class CastMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:cast
                    {name : The name of the cast}
                    {--f|force : Create the class even if the cast already exists}
                    {--inbound : Generate an inbound cast class}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new custom Eloquent cast class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Cast';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->option('inbound')
            ? $this->paths()->stub(__DIR__ . '/stubs/cast.inbound.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/cast.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Casts';
    }
}
