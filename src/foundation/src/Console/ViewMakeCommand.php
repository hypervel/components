<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Foundation\Inspiring;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;

use function file_exists;
use function sprintf;
use function str_replace;
use function trim;

class ViewMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:view
                    {name : The name of the view}
                    {--extension=blade.php : The extension of the generated view}
                    {--f|force : Create the view even if the view already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new view';

    /**
     * The type of file being generated.
     */
    protected string $type = 'View';

    /**
     * Build the class with the given name.
     *
     * @throws FileNotFoundException
     */
    protected function buildClass(string $name): string
    {
        $contents = parent::buildClass($name);

        return str_replace(
            '{{ quote }}',
            Inspiring::quotes()->random(),
            $contents,
        );
    }

    /**
     * Get the destination view path.
     */
    protected function getPath(string $name): string
    {
        return $this->viewPath(
            $this->getNameInput() . '.' . $this->optionString('extension'),
        );
    }

    /**
     * Get the desired view name from the input.
     */
    protected function getNameInput(): string
    {
        $name = trim($this->argument('name'));

        return str_replace(['\\', '.'], '/', $name);
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->resolveStubPath(
            '/stubs/view.stub',
        );
    }

    /**
     * Resolve the fully-qualified path to the stub.
     */
    protected function resolveStubPath(string $stub): string
    {
        return file_exists($customPath = $this->hypervel->basePath(trim($stub, '/')))
            ? $customPath
            : __DIR__ . $stub;
    }

    /**
     * Get the destination test case path.
     */
    protected function getTestPath(): string
    {
        $relative = Str::replaceFirst($this->testNamespacePrefix(), '', $this->testClassFullyQualifiedName());

        return $this->testsPath(str_replace('\\', '/', $relative) . 'Test.php');
    }

    /**
     * Create the matching test case if requested.
     */
    protected function handleTestCreation(string $path): void
    {
        if (! $this->option('test') && ! $this->option('phpunit')) {
            return;
        }

        $path = $this->getTestPath();

        // Two view names can share one test class, such as order-detail and order_detail.
        if (! $this->option('force') && $this->files->exists($path)) {
            $this->components->error('Test already exists.');

            return;
        }

        $contents = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ name }}'],
            [$this->testNamespace(), $this->testClassName(), $this->testViewName()],
            $this->files->get($this->getTestStub()),
        );

        $this->ensureGeneratedCodeCompiles($path, $contents);

        $this->makeDirectory($path);

        $this->replaceFile($path, $contents);

        $this->components->info(sprintf('%s [%s] created successfully.', 'Test', $path));
    }

    /**
     * Get the namespace for the test.
     */
    protected function testNamespace(): string
    {
        return (new Stringable($this->testClassFullyQualifiedName()))
            ->beforeLast('\\')
            ->value();
    }

    /**
     * Get the class name for the test.
     */
    protected function testClassName(): string
    {
        return (new Stringable($this->testClassFullyQualifiedName()))
            ->afterLast('\\')
            ->append('Test')
            ->value();
    }

    /**
     * Get the class fully-qualified name for the test.
     */
    protected function testClassFullyQualifiedName(): string
    {
        $name = (new Stringable(Str::lower($this->getNameInput())))->replace('.' . $this->optionString('extension'), '');

        $namespacedName = (new Stringable(
            (new Stringable($name))
                ->replace('/', ' ')
                ->explode(' ')
                ->map(fn ($part) => (new Stringable($part))->ucfirst())
                ->implode('\\')
        ))
            ->replace(['-', '_'], ' ')
            ->explode(' ')
            ->map(fn ($part) => (new Stringable($part))->ucfirst())
            ->implode('');

        return $this->testNamespacePrefix() . 'Feature\View\\' . $namespacedName;
    }

    /**
     * Get the root test namespace prefix for the target application or module.
     */
    protected function testNamespacePrefix(): string
    {
        return ($module = $this->localModule())
            ? $module->namespace() . 'Tests\\'
            : 'Tests\\';
    }

    /**
     * Get the test stub file for the generator.
     */
    protected function getTestStub(): string
    {
        return $this->resolveStubPath('/stubs/view.test.stub');
    }

    /**
     * Get the view name for the test.
     */
    protected function testViewName(): string
    {
        return $this->qualifyView(
            (new Stringable($this->getNameInput()))
                ->replace('/', '.')
                ->lower()
                ->value()
        );
    }
}
