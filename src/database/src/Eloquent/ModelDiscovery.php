<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

use function array_unique;
use function array_values;
use function class_exists;
use function is_a;
use function is_dir;
use function is_string;
use function realpath;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

class ModelDiscovery
{
    /**
     * Concrete models discovered from conventional directories for this application.
     *
     * @var null|list<class-string<Model>>
     */
    protected ?array $discoveredModels = null;

    /**
     * Create a new model discovery helper.
     */
    public function __construct(
        protected Application $app,
        protected ModuleRegistry $modules,
    ) {
    }

    /**
     * Get the existing real paths of the application and enabled module model directories.
     *
     * @return list<string>
     */
    public function directories(): array
    {
        $paths = [];

        if (is_dir($appModels = $this->app->path('Models')) && ($realPath = realpath($appModels)) !== false) {
            $paths[] = $realPath;
        }

        foreach ($this->modules->enabled() as $module) {
            if (is_dir($moduleModels = $module->sourcePath('Models')) && ($realPath = realpath($moduleModels)) !== false) {
                $paths[] = $realPath;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Discover concrete Eloquent model classes from conventional model directories.
     *
     * @return list<class-string<Model>>
     */
    public function discover(): array
    {
        if ($this->discoveredModels !== null) {
            return $this->discoveredModels;
        }

        $directories = $this->directories();

        if ($directories === []) {
            return $this->discoveredModels = [];
        }

        $models = [];

        foreach ($this->classesIn($directories) as $class) {
            if (
                ! class_exists($class)
                || ! is_a($class, Model::class, true)
                || ! (new ReflectionClass($class))->isInstantiable()
            ) {
                continue;
            }

            /** @var class-string<Model> $class */
            $models[] = $class;
        }

        return $this->discoveredModels = array_values(array_unique($models));
    }

    /**
     * Map every PHP file under the given directory or directories to its conventional class name.
     *
     * @param array<int, string>|string $directories
     * @return Collection<int, string>
     */
    public function classesIn(array|string $directories): Collection
    {
        return (new Collection(Finder::create()->in($directories)->files()->name('*.php')))
            ->map(function ($file): ?string {
                $realPath = $file->getRealPath();

                return is_string($realPath) ? $this->classFromFile($realPath) : null;
            })
            ->filter(static fn (?string $class): bool => $class !== null)
            ->values();
    }

    /**
     * Resolve the conventional class name for a file's real path.
     */
    public function classFromFile(string $realPath): ?string
    {
        if (($moduleClass = $this->modules->classFromFile($realPath)) !== null) {
            return $moduleClass;
        }

        if (! str_ends_with($realPath, '.php')) {
            return null;
        }

        $appPath = realpath($this->app->path());

        if ($appPath === false) {
            return null;
        }

        $prefix = $appPath . DIRECTORY_SEPARATOR;

        if (! str_starts_with($realPath, $prefix)) {
            return null;
        }

        return $this->app->getNamespace() . str_replace(
            '/',
            '\\',
            substr($realPath, strlen($prefix), -4),
        );
    }

    /**
     * Determine whether a concrete class lives in a conventional model directory and maps to its exact class name.
     *
     * @param class-string $class
     */
    public function isInConventionalDirectory(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable()) {
            return false;
        }

        $fileName = $reflection->getFileName();

        if ($fileName === false || ($realPath = realpath($fileName)) === false) {
            return false;
        }

        foreach ($this->directories() as $directory) {
            if (! str_starts_with($realPath, $directory . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $module = $this->modules->forPath($realPath);

            if ($module !== null && ! $this->modules->isEnabled($module->name)) {
                return false;
            }

            return $this->classFromFile($realPath) === $class;
        }

        return false;
    }
}
