<?php

declare(strict_types=1);

namespace Hypervel\Support\Modules;

use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use RuntimeException;

use function array_all;
use function array_diff_key;
use function array_filter;
use function array_find_key;
use function array_flip;
use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_pop;
use function array_push;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function implode;
use function ltrim;
use function max;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;
use function uksort;

class ModuleRegistry
{
    /**
     * The installed modules in load order, keyed by name.
     *
     * @var array<string, Module>
     */
    protected array $modules;

    /**
     * The enabled modules in load order, keyed by name.
     *
     * @var array<string, Module>
     */
    protected array $enabled;

    /**
     * The module names keyed by their PSR-4 prefixes, without the trailing backslash.
     *
     * @var array<string, string>
     */
    protected array $prefixes = [];

    /**
     * Create a new module registry instance.
     *
     * @param array<string, array<string, mixed>> $manifest the package manifest records of the installed modules, keyed by package name
     * @param array<int, string> $disabled the names of the disabled modules
     *
     * @throws LogicException when modules require each other, or an enabled module requires a disabled one
     * @throws RuntimeException when the directory of an installed module does not exist
     */
    public function __construct(
        array $manifest,
        string $vendorPath,
        protected array $disabled = [],
    ) {
        $names = array_map(fn (array $record): string => $record['module']['name'], $manifest);
        $disabledNames = array_flip($disabled);
        $modules = [];
        $priorities = [];

        foreach ($manifest as $package => $record) {
            $module = $record['module'];
            $name = $module['name'];
            $installPath = $module['install_path'];
            $path = str_starts_with($installPath, '/')
                ? $installPath
                : $vendorPath . '/composer/' . $installPath;

            if (($realPath = realpath($path)) === false) {
                throw new RuntimeException(
                    "The directory of the module [{$name}] does not exist at [{$path}]. Run [composer install] if the installed modules changed, for example after switching branches, or [composer remove {$package}] if the directory was deleted."
                );
            }

            $modules[$name] = new Module(
                name: $name,
                package: $package,
                version: $record['version'] ?? null,
                path: $realPath,
                namespaces: $module['namespaces'],
                requires: array_values(array_intersect_key($names, array_flip($module['requires']))),
                devRequires: array_values(array_intersect_key($names, array_flip($module['dev_requires']))),
                providers: array_values((array) ($record['providers'] ?? [])),
                local: $module['local'],
            );

            // A disabled module's providers are never loaded, not even to read their priority.
            $priorities[$name] = isset($disabledNames[$name]) ? 0 : $this->priority($modules[$name]->providers);

            foreach ($module['namespaces'] as $prefix => $directories) {
                $this->prefixes[rtrim($prefix, '\\')] = $name;
            }
        }

        $this->modules = $this->order($modules, $priorities);
        $this->enabled = array_diff_key($this->modules, $disabledNames);

        foreach ($this->enabled as $module) {
            foreach ($module->requires as $requirement) {
                if (! isset($this->enabled[$requirement])) {
                    throw new LogicException(
                        "The module [{$module->name}] requires the module [{$requirement}], which is disabled. Enable [{$requirement}] or disable [{$module->name}]."
                    );
                }
            }
        }
    }

    /**
     * Get all installed modules in load order, keyed by name.
     *
     * @return array<string, Module>
     */
    public function all(): array
    {
        return $this->modules;
    }

    /**
     * Get the enabled modules in load order, keyed by name.
     *
     * @return array<string, Module>
     */
    public function enabled(): array
    {
        return $this->enabled;
    }

    /**
     * Get the module with the given name.
     */
    public function find(string $name): ?Module
    {
        return $this->modules[$name] ?? null;
    }

    /**
     * Get the module with the given name or throw an exception.
     *
     * @throws InvalidArgumentException
     */
    public function findOrFail(string $name): Module
    {
        return $this->modules[$name] ?? throw new InvalidArgumentException("Module [{$name}] is not installed.");
    }

    /**
     * Determine if a module with the given name is installed.
     */
    public function has(string $name): bool
    {
        return isset($this->modules[$name]);
    }

    /**
     * Determine if the module with the given name is installed and enabled.
     */
    public function isEnabled(string $name): bool
    {
        return isset($this->enabled[$name]);
    }

    /**
     * Get the module that the given class belongs to.
     */
    public function forClass(string $class): ?Module
    {
        $class = ltrim($class, '\\');

        // Walking up the class's own namespace finds the longest matching prefix
        // without comparing the class against every prefix of every module.
        while (($position = strrpos($class, '\\')) !== false) {
            $class = substr($class, 0, $position);

            if (isset($this->prefixes[$class])) {
                return $this->modules[$this->prefixes[$class]];
            }
        }

        return null;
    }

    /**
     * Get the module that contains the given real path.
     */
    public function forPath(string $path): ?Module
    {
        $match = null;

        foreach ($this->modules as $module) {
            if (($path === $module->path() || str_starts_with($path, $module->path() . '/'))
                && ($match === null || strlen($module->path()) > strlen($match->path()))) {
                $match = $module;
            }
        }

        return $match;
    }

    /**
     * Get the class name that a module's autoloading gives the file at the given real path.
     */
    public function classFromFile(string $path): ?string
    {
        return $this->forPath($path)?->classFromFile($path);
    }

    /**
     * Get the names of the modules that the given module requires, directly and through other modules.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public function dependenciesOf(string $name): array
    {
        $dependencies = [];
        $pending = $this->findOrFail($name)->requires;

        while ($pending !== []) {
            $dependency = array_pop($pending);

            if (! isset($dependencies[$dependency])) {
                $dependencies[$dependency] = true;

                array_push($pending, ...$this->modules[$dependency]->requires);
            }
        }

        return array_keys(array_intersect_key($this->modules, $dependencies));
    }

    /**
     * Get the disabled names that match no installed module.
     *
     * Names are compared exactly as given, so a misspelled name is listed here
     * while the module it was meant for stays enabled.
     *
     * @return list<string>
     */
    public function unknownDisabled(): array
    {
        return array_values(array_unique(array_filter(
            $this->disabled,
            fn (string $name): bool => ! isset($this->modules[$name])
        )));
    }

    /**
     * Get the highest registration priority among the given providers.
     *
     * @param list<class-string> $providers
     */
    protected function priority(array $providers): int
    {
        $priorities = array_map(
            fn (string $provider): int => (new ReflectionClass($provider))->getDefaultProperties()['priority'] ?? 0,
            $providers
        );

        return $priorities === [] ? 0 : max($priorities);
    }

    /**
     * Put the modules in load order.
     *
     * A module comes after the modules it requires. Modules that are free to load at the
     * same point are ordered by priority, highest first, and then by name.
     *
     * @param array<string, Module> $modules
     * @param array<string, int> $priorities
     * @return array<string, Module>
     *
     * @throws LogicException
     */
    protected function order(array $modules, array $priorities): array
    {
        uksort($modules, fn (string $a, string $b): int => [$priorities[$b], $a] <=> [$priorities[$a], $b]);

        $ordered = [];

        while ($modules !== []) {
            $name = array_find_key($modules, fn (Module $module): bool => array_all(
                $module->requires,
                fn (string $requirement): bool => isset($ordered[$requirement])
            ));

            if ($name === null) {
                $cycle = $this->cycle($modules);
                $packages = implode(' ', array_map(
                    fn (string $cycleName): string => $modules[$cycleName]->package,
                    array_slice($cycle, 0, -1)
                ));

                throw new LogicException(
                    'Modules must not require each other, but these do: [' . implode(' -> ', $cycle) . "]. Remove the circular requirement from the module's composer.json and run [composer update {$packages}], since Artisan cannot start until Composer has the updated metadata."
                );
            }

            $ordered[$name] = $modules[$name];

            unset($modules[$name]);
        }

        return $ordered;
    }

    /**
     * Get the names along a requirement cycle among the given modules, ending where it starts.
     *
     * @param non-empty-array<string, Module> $modules modules that each require at least one of the others
     * @return list<string>
     */
    protected function cycle(array $modules): array
    {
        $path = [];
        $name = array_key_first($modules);

        while (($start = array_search($name, $path, true)) === false) {
            $path[] = $name;

            foreach ($modules[$name]->requires as $requirement) {
                if (isset($modules[$requirement])) {
                    $name = $requirement;

                    break;
                }
            }
        }

        return [...array_slice($path, $start), $name];
    }
}
