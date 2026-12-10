<?php

declare(strict_types=1);

namespace Hypervel\Tinker;

use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Psy\Shell;

use function class_alias;
use function dirname;
use function spl_autoload_register;
use function spl_autoload_unregister;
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
     * Register a new alias loader instance.
     *
     * @param array<int, string> $includedAliases
     * @param array<int, string> $excludedAliases
     */
    public static function register(Shell $shell, string $classMapPath, array $includedAliases = [], array $excludedAliases = []): static
    {
        return tap(new static($shell, $classMapPath, $includedAliases, $excludedAliases), function ($loader) {
            spl_autoload_register([$loader, 'aliasClass']);
        });
    }

    /**
     * Create a new alias loader instance.
     *
     * @param array<int, string> $includedAliases
     * @param array<int, string> $excludedAliases
     */
    public function __construct(
        protected Shell $shell,
        string $classMapPath,
        array $includedAliases = [],
        array $excludedAliases = [],
    ) {
        $this->vendorPath = dirname(dirname($classMapPath));
        $this->includedAliases = collect($includedAliases)
            ->map(static fn (string $alias): string => trim($alias, '\\'));
        $this->excludedAliases = collect($excludedAliases)
            ->map(static fn (string $alias): string => trim($alias, '\\'));

        $classes = require $classMapPath;

        foreach ($classes as $class => $path) {
            if (! $this->isAliasable($class, $path)) {
                continue;
            }

            $name = class_basename($class);

            if (! isset($this->classes[$name])) {
                $this->classes[$name] = $class;
            }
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

        if (Str::startsWith($path, $this->vendorPath . DIRECTORY_SEPARATOR)) {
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
     * Determine whether a class matches an alias boundary.
     */
    private static function matchesAlias(string $class, string $alias): bool
    {
        return $class === $alias || Str::startsWith($class, $alias . '\\');
    }
}
