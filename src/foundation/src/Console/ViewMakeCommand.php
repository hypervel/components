<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;

use function array_map;
use function explode;
use function implode;
use function str_replace;
use function trim;

class ViewMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:view
                    {name : The name of the view}
                    {--extension=blade.php : The extension of the generated view}
                    {--f|force : Create the view even if the view already exists}
                    {--test : Generate an accompanying PHPUnit test}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new view';

    /**
     * The type of file being generated.
     */
    protected string $type = 'View';

    protected function generatesClass(): bool
    {
        return false;
    }

    protected function buildClass(string $name): string
    {
        return $this->optionString('extension') === 'blade.php'
            ? parent::buildClass($name)
            : "View not implemented.\n";
    }

    /**
     * Get the destination view path.
     */
    protected function getPath(string $name): string
    {
        return $this->viewPath($name) . '.' . $this->optionString('extension');
    }

    protected function getNameInput(): string
    {
        return str_replace(['\\', '/'], '.', trim($this->argument('name')));
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/view.stub');
    }

    protected function generateTest(string $name): void
    {
        $prefix = $this->testNamespacePrefix();
        $segments = explode('.', Str::after($name, '::'));
        $class = $prefix . 'Feature\View\\' . implode('\\', array_map(Str::studly(...), $segments)) . 'Test';
        $contents = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ name }}', '{{ testCase }}'],
            [$this->getNamespace($class), class_basename($class), $this->qualifyView($name), $this->testCase($prefix)],
            $this->files->get($this->paths()->stub(__DIR__ . '/stubs/view.test.stub')),
        );

        $this->queueFile($this->paths()->classPath($class, $this->localModule()), $contents, 'Test');
    }
}
