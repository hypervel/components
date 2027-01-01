<?php

declare(strict_types=1);

namespace Hypervel\Routing\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputOption;

final class ControllerMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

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
            ['force', null, InputOption::VALUE_NONE, 'Create the class even if the controller already exists'],
        ];
    }
}
