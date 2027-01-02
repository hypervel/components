<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Seeds;

use Hypervel\Console\GeneratorCommand;

class SeederMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:seeder {name : The name of the seeder}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new seeder class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Seeder';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/seeder.stub');
    }

    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $this->databaseNamespace() . 'Seeders';
    }
}
