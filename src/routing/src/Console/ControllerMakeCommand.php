<?php

declare(strict_types=1);

namespace Hypervel\Routing\Console;

use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputOption;

final class ControllerMakeCommand extends GeneratorCommand
{
    protected ?string $name = 'make:controller';

    protected string $description = 'Create a single-action controller';

    protected string $type = 'Controller';

    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/controller.stub');
    }

    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Http\Controllers';
    }

    protected function getOptions(): array
    {
        return [
            ['test', null, InputOption::VALUE_NONE, 'Generate an accompanying PHPUnit test'],
            ['force', null, InputOption::VALUE_NONE, 'Create the class even if the controller already exists'],
        ];
    }
}
