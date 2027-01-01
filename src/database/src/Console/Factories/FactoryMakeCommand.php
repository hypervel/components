<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Factories;

use Hypervel\Console\GeneratorCommand;

use function array_keys;
use function array_values;
use function str_ends_with;
use function str_replace;
use function substr;

class FactoryMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:factory
                    {name : The name of the factory}
                    {--m|model= : The name of the model}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new model factory';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Factory';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        // The shipped stub names the model by its fully-qualified name in the PHPDoc. Importing it
        // would collide with the base Factory class or the generated factory for some model names.
        return $this->paths()->stub(__DIR__ . '/stubs/factory.stub');
    }

    /**
     * Build the class with the given name.
     */
    protected function buildClass(string $name): string
    {
        $factory = substr(class_basename($name), 0, -7);
        $namespaceModel = $this->option('model')
            ? $this->qualifyModel($this->option('model'))
            : $this->guessModelName($name);

        $model = class_basename($namespaceModel);

        $replace = [
            '{{ factoryNamespace }}' => $this->getNamespace($name),
            'NamespacedDummyModel' => $namespaceModel,
            '{{ namespacedModel }}' => $namespaceModel,
            '{{namespacedModel}}' => $namespaceModel,
            'DummyModel' => $model,
            '{{ model }}' => $model,
            '{{model}}' => $model,
            '{{ factory }}' => $factory,
            '{{factory}}' => $factory,
        ];

        return str_replace(
            array_keys($replace),
            array_values($replace),
            parent::buildClass($name)
        );
    }

    protected function qualifyClass(string $name): string
    {
        $class = parent::qualifyClass($name);

        return str_ends_with($class, 'Factory') ? $class : $class . 'Factory';
    }

    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $this->databaseNamespace() . 'Factories';
    }

    protected function guessModelName(string $name): string
    {
        return $this->modelNamespace() . substr($this->relativeClassName($name), 0, -7);
    }
}
