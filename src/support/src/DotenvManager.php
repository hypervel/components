<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Dotenv\Dotenv;
use Dotenv\Repository\RepositoryInterface;
use Hypervel\Support\Attributes\BootOnly;

use function array_fill_keys;

class DotenvManager
{
    private static ?RepositoryInterface $loadedRepository = null;

    /** @var list<non-empty-string> */
    private static array $loadedNames = [];

    /**
     * Get the names loaded from dotenv, excluding external environment variables.
     *
     * @return list<non-empty-string>
     */
    public static function getLoadedVariableNames(): array
    {
        return self::$loadedNames;
    }

    /**
     * Let a fresh Artisan process load its own file while keeping external overrides.
     *
     * @internal
     * @return array<string, false>
     */
    public static function freshProcessEnvironment(): array
    {
        return array_fill_keys(self::getLoadedVariableNames(), false);
    }

    /**
     * Load the worker's environment once. Use reload() to read it again.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function load(array $paths, ?string $name = null): void
    {
        self::loadOnce($paths, $name, allowMissing: false);
    }

    /**
     * Load once, treating a missing file as an empty environment.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function safeLoad(array $paths, ?string $name = null): void
    {
        self::loadOnce($paths, $name, allowMissing: true);
    }

    /** @param array<array-key, string> $paths */
    private static function loadOnce(array $paths, ?string $name, bool $allowMissing): void
    {
        if (self::$loadedRepository !== null) {
            return;
        }

        $repository = Env::getRepository();
        $dotenv = Dotenv::create($repository, $paths, $name);
        $values = $allowMissing ? $dotenv->safeLoad() : $dotenv->load();
        $names = [];

        foreach ($values as $key => $value) {
            // A bare name unsets the variable. An empty assignment writes an empty string.
            if ($value !== null) {
                $names[] = (string) $key;
            }
        }

        // @phpstan-ignore assign.propertyType (Dotenv rejects empty names and PHP converts numeric names to integer keys)
        self::$loadedNames = $names;
        self::$loadedRepository = $repository;
    }

    /**
     * Clear the previous file's values across the worker before reading the new file.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function reload(array $paths, ?string $name = null): void
    {
        static::flushState();
        static::safeLoad($paths, $name);
    }

    public static function flushState(): void
    {
        // Only the original writer owns these names, even if Env has changed adapters.
        if (self::$loadedRepository !== null) {
            foreach (self::$loadedNames as $name) {
                self::$loadedRepository->clear($name);
            }

            self::$loadedRepository = null;
            self::$loadedNames = [];
        }

        Env::flushRepository();
    }
}
