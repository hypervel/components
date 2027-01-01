<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Prompts\select;
use function str_replace;

class TestMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:test
                    {name : The name of the test}
                    {--f|force : Create the test even if the test already exists}
                    {--u|unit : Create a unit test}
                    {--phpunit : Create a PHPUnit test}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new test class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Test';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . ($this->option('unit') ? '/stubs/test.unit.stub' : '/stubs/test.stub'));
    }

    protected function buildClass(string $name): string
    {
        return str_replace('{{ testCase }}', $this->testCase($this->rootNamespace()), parent::buildClass($name));
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        if ($this->option('unit')) {
            return $rootNamespace . '\Unit';
        }

        return $rootNamespace . '\Feature';
    }

    /**
     * Get the root namespace for the class.
     */
    protected function rootNamespace(): string
    {
        return $this->testNamespacePrefix();
    }

    /**
     * Interact further with the user if they were prompted for missing arguments.
     */
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        if ($this->isReservedName($this->getNameInput()) || $this->didReceiveOptions($input)) {
            return;
        }

        $type = select('Which type of test would you like?', [
            'feature' => 'Feature',
            'unit' => 'Unit',
        ]);

        if ($type === 'unit') {
            $input->setOption('unit', true);
        }
    }
}
