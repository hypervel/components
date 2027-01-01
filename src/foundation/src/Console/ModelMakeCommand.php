<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_keys;
use function array_values;
use function Hypervel\Prompts\multiselect;
use function is_dir;
use function sprintf;
use function str_replace;

class ModelMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:model
                    {name : The name of the model}
                    {--a|all : Generate a migration, seeder, factory, policy, and form request classes for the model}
                    {--f|factory : Create a new factory for the model}
                    {--force : Create the class even if the model already exists}
                    {--m|migration : Create a new migration file for the model}
                    {--morph-pivot : Indicates if the generated model should be a custom polymorphic intermediate table model}
                    {--policy : Create a new policy for the model}
                    {--s|seed : Create a new seeder for the model}
                    {--p|pivot : Indicates if the generated model should be a custom intermediate table model}
                    {--R|requests : Create store and update form request classes for the model}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new Eloquent model class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Model';

    protected function generate(): void
    {
        parent::generate();

        $all = $this->option('all');

        if ($all || $this->option('factory')) {
            $this->createFactory();
        }

        if ($all || $this->option('migration')) {
            $this->createMigration();
        }

        if ($all || $this->option('seed')) {
            $this->createSeeder();
        }

        if ($all || $this->option('requests')) {
            $this->createFormRequests();
        }

        if ($all || $this->option('policy')) {
            $this->createPolicy();
        }
    }

    /**
     * Create a model factory for the model.
     */
    protected function createFactory(): void
    {
        $factory = $this->databaseNamespace() . 'Factories\\' . $this->relativeClassName();

        $this->call('make:factory', [
            'name' => "{$factory}Factory",
            '--model' => $this->qualifyClass($this->getNameInput()),
        ]);
    }

    /**
     * Create a migration file for the model.
     */
    protected function createMigration(): void
    {
        $table = Str::snake(Str::pluralStudly(class_basename($this->argument('name'))));

        if ($this->option('pivot')) {
            $table = Str::singular($table);
        }

        $directory = $this->paths()->migrationDirectory($this->localModule());
        $write = $this->hypervel->make(MigrationCreator::class)->prepare("create_{$table}_table", $directory, $table, true);
        $this->pending[] = function () use ($write): void {
            $this->components->info(sprintf('Migration [%s] created successfully.', $write()));
        };
    }

    /**
     * Create a seeder file for the model.
     */
    protected function createSeeder(): void
    {
        $seeder = Str::studly(class_basename($this->argument('name')));

        $this->call('make:seeder', [
            'name' => "{$seeder}Seeder",
        ]);
    }

    /**
     * Create the form requests for the model.
     */
    protected function createFormRequests(): void
    {
        $request = Str::studly(class_basename($this->argument('name')));

        $this->call('make:request', [
            'name' => "Store{$request}Request",
        ]);

        $this->call('make:request', [
            'name' => "Update{$request}Request",
        ]);
    }

    /**
     * Create a policy file for the model.
     */
    protected function createPolicy(): void
    {
        $policy = Str::studly(class_basename($this->argument('name')));

        $this->call('make:policy', [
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
            return $this->paths()->stub(__DIR__ . '/stubs/model.pivot.stub');
        }

        if ($this->option('morph-pivot')) {
            return $this->paths()->stub(__DIR__ . '/stubs/model.morph-pivot.stub');
        }

        return $this->paths()->stub(__DIR__ . '/stubs/model.stub');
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
            $modelPath = $this->relativeClassName();

            $factoryNamespace = '\\' . $this->databaseNamespace() . 'Factories\\' . $modelPath . 'Factory';
            $replacements['{{ factoryAttribute }}'] = "#[UseFactory({$factoryNamespace}::class)]\n";

            $factoryCode = <<<EOT
            /** @use HasFactory<{$factoryNamespace}> */
                use HasFactory;
            EOT;

            $replacements['{{ factory }}'] = $factoryCode;
            $replacements['{{ factoryImport }}'] = "use Hypervel\\Database\\Eloquent\\Attributes\\UseFactory;\nuse Hypervel\\Database\\Eloquent\\Factories\\HasFactory;";
        } else {
            $replacements['{{ factoryAttribute }}'] = '';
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
        ])))->each(fn ($option) => $input->setOption($option, true));
    }
}
