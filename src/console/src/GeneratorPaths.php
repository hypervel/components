<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;

use function array_diff;
use function array_filter;
use function array_find;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function in_array;
use function is_dir;
use function is_file;
use function ltrim;
use function realpath;
use function reset;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

final class GeneratorPaths
{
    public readonly string $root;

    /** @var array<string, list<string>> */
    private array $directories;

    /** @var list<string> */
    private array $sources;

    private readonly string $runtime;

    private string $vendor;

    public function __construct(
        private readonly Application $app,
        private readonly Filesystem $files,
        public readonly bool $package = false,
    ) {
        $this->runtime = self::absolute($app->basePath());
        $this->root = $package ? self::absolute($app->projectPath()) : $this->runtime;
    }

    /** @return array<string, list<string>> */
    private function directories(): array
    {
        if (isset($this->directories)) {
            return $this->directories;
        }

        /** @var array{autoload?: array{'psr-4'?: array<string, list<string>|string>}, 'autoload-dev'?: array{'psr-4'?: array<string, list<string>|string>}} $manifest */
        $manifest = $this->files->json($this->root . '/composer.json', JSON_THROW_ON_ERROR);
        $source = $manifest['autoload']['psr-4'] ?? [];
        $development = $manifest['autoload-dev']['psr-4'] ?? [];
        $directories = [];
        foreach ($source + $development as $prefix => $paths) {
            if ($prefix !== '') {
                $directories[$prefix] = array_map(fn (string $path) => self::absolute($this->root . '/' . $path), (array) $paths);
            }
        }

        if (! $this->package) {
            $app = $this->app;
            $directories[$app->getNamespace()][0] = self::absolute($app->path());
            $directories['Tests\\'] ??= [$this->root . '/tests'];
            $directories['Database\Factories\\'][0] = self::absolute($app->databasePath('factories'));
            $directories['Database\Seeders\\'][0] = self::absolute($app->databasePath('seeders'));
        }

        $sources = [];
        foreach (array_keys($source) as $prefix) {
            if ($prefix !== '' && ! str_ends_with('\\' . $prefix, '\Tests\\')
                && ! str_ends_with('\\' . $prefix, '\Database\Factories\\')
                && ! str_ends_with('\\' . $prefix, '\Database\Seeders\\')) {
                $sources[] = $prefix;
            }
        }
        if ($this->package) {
            sort($sources, SORT_STRING);
            $roots = [];
            foreach ($sources as $prefix) {
                // A more specific mapping changes the path, not the package's root namespace.
                if ($roots === [] || ! str_starts_with($prefix, $roots[array_key_last($roots)])) {
                    $roots[] = $prefix;
                }
            }
            $sources = $roots;
        }

        $this->sources = $sources;

        return $this->directories = $directories;
    }

    public static function absolute(string $path): string
    {
        $path = rtrim($path, '/') ?: '/';
        // A mapped directory may not have its first file yet.
        $suffix = '';
        while (($root = realpath($path)) === false) {
            if ($path === dirname($path)) {
                throw new ManuallyFailedException("Cannot resolve [{$path}{$suffix}].");
            }
            $suffix = '/' . basename($path) . $suffix;
            $path = dirname($path);
        }

        return rtrim($root, '/') . $suffix;
    }

    public function ensureDestination(string $path): void
    {
        if (in_array('..', explode('/', $path), true)) {
            throw new ManuallyFailedException("Generated paths cannot contain parent directory segments [{$path}].");
        }

        if ($this->app->basePath() === $this->app->projectPath()) {
            return;
        }

        $target = self::absolute($path);
        if ($this->package ? ! $this->inProject($target) : ! str_starts_with($target, $this->root . '/')) {
            throw new ManuallyFailedException("Generate files inside [{$this->root}]. Cannot write [{$path}].");
        }
    }

    private function inProject(string $path): bool
    {
        $this->vendor ??= self::absolute(Composer::vendorPath($this->root));
        $path .= '/';

        return str_starts_with($path, $this->root . '/')
            && ! str_starts_with($path, $this->runtime . '/')
            && ! str_starts_with($path, $this->vendor . '/');
    }

    public function migrationDirectory(?Module $module): string
    {
        if ($this->package && $module === null) {
            $this->directories();
            if (count($this->sources) > 1) {
                throw new ManuallyFailedException('Multiple source namespaces. Select a local --module or generate the model without a migration and run make:migration --path=… separately.');
            }
        }

        $directory = $module?->path('database/migrations')
            ?? ($this->package ? $this->root . '/database/migrations' : $this->app->databasePath('migrations'));
        $this->ensureDestination($directory);

        return $directory;
    }

    public function stub(string $shipped): string
    {
        $published = $this->root . '/stubs/' . basename($shipped);

        return is_file($published) ? $published : $shipped;
    }

    public function sourceNamespace(string $name): string
    {
        $directories = $this->directories();
        $prefix = self::matchingPrefix($name, $this->sources);

        if (! $this->package) {
            return $prefix ?? $this->app->getNamespace();
        }

        return $prefix ?? self::matchingPrefix($name, array_keys($directories))
            ?? $this->solePrefix($name, $this->sources, 'source');
    }

    public function relativeToApp(string $path): ?string
    {
        $app = $this->app->path();
        if (! str_starts_with($path . '/', $app . '/')) {
            $path = self::absolute($path);
            $app = self::absolute($app);
        }

        return str_starts_with($path . '/', $app . '/') ? substr($path, strlen($app) + 1) : null;
    }

    /** @return list<string> */
    public function existingSourceDirectories(string $path): array
    {
        $relative = $this->package ? $this->relativeToApp($path) : null;
        if ($relative === null) {
            return is_dir($path) ? [$path] : [];
        }

        $directories = $this->directories();
        $roots = [];
        foreach ($this->sources as $prefix) {
            foreach ($directories[$prefix] as $directory) {
                $candidate = $directory . '/' . $relative;
                if (is_dir($candidate)) {
                    $roots[$candidate] = true;
                }
            }
        }

        return array_keys($roots);
    }

    public function testNamespace(string $name): string
    {
        $tests = array_filter(array_keys($this->directories()), static fn (string $prefix) => $prefix === 'Tests\\' || str_ends_with($prefix, '\Tests\\'));

        $tests = array_values($tests);

        return self::matchingPrefix($name, $tests) ?? ($this->package ? $this->solePrefix($name, $tests, 'test') : 'Tests\\');
    }

    /** @param list<string> $prefixes */
    private function solePrefix(string $name, array $prefixes, string $kind): string
    {
        if (count($prefixes) === 1) {
            return $prefixes[0];
        }

        throw new ManuallyFailedException("Cannot select a {$kind} namespace for [{$name}]. Declare a PSR-4 mapping and use the fully qualified class name.");
    }

    /** @param list<string> $prefixes */
    private static function matchingPrefix(string $class, array $prefixes): ?string
    {
        $match = null;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($class, $prefix) && ($match === null || strlen($prefix) > strlen($match))) {
                $match = $prefix;
            }
        }

        return $match;
    }

    public function owns(string $class): bool
    {
        return self::matchingPrefix($class, array_keys($this->directories())) !== null;
    }

    public function sourcePath(string $prefix, string $path): string
    {
        $root = $this->directories()[$prefix][0];

        return $path === '' ? $root : $root . '/' . ltrim($path, '/');
    }

    public function classPath(string $class, ?Module $module): string
    {
        if ($module?->path() === $this->root) {
            $module = null;
        }

        $directories = $module->namespaces ?? $this->directories();
        $prefix = self::matchingPrefix($class, array_keys($directories));
        if ($prefix === null || str_contains($class, '.')) {
            throw new ManuallyFailedException("No local PSR-4 mapping for [{$class}].");
        }

        $roots = $directories[$prefix];
        if ($module !== null) {
            $roots = array_map(fn (string $path) => self::absolute($module->path($path)), $roots);
        } elseif ($this->package || ! in_array($prefix, [$this->app->getNamespace(), 'Tests\\', 'Database\Factories\\', 'Database\Seeders\\'], true)) {
            $active = Composer::getLoader()->getPrefixesPsr4()[$prefix] ?? [];
            if (array_diff($roots, array_map(self::absolute(...), $active)) !== []) {
                throw new ManuallyFailedException("The PSR-4 mapping for [{$prefix}] is not loaded. Run composer dump-autoload.");
            }
        }

        $file = '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        $root = array_find($roots, static fn (string $path) => file_exists($path . $file));

        return ($root ?? $roots[0]) . $file;
    }

    /** @return array{string, string} */
    public function viewDirectory(?string $namespace): array
    {
        $app = $this->app;
        $modules = $app->make(ModuleRegistry::class);
        $matches = [];

        foreach ($app->make('view')->getFinder()->getHints() as $hint => $paths) {
            if ($hint === '' || ($namespace !== null && $hint !== $namespace)) {
                continue;
            }

            foreach ($paths as $path) {
                $path = self::absolute($path);
                if ($this->inProject($path) && $modules->forPath($path) === null) {
                    $matches[$hint . '::' . $path] = [$hint, $path];
                }
            }
        }

        if (count($matches) !== 1) {
            throw new ManuallyFailedException('Register one package view directory with loadViewsFrom() or select a registered namespace, e.g. courier::mail.order-shipped.');
        }

        return reset($matches);
    }
}
