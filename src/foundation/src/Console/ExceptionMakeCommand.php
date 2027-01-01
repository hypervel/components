<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

class ExceptionMakeCommand extends GeneratorCommand
{
    protected ?string $signature = 'make:exception
                    {name : The name of the exception}
                    {--f|force : Create the class even if the exception already exists}';

    protected string $description = 'Create a new custom exception class';

    protected string $type = 'Exception';

    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/exception.stub');
    }

    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Exceptions';
    }
}
