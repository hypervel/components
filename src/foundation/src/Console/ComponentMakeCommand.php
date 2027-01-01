<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputOption;

use function array_pop;
use function explode;
use function is_string;
use function str_contains;
use function str_replace;
use function trim;

class ComponentMakeCommand extends GeneratorCommand
{
    /**
     * The console command name.
     */
    protected ?string $name = 'make:component';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new view component class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Component';

    protected function generatesClass(): bool
    {
        return ! $this->option('view');
    }

    protected function generate(): void
    {
        if (! $this->generatesClass()) {
            $this->call('make:view', [
                'name' => $this->getView(),
                '--force' => $this->option('force'),
                '--test' => $this->option('test'),
            ]);

            return;
        }

        parent::generate();

        if (! $this->option('inline')) {
            $path = $this->viewPath($this->getView()) . '.blade.php';
            $this->queueFile($path, $this->files->get($this->paths()->stub(__DIR__ . '/stubs/view.stub')), 'View', reuse: true);
        }
    }

    protected function buildClass(string $name): string
    {
        $class = parent::buildClass($name);

        return $this->option('inline') ? $class : str_replace('{{ view }}', $this->qualifyView($this->getView()), $class);
    }

    /**
     * Get the view name relative to the view path.
     */
    protected function getView(): string
    {
        $input = $this->generatesClass() ? $this->relativeClassName() : $this->getNameInput();
        $prefix = str_contains($input, '::') ? Str::before($input, '::') . '::' : '';
        $segments = explode('.', str_replace(['\\', '/'], '.', Str::after($input, '::')));
        $name = array_pop($segments);

        $path = is_string($this->option('path'))
            ? explode('/', trim($this->option('path'), '/'))
            : [
                'components',
                ...$segments,
            ];

        $path[] = $name;

        return $prefix . (new Collection($path))
            ->map(fn ($segment) => Str::kebab($segment))
            ->implode('.');
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->option('inline')
            ? $this->paths()->stub(__DIR__ . '/stubs/view-component.inline.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/view-component.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\View\Components';
    }

    /**
     * Get the console command options.
     */
    protected function getOptions(): array
    {
        return [
            ['inline', null, InputOption::VALUE_NONE, 'Create a component that renders an inline view'],
            ['view', null, InputOption::VALUE_NONE, 'Create an anonymous component with only a view'],
            ['path', null, InputOption::VALUE_REQUIRED, 'The location where the component view should be created'],
            ['test', null, InputOption::VALUE_NONE, 'Generate an accompanying PHPUnit test'],
            ['force', 'f', InputOption::VALUE_NONE, 'Create the class even if the component already exists'],
        ];
    }
}
