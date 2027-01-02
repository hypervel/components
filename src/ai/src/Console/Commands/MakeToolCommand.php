<?php

declare(strict_types=1);

namespace Hypervel\Ai\Console\Commands;

use Hypervel\Console\GeneratorCommand;
use Override;
use Symfony\Component\Console\Input\InputOption;

use function dirname;

class MakeToolCommand extends GeneratorCommand
{
    /**
     * The console command name.
     */
    protected ?string $name = 'make:tool';

    protected string $description = 'Create a new agent tool';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Tool';

    /**
     * Get the default namespace for the class.
     */
    #[Override]
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Ai\Tools';
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/tool.stub');
    }

    /**
     * Get the console command arguments.
     */
    #[Override]
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the tool even if the tool already exists'],
        ];
    }
}
