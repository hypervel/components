<?php

declare(strict_types=1);

namespace Hypervel\Testing\Console;

use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_values;
use function implode;
use function is_file;

#[AsCommand(name: 'test', description: 'Run the application tests')]
class TestCommand extends TestCommandBase
{
    use InteractsWithModules;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'test
        {--without-tty : Disable output to TTY}
        {--c|configuration= : Read configuration from XML file}
        {--coverage : Indicates whether coverage information should be collected}
        {--min= : Indicates the minimum threshold enforcement for coverage}
        {--p|parallel : Indicates if the tests should run in parallel}
        {--profile : Lists top 10 slowest tests}
        {--recreate-databases : Indicates if the test databases should be re-created}
        {--drop-databases : Indicates if the test databases should be dropped}
        {--without-databases : Indicates if database configuration should be performed}
        {--without-cache : Do not isolate cache and rate limiter prefixes}
        {--M|module= : Run the tests for a specific module}
        {--without-unrelated-modules : Disable all modules not required by the selected module}
    ';

    /**
     * The console command description.
     */
    protected string $description = 'Run the application tests';

    /**
     * Execute the console command.
     */
    #[Override]
    public function handle(): int
    {
        $module = $this->localModule();

        if ($this->option('without-unrelated-modules')) {
            if ($module === null) {
                $this->components->error('The [--without-unrelated-modules] option requires the [--module] option.');

                return self::FAILURE;
            }

            foreach ([
                [$this->hypervel->getCachedConfigPath(), 'configuration is', 'config:clear'],
                [$this->hypervel->getCachedRoutesPath(), 'routes are', 'route:clear'],
                [$this->hypervel->getCachedEventsPath(), 'events are', 'event:clear'],
            ] as [$cachePath, $description, $clearCommand]) {
                if (is_file($cachePath)) {
                    $this->components->error(
                        "The [--without-unrelated-modules] option cannot be used when the {$description} cached. Run [php artisan {$clearCommand}] first."
                    );

                    return self::FAILURE;
                }
            }
        }

        return parent::handle();
    }

    /**
     * Get the array of arguments for running PHPUnit.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    #[Override]
    protected function phpunitArguments(array $options): array
    {
        $arguments = parent::phpunitArguments($options);

        if ($module = $this->localModule()) {
            $arguments[] = $module->path('tests');
        }

        return $arguments;
    }

    /**
     * Get the array of arguments for running ParaTest.
     *
     * @param array<int, string> $options
     * @return array<int, string>
     */
    #[Override]
    protected function paratestArguments(array $options): array
    {
        $arguments = parent::paratestArguments($options);

        if ($module = $this->localModule()) {
            $arguments[] = $module->path('tests');
        }

        return $arguments;
    }

    /**
     * Get the base environment variables.
     *
     * @return Collection<string, null|bool|int|string>
     */
    #[Override]
    protected function baseEnvironmentVariables(): Collection
    {
        $variables = parent::baseEnvironmentVariables();

        if (! $this->option('without-unrelated-modules') || ($module = $this->localModule()) === null) {
            return $variables;
        }

        $registry = $this->hypervel->make(ModuleRegistry::class);

        $keep = [
            $module->name => true,
            ...array_fill_keys($registry->dependenciesOf($module->name), true),
        ];

        foreach ($module->devRequires as $devRequirement) {
            $keep[$devRequirement] = true;

            foreach ($registry->dependenciesOf($devRequirement) as $dependency) {
                $keep[$dependency] = true;
            }
        }

        $disabled = array_values(array_filter(
            array_keys($registry->all()),
            fn (string $name): bool => ! isset($keep[$name]),
        ));

        return $variables->put('MODULES_DISABLED', implode(',', $disabled));
    }
}
