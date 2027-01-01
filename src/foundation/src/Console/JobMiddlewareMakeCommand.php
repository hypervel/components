<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;

class JobMiddlewareMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:job-middleware
                    {name : The name of the middleware}
                    {--f|force : Create the class even if the job middleware already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new job middleware class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Middleware';

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/job.middleware.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Jobs\Middleware';
    }
}
