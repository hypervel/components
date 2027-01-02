<?php

declare(strict_types=1);

namespace Hypervel\Ai\Console\Commands;

use Hypervel\Console\GeneratorCommand;
use Override;
use Symfony\Component\Console\Input\InputOption;

use function dirname;

class MakeAgentMiddlewareCommand extends GeneratorCommand
{
    /**
     * The console command name.
     */
    protected ?string $name = 'make:agent-middleware';

    protected string $description = 'Create a new agent middleware';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Agent Middleware';

    /**
     * Get the default namespace for the class.
     */
    #[Override]
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Ai\Middleware';
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/agent-middleware.stub');
    }

    /**
     * Get the console command arguments.
     */
    #[Override]
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the middleware even if the middleware already exists'],
        ];
    }
}
