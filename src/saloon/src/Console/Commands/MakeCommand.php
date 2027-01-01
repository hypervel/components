<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Console\Commands;

use Closure;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use LogicException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Filesystem\Path;

use function array_filter;
use function array_map;
use function array_values;
use function basename;
use function dirname;
use function Hypervel\Filesystem\realpath_allow_missing;
use function Hypervel\Prompts\suggest;
use function is_string;
use function ltrim;
use function mb_strlen;
use function mb_strtolower;
use function rtrim;
use function str_contains;
use function str_replace;
use function trim;

abstract class MakeCommand extends GeneratorCommand
{
    /**
     * The default stub.
     */
    protected string $stub = '';

    /**
     * The namespace suffix beneath the integration.
     */
    protected string $namespace = '';

    /**
     * Create a new command instance.
     */
    public function __construct(
        Filesystem $files,
        protected Repository $config,
    ) {
        parent::__construct($files);
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/' . $this->resolveStubName());
    }

    /**
     * Get the stub file name.
     */
    protected function resolveStubName(): string
    {
        return $this->stub;
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        $namespace = $this->integrationNamespace();

        return str_replace(
            '{integration}',
            $this->getIntegration(),
            $namespace . $this->namespace,
        );
    }

    protected function integrationsPath(): string
    {
        if ($module = $this->localModule()) {
            return $module->sourcePath($this->moduleIntegrationsSubpath());
        }

        $path = Path::canonicalize($this->config->string('saloon.integrations_path'));
        $relative = $this->paths()->relativeToApp($path);

        return $relative === null ? realpath_allow_missing($path) : $this->sourcePath($relative);
    }

    protected function integrationNamespace(): string
    {
        $namespace = $this->localModule() ? null : $this->config->nullableString('saloon.integrations_namespace');
        if ($namespace === '') {
            throw new LogicException('The [saloon.integrations_namespace] configuration value must be null or a non-empty string.');
        }
        if ($namespace !== null) {
            return trim($namespace, '\\');
        }

        $source = $this->sourcePath();
        $path = $this->integrationsPath();
        if (! Path::isBasePath($source, $path)) {
            throw new LogicException('The [saloon.integrations_namespace] configuration value is required when the integrations path is outside the application directory.');
        }

        return rtrim($this->rootNamespace() . str_replace('/', '\\', Path::makeRelative($path, $source)), '\\');
    }

    protected function moduleIntegrationsSubpath(): string
    {
        return $this->paths()->relativeToApp(Path::canonicalize($this->config->string('saloon.integrations_path'))) ?? 'Http/Integrations';
    }

    /**
     * Get the selected integration name.
     */
    protected function getIntegration(): string
    {
        $integration = $this->argument('integration');

        if (! is_string($integration)) {
            throw new LogicException('The integration argument must be a string.');
        }

        return $integration;
    }

    /**
     * Get the console command arguments.
     *
     * @return array<mixed, mixed>
     */
    protected function getArguments(): array
    {
        return [
            ['integration', InputArgument::REQUIRED, 'The related integration'],
            ...parent::getArguments(),
        ];
    }

    /**
     * Prompt for missing input arguments using the returned questions.
     *
     * @return array<string, array{string, string}|Closure(): (array<int, string>|bool|int|string)|string>
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'integration' => fn () => suggest(
                label: 'What is the related integration?',
                options: fn (string $value) => $this->getExistingIntegrations($value),
                required: true,
                hint: 'Start typing to search or enter a new integration name'
            ),
        ];
    }

    /**
     * Get existing integrations filtered by the search value.
     *
     * @return array<int, string>
     */
    protected function getExistingIntegrations(string $search = ''): array
    {
        $path = $this->localModule() ? $this->integrationsPath() : Path::canonicalize($this->config->string('saloon.integrations_path'));
        $directories = $this->paths()->existingSourceDirectories($path);
        if ($directories === []) {
            return [];
        }

        $integrations = array_map(basename(...), $this->files->directories($directories));

        if (mb_strlen($search) === 0) {
            return $integrations;
        }

        return array_values(array_filter(
            $integrations,
            fn (string $integration): bool => str_contains(mb_strtolower($integration), mb_strtolower($search))
        ));
    }

    protected function getPath(string $name): string
    {
        $path = parent::getPath($name);
        $input = str_replace('/', '\\', ltrim($this->getNameInput(), '\/'));
        if ($name !== $input) {
            $relative = Str::after($name, $this->integrationNamespace() . '\\');
            $expected = $this->integrationsPath() . '/' . str_replace('\\', '/', $relative) . '.php';
            if ($path !== $expected && ! $this->files->exists($path)) {
                $this->fail('Map saloon.integrations_namespace to saloon.integrations_path in composer.json.');
            }
        }

        return $path;
    }
}
