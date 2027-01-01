<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Console\Commands;

use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputOption;

use function dirname;

class MakeResourceCommand extends GeneratorCommand
{
    protected ?string $name = 'make:mcp-resource';

    protected string $description = 'Create a new MCP resource class';

    protected string $type = 'Resource';

    /**
     * Get the resource stub.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/mcp-resource.stub');
    }

    /**
     * Get the default resource namespace.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return "{$rootNamespace}\\Mcp\\Resources";
    }

    /**
     * Get the generation options.
     *
     * @return array<int, array<int, int|string>>
     */
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the class even if the resource already exists'],
        ];
    }
}
