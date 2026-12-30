<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Dotenv\Repository\Adapter\AdapterInterface;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use PhpOption\None;
use PhpOption\Option;
use PhpOption\Some;
use RuntimeException;
use SensitiveParameter;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function is_null;
use function is_string;
use function preg_match;
use function str_replace;
use function strtolower;

class Env
{
    /**
     * Indicates if the putenv adapter is enabled.
     */
    protected static bool $putenv = true;

    /**
     * The environment repository instance.
     */
    protected static ?RepositoryInterface $repository = null;

    /**
     * The adapters used to build the current repository.
     *
     * Stored so that deleteMany() can remove values from all adapters
     * without leaking adapter construction details to external callers.
     *
     * @var AdapterInterface[]
     */
    protected static array $adapters = [];

    /**
     * The list of custom adapters for loading environment variables.
     *
     * @var array<Closure(): (AdapterInterface|class-string<AdapterInterface>)>
     */
    protected static array $customAdapters = [];

    /**
     * Enable the putenv adapter.
     *
     * The setting and cached repository persist in static properties for the
     * worker lifetime and affect every subsequent env lookup.
     */
    #[BootOnly]
    public static function enablePutenv(): void
    {
        static::$putenv = true;
        static::$repository = null;
    }

    /**
     * Flush the environment repository.
     *
     * Clears the worker-wide repository cache; concurrent env lookups may
     * rebuild with different adapter state.
     *
     * Clears the cached repository so the next getRepository() call creates
     * a fresh instance with a new ImmutableWriter. This is required before
     * reloading env files — the ImmutableWriter tracks which keys it loaded
     * and refuses to overwrite "externally defined" keys. Flushing creates
     * a clean writer that treats all keys as writable.
     */
    #[BootOrTestsOnly]
    public static function flushRepository(): void
    {
        static::$repository = null;
        static::$adapters = [];
    }

    /**
     * Delete the given environment variable keys from all adapters.
     *
     * Bypasses the repository's ImmutableWriter and deletes directly
     * from each adapter. This is used during env reload to clear
     * previously loaded values before re-reading the env file.
     *
     * Also clears the keys from the default adapter superglobals
     * ($_SERVER, $_ENV) which are always present via createWithDefaultAdapters().
     *
     * @param array<array-key, non-empty-string> $keys
     */
    public static function deleteMany(array $keys): void
    {
        foreach ($keys as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
        }

        foreach (static::$adapters as $adapter) {
            foreach ($keys as $key) {
                $adapter->delete($key);
            }
        }
    }

    /**
     * Disable the putenv adapter.
     *
     * The setting and cached repository persist in static properties for the
     * worker lifetime and affect every subsequent env lookup.
     */
    #[BootOnly]
    public static function disablePutenv(): void
    {
        static::$putenv = false;
        static::$repository = null;
    }

    /**
     * Register a custom adapter creator Closure.
     *
     * Custom adapters persist in a static property for the worker lifetime
     * and affect every subsequent env repository build.
     *
     * @param Closure(): (AdapterInterface|class-string<AdapterInterface>) $callback
     */
    #[BootOnly]
    public static function extend(Closure $callback, ?string $name = null): void
    {
        if (! is_null($name)) {
            static::$customAdapters[$name] = $callback;
        } else {
            static::$customAdapters[] = $callback;
        }

        static::$repository = null;
    }

    /**
     * Get the environment repository instance.
     */
    public static function getRepository(): RepositoryInterface
    {
        if (static::$repository === null) {
            $adapters = static::buildAdapters();
            $builder = RepositoryBuilder::createWithDefaultAdapters();

            foreach ($adapters as $adapter) {
                $builder = $builder->addAdapter($adapter);
            }

            static::$adapters = $adapters;
            static::$repository = $builder->immutable()->make();
        }

        return static::$repository;
    }

    /**
     * Build the list of additional adapters for the repository.
     *
     * @return AdapterInterface[]
     */
    protected static function buildAdapters(): array
    {
        $adapters = [];

        if (static::$putenv) {
            $adapter = PutenvAdapter::create();
            if ($adapter->isDefined()) {
                $adapters[] = $adapter->get();
            }
        }

        foreach (static::$customAdapters as $callback) {
            $result = $callback();

            // Callbacks may return an adapter instance or a class-string
            // (same as RepositoryBuilder::addAdapter accepts). Resolve
            // class-strings to instances so deleteMany() can call ->delete().
            if (is_string($result)) {
                $instance = $result::create();
                if ($instance->isDefined()) {
                    $adapters[] = $instance->get();
                }
            } else {
                $adapters[] = $result;
            }
        }

        return $adapters;
    }

    /**
     * Get the value of an environment variable.
     *
     * @template TDefault
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return null|bool|string|TDefault
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return self::getOption($key)->getOrCall(fn () => value($default));
    }

    /**
     * Get a comma-separated environment variable as an array.
     *
     * @param array<int, string> $default
     * @return array<int, string>
     *
     * @throws InvalidArgumentException
     */
    public static function getArray(string $key, array $default = []): array
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (getArray() is an Env reader built on get())
        $value = static::get($key);

        if (! filled($value)) {
            return $default;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Environment variable [{$key}] cannot be read as an array.");
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * Get the value of a required environment variable.
     *
     * @throws RuntimeException
     */
    public static function getOrFail(string $key): mixed
    {
        return self::getOption($key)->getOrThrow(new RuntimeException("Environment variable [{$key}] has no value."));
    }

    /**
     * Write an array of key-value pairs to the environment file.
     *
     * @param array<array-key, bool|EnvTemplate|float|int|string> $variables
     *
     * @throws RuntimeException
     * @throws FileNotFoundException
     */
    public static function writeVariables(#[SensitiveParameter] array $variables, string $pathToFile, bool $overwrite = false): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        (new EnvFile($filesystem, $pathToFile))->write($variables, $overwrite);
    }

    /**
     * Write a single key-value pair to the environment file.
     *
     * @throws RuntimeException
     * @throws FileNotFoundException
     */
    public static function writeVariable(string $key, #[SensitiveParameter] bool|float|int|string|EnvTemplate $value, string $pathToFile, bool $overwrite = false): void
    {
        self::writeVariables([$key => $value], $pathToFile, $overwrite);
    }

    /**
     * Quote a value for a dotenv entry.
     *
     * @internal
     */
    public static function quoteValue(#[SensitiveParameter] string|EnvTemplate $value): string
    {
        return '"' . str_replace(
            ['\\', '"', '$', "\n", "\r", "\f", "\t", "\v"],
            ['\\\\', '\"', $value instanceof EnvTemplate ? '$' : '\$', '\n', '\r', '\f', '\t', '\v'],
            $value instanceof EnvTemplate ? $value->text : $value,
        ) . '"';
    }

    /**
     * Get the possible option for this environment variable.
     *
     * @return Option<mixed>
     */
    protected static function getOption(string $key): Option
    {
        $value = static::getRepository()->get($key);

        if ($value === null) {
            return None::create();
        }

        return new Some(match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'empty', '(empty)' => '',
            'null', '(null)' => null,
            default => preg_match('/\A([\'"])(.*)\1\z/', $value, $matches) ? $matches[2] : $value,
        });
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$putenv = true;
        static::$repository = null;
        static::$adapters = [];
        static::$customAdapters = [];
    }
}
