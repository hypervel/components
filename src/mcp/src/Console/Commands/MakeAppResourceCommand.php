<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Console\Commands;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputOption;

use function array_map;
use function dirname;
use function explode;
use function implode;
use function str_replace;

class MakeAppResourceCommand extends GeneratorCommand
{
    protected ?string $name = 'make:mcp-app-resource';

    protected string $description = 'Create a new MCP app resource class and linked view';

    protected string $type = 'AppResource';

    /**
     * Generate the app resource and its view.
     */
    protected function generate(): void
    {
        parent::generate();

        $this->queueFile(
            $this->viewPath('mcp/' . $this->getKebabName()) . '.blade.php',
            $this->files->get($this->paths()->stub(dirname(__DIR__, 3) . '/stubs/mcp-app-resource.view.stub')),
            'View',
            reuse: true,
        );
    }

    /**
     * Build the app resource class with its view name.
     */
    protected function buildClass(string $name): string
    {
        $viewName = str_replace('/', '.', $this->getKebabName());

        return str_replace(
            '{{ view }}',
            $this->qualifyView('mcp.' . $viewName),
            parent::buildClass($name),
        );
    }

    /**
     * Get the resource class stub.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/mcp-app-resource.stub');
    }

    /**
     * Get the default resource namespace.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return "{$rootNamespace}\\Mcp\\Resources";
    }

    /**
     * Convert the resource name into view path segments.
     */
    protected function getKebabName(): string
    {
        return implode('/', array_map(Str::kebab(...), explode('\\', $this->relativeClassName())));
    }

    /**
     * Get the generation options.
     *
     * @return array<int, array<int, int|string>>
     */
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Overwrite the resource class and linked view if they already exist'],
        ];
    }
}
