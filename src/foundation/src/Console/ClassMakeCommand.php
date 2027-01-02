<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

class ClassMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:class
                    {name : The name of the class}
                    {--i|invokable : Generate a single method, invokable class}
                    {--f|force : Create the class even if the class already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Class';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->option('invokable')
            ? $this->paths()->stub(__DIR__ . '/stubs/class.invokable.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/class.stub');
    }
}
