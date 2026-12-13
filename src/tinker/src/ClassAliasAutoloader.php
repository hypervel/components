<?php

declare(strict_types=1);

namespace Hypervel\Tinker;

use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Psy\Shell;

use function array_any;
use function array_map;
use function array_values;
use function class_alias;
use function dirname;
use function rtrim;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_starts_with;
use function trim;

class ClassAliasAutoloader
{
    /**
     * All of the discovered classes.
     *
     * @var array<string, string>
     */
    protected array $classes = [];

    /**
     * Path to the vendor directory.
     */
    protected string $vendorPath;

    /**
     * Explicitly included namespaces/classes.
     *
     * @var Collection<int, string>
     */
    protected Collection $includedAliases;

    /**
     * Excluded namespaces/classes.
     *
     * @var Collection<int, string>
     */
    protected Collection $excludedAliases;

    /**
     * Vendor link paths of local modules whose classes are aliased like application classes.
     *
     * @var list<string>
     */
    protected array $modulePaths;

    /**
     * Register a new alias loader instance.
     *
     * @param array<int, string> $includedAliases
     * @param array<int, string> $excludedAliases
     * @param array<int, string> $modulePaths
     */
    public static function register(
        Shell $shell,
        string $classMapPath,
        array $includedAliases = [],
        array $excludedAliases = [],
        array $modulePaths = [],
    ): static {
        return tap(new static($shell, $classMapPath, $includedAliases, $excludedAliases, $modulePaths), function ($loader) {
            spl_autoload_register([$loader, 'aliasClass']);
        });
    }

    /**
     * Create a new alias loader instance.
     *
     * @param array<int, string> $includedAliases
     * @param array<int, string> $excludedAliases
     * @param array<int, string> $modulePaths
     */
    public function __construct(
        protected Shell $shell,
        string $classMapPath,
        array $includedAliases = [],
        array $excludedAliases = [],
        array $modulePaths = [],
    ) {
        $this->vendorPath = dirname(dirname($classMapPath));
        $this->includedAliases = collect($includedAliases)
            ->map(static fn (string $alias): string => trim($alias, '\\'));
        $this->excludedAliases = collect($excludedAliases)
            ->map(static fn (string $alias): string => trim($alias, '\\'));
        $this->modulePaths = array_map(
            static fn (string $path): string => rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR,
            array_values($modulePaths),
        );

        $classes = require $classMapPath;
        $moduleClasses = [];

        foreach ($classes as $class => $path) {
            if (! $this->isAliasable($class, $path)) {
                continue;
            }

            $name = class_basename($class);

            if ($this->isModulePath($path)) {
                $moduleClasses[$name] ??= $class;

                continue;
            }

            if (! isset($this->classes[$name])) {
                $this->classes[$name] = $class;
            }
        }

        // Add module classes after application classes so application short names win collisions
        // even when a module namespace sorts alphabetically before the application's.
        foreach ($moduleClasses as $name => $class) {
            $this->classes[$name] ??= $class;
        }
    }

    /**
     * Find the closest class by name.
     */
    public function aliasClass(string $class): void
    {
        if (Str::contains($class, '\\')) {
            return;
        }

        $fullName = $this->classes[$class] ?? false;

        if ($fullName) {
            $this->shell->writeStdout("[!] Aliasing '{$class}' to '{$fullName}' for this Tinker session.\n");

            class_alias($fullName, $class);
        }
    }

    /**
     * Unregister the alias loader instance.
     */
    public function unregister(): void
    {
        spl_autoload_unregister([$this, 'aliasClass']);
    }

    /**
     * Handle the destruction of the instance.
     */
    public function __destruct()
    {
        $this->unregister();
    }

    /**
     * Determine whether a class may be aliased.
     */
    public function isAliasable(string $class, string $path): bool
    {
        if (! Str::contains($class, '\\')) {
            return false;
        }

        if ($this->includedAliases->contains(
            static fn (string $alias): bool => self::matchesAlias($class, $alias)
        )) {
            return true;
        }

        if (Str::startsWith($path, $this->vendorPath . DIRECTORY_SEPARATOR) && ! $this->isModulePath($path)) {
            return false;
        }

        if ($this->excludedAliases->contains(
            static fn (string $alias): bool => self::matchesAlias($class, $alias)
        )) {
            return false;
        }

        return true;
    }

    /**
     * Determine whether the given classmap path belongs to a local module.
     */
    protected function isModulePath(string $path): bool
    {
        return array_any(
            $this->modulePaths,
            static fn (string $modulePath): bool => str_starts_with($path, $modulePath),
        );
    }

    /**
     * Determine whether a class matches an alias boundary.
     */
    private static function matchesAlias(string $class, string $alias): bool
    {
        return $class === $alias || Str::startsWith($class, $alias . '\\');
    }
}
