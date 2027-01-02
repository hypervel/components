<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

class RequestMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:request
                    {name : The name of the request}
                    {--f|force : Create the class even if the request already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new form request class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Request';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/request.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Http\Requests';
    }
}
