<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_keys;
use function array_values;
use function file_exists;
use function Hypervel\Prompts\confirm;
use function Hypervel\Prompts\multiselect;
use function is_dir;
use function str_replace;
use function trim;

class ModelMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:model
                    {name : The name of the model}
                    {--a|all : Generate a migration, seeder, factory, policy, resource controller, and form request classes for the model}
                    {--c|controller : Create a new controller for the model}
                    {--f|factory : Create a new factory for the model}
                    {--force : Create the class even if the model already exists}
                    {--m|migration : Create a new migration file for the model}
                    {--morph-pivot : Indicates if the generated model should be a custom polymorphic intermediate table model}
                    {--policy : Create a new policy for the model}
                    {--s|seed : Create a new seeder for the model}
                    {--p|pivot : Indicates if the generated model should be a custom intermediate table model}
                    {--r|resource : Indicates if the generated controller should be a resource controller}
                    {--api : Indicates if the generated controller should be an API resource controller}
                    {--R|requests : Create new form request classes and use them in the resource controller}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new Eloquent model class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Model';

    /**
     * Execute the console command.
     */
    public function handle(): bool|int
    {
        if (parent::handle() === false && ! $this->option('force')) {
            if (! confirm('Do you want to generate additional components for the model?')) {
                return false;
            }
            $this->afterPromptingForMissingArguments($this->input, $this->output);
        }

        if ($this->option('all')) {
            $this->input->setOption('factory', true);
            $this->input->setOption('seed', true);
            $this->input->setOption('migration', true);
            $this->input->setOption('controller', true);
            $this->input->setOption('policy', true);
            $this->input->setOption('resource', true);
        }

        // Stop at the first companion that fails, so the command cannot report success for files it did not write.
        if ($this->option('factory') && $this->createFactory() !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($this->option('migration') && $this->createMigration() !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($this->option('seed') && $this->createSeeder() !== self::SUCCESS) {
            return self::FAILURE;
        }

        $resourceController = $this->option('resource') || $this->option('api');

        if (($this->option('controller') || $resourceController) && $this->createController() !== self::SUCCESS) {
            return self::FAILURE;
        }

        // A resource or API controller is given the model and writes its own form requests.
        if ($this->option('requests') && ! $resourceController && $this->createFormRequests() !== self::SUCCESS) {
            return self::FAILURE;
        }

        if ($this->option('policy') && $this->createPolicy() !== self::SUCCESS) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Create a model factory for the model.
     */
    protected function createFactory(): int
    {
        $factory = Str::studly($this->argument('name'));

        return $this->call('make:factory', [
            'name' => "{$factory}Factory",
            '--model' => $this->qualifyClass($this->getNameInput()),
        ]);
    }

    /**
     * Create a migration file for the model.
     */
    protected function createMigration(): int
    {
        $table = Str::snake(Str::pluralStudly(class_basename($this->argument('name'))));

        if ($this->option('pivot')) {
            $table = Str::singular($table);
        }

        return $this->call('make:migration', [
            'name' => "create_{$table}_table",
            '--create' => $table,
        ]);
    }

    /**
     * Create a seeder file for the model.
     */
    protected function createSeeder(): int
    {
        $seeder = Str::studly(class_basename($this->argument('name')));

        return $this->call('make:seeder', [
            'name' => "{$seeder}Seeder",
        ]);
    }

    /**
     * Create a controller for the model.
     */
    protected function createController(): int
    {
        $controller = Str::studly(class_basename($this->argument('name')));

        $resourceController = $this->option('resource') || $this->option('api');

        return $this->call('make:controller', array_filter([
            'name' => "{$controller}Controller",
            '--model' => $resourceController ? $this->qualifyClass($this->getNameInput()) : null,
            '--api' => $this->option('api'),
            '--requests' => $resourceController && ($this->option('requests') || $this->option('all')),
            '--test' => $this->option('test') || $this->option('phpunit'),
        ]));
    }

    /**
     * Create the form requests for the model.
     */
    protected function createFormRequests(): int
    {
        $request = Str::studly(class_basename($this->argument('name')));

        foreach (["Store{$request}Request", "Update{$request}Request"] as $name) {
            if ($this->call('make:request', ['name' => $name]) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * Create a policy file for the model.
     */
    protected function createPolicy(): int
    {
        $policy = Str::studly(class_basename($this->argument('name')));

        return $this->call('make:policy', [
            'name' => "{$policy}Policy",
            '--model' => $this->qualifyClass($this->getNameInput()),
        ]);
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        if ($this->option('pivot')) {
            return $this->resolveStubPath('/stubs/model.pivot.stub');
        }

        if ($this->option('morph-pivot')) {
            return $this->resolveStubPath('/stubs/model.morph-pivot.stub');
        }

        return $this->resolveStubPath('/stubs/model.stub');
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
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return is_dir($this->sourcePath('Models')) ? $rootNamespace . '\Models' : $rootNamespace;
    }

    /**
     * Build the class with the given name.
     *
     * @throws FileNotFoundException
     */
    protected function buildClass(string $name): string
    {
        $replace = $this->buildFactoryReplacements();

        return str_replace(
            array_keys($replace),
            array_values($replace),
            parent::buildClass($name)
        );
    }

    /**
     * Build the replacements for a factory.
     *
     * @return array<string, string>
     */
    protected function buildFactoryReplacements(): array
    {
        $replacements = [];

        if ($this->option('factory') || $this->option('all')) {
            $modelPath = (new Stringable($this->argument('name')))->studly()->replace('/', '\\')->toString();

            $factoryNamespace = ($module = $this->localModule())
                ? '\\' . $module->namespace() . 'Database\Factories\\' . $modelPath . 'Factory'
                : '\Database\Factories\\' . $modelPath . 'Factory';

            $factoryCode = <<<EOT
            /** @use HasFactory<{$factoryNamespace}> */
                use HasFactory;
            EOT;

            $replacements['{{ factory }}'] = $factoryCode;
            $replacements['{{ factoryImport }}'] = 'use Hypervel\Database\Eloquent\Factories\HasFactory;';
        } else {
            $replacements['{{ factory }}'] = '//';
            $replacements["{{ factoryImport }}\n"] = '';
            $replacements["{{ factoryImport }}\r\n"] = '';
        }

        return $replacements;
    }

    /**
     * Interact further with the user if they were prompted for missing arguments.
     */
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        if ($this->isReservedName($this->getNameInput()) || $this->didReceiveOptions($input)) {
            return;
        }

        (new Collection(multiselect('Would you like any of the following?', [
            'seed' => 'Database Seeder',
            'factory' => 'Factory',
            'requests' => 'Form Requests',
            'migration' => 'Migration',
            'policy' => 'Policy',
            'resource' => 'Resource Controller',
        ])))->each(fn ($option) => $input->setOption($option, true));
    }
}
