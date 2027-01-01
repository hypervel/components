<?php

declare(strict_types=1);

namespace Hypervel\Data\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputOption;

use function dirname;
use function trim;

class DataMakeCommand extends GeneratorCommand
{
    /**
     * The console command name.
     */
    protected ?string $name = 'make:data';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new data class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Data';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 2) . '/stubs/data.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        $namespace = trim(config()->string('data.commands.make.namespace'), '\\');

        return trim($rootNamespace . '\\' . $namespace, '\\');
    }

    /**
     * Parse the class name and format according to the root namespace.
     */
    protected function qualifyClass(string $name): string
    {
        $suffix = trim($this->option('suffix'));

        if ($suffix !== '' && ! Str::endsWith($name, $suffix)) {
            $name .= $suffix;
        }

        return parent::qualifyClass($name);
    }

    /**
     * Get the console command options.
     */
    protected function getOptions(): array
    {
        return [
            [
                'suffix',
                's',
                InputOption::VALUE_REQUIRED,
                'Suffix the class with this value.',
                config()->string('data.commands.make.suffix'),
            ],
            [
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Create the Data class even if the file already exists.',
            ],
        ];
    }
}
