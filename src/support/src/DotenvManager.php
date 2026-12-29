<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Dotenv\Dotenv;
use Hypervel\Support\Attributes\BootOnly;

use function array_fill_keys;

class DotenvManager
{
    /**
     * The keys and values loaded from the last load/reload call.
     *
     * @var null|array<array-key, null|string>
     */
    protected static ?array $cachedValues = null;

    /**
     * Get the names loaded from dotenv, excluding external environment variables.
     *
     * @return list<non-empty-string>
     */
    public static function getLoadedVariableNames(): array
    {
        $names = [];

        // Dotenv rejects empty names, but PHP converts integer strings to integer keys.
        foreach (static::$cachedValues ?? [] as $name => $value) {
            $names[] = (string) $name;
        }

        // @phpstan-ignore return.type (Dotenv's parser rejects empty names)
        return $names;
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
     * Load environment variables from the given paths.
     *
     * This is a one-shot method — subsequent calls return early if values
     * have already been loaded. Use reload() to re-read the env file.
     *
     * Loaded values and the one-shot cache persist for the worker lifetime
     * and affect every subsequent request.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function load(array $paths, ?string $name = null): void
    {
        if (static::$cachedValues !== null) {
            return;
        }

        static::$cachedValues = static::createDotenv($paths, $name)->load();
    }

    /**
     * Load environment variables, ignoring missing files.
     *
     * Same one-shot semantics as load(), but uses Dotenv's safeLoad()
     * which returns an empty array if the file doesn't exist instead
     * of throwing. InvalidFileException is still thrown for malformed files.
     *
     * Loaded values and the one-shot cache persist for the worker lifetime
     * and affect every subsequent request.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function safeLoad(array $paths, ?string $name = null): void
    {
        if (static::$cachedValues !== null) {
            return;
        }

        static::$cachedValues = static::createDotenv($paths, $name)->safeLoad();
    }

    /**
     * Reload environment variables from the given paths.
     *
     * Deletes previously loaded env vars from putenv, resets the Env
     * repository's ImmutableWriter so it treats all keys as writable,
     * then safely re-reads the env file. A missing file publishes an empty
     * environment instead of retaining values from the previous load.
     *
     * Reloading mutates process-global environment values observed by every
     * concurrent and subsequent request in the worker.
     *
     * @param array<array-key, string> $paths
     */
    #[BootOnly]
    public static function reload(array $paths, ?string $name = null): void
    {
        if (static::$cachedValues !== null) {
            Env::deleteMany(static::getLoadedVariableNames());
        }

        Env::flushRepository();

        static::$cachedValues = null;
        static::safeLoad($paths, $name);
    }

    /**
     * Create a Dotenv instance using Env's repository.
     *
     * @param array<array-key, string> $paths
     */
    protected static function createDotenv(array $paths, ?string $name = null): Dotenv
    {
        return Dotenv::create(Env::getRepository(), $paths, $name);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        // Delete previously loaded env vars before clearing internal tracking,
        // so immutable repositories don't see stale values on next load().
        if (static::$cachedValues !== null) {
            Env::deleteMany(static::getLoadedVariableNames());
        }

        Env::flushRepository();

        static::$cachedValues = null;
    }
}
