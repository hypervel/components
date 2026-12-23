<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Dotenv\Parser\Entry;
use Dotenv\Parser\EntryParser;
use Dotenv\Parser\Lines;
use Dotenv\Repository\Adapter\AdapterInterface;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;
use PhpOption\Option;
use RuntimeException;

use function addslashes;
use function array_filter;
use function array_map;
use function array_merge;
use function array_slice;
use function array_splice;
use function array_values;
use function clearstatcache;
use function count;
use function explode;
use function implode;
use function is_null;
use function is_string;
use function preg_match;
use function realpath;
use function str_contains;
use function str_replace;
use function str_starts_with;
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
     * @var array<Closure>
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
     * @param array<string, mixed> $variables
     *
     * @throws RuntimeException
     * @throws FileNotFoundException
     */
    public static function writeVariables(array $variables, string $pathToFile, bool $overwrite = false): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        $pathToFile = realpath($pathToFile) ?: $pathToFile;
        $lines = explode(PHP_EOL, $filesystem->get($pathToFile));

        foreach ($variables as $key => $value) {
            $lines = self::addVariableToEnvContents($key, $value, $lines, $overwrite);
        }

        $filesystem->replace($pathToFile, implode(PHP_EOL, $lines), self::fileMode($pathToFile));
    }

    /**
     * Write a single key-value pair to the environment file.
     *
     * @throws RuntimeException
     * @throws FileNotFoundException
     */
    public static function writeVariable(string $key, mixed $value, string $pathToFile, bool $overwrite = false): void
    {
        $filesystem = new Filesystem;

        if ($filesystem->missing($pathToFile)) {
            throw new RuntimeException("The file [{$pathToFile}] does not exist.");
        }

        $pathToFile = realpath($pathToFile) ?: $pathToFile;
        $envContent = $filesystem->get($pathToFile);

        $lines = explode(PHP_EOL, $envContent);
        $lines = self::addVariableToEnvContents($key, $value, $lines, $overwrite);

        $filesystem->replace($pathToFile, implode(PHP_EOL, $lines), self::fileMode($pathToFile));
    }

    /**
     * Add a variable to the environment file contents.
     *
     * @param array<int, string> $envLines
     * @return array<int, string>
     */
    protected static function addVariableToEnvContents(string $key, mixed $value, array $envLines, bool $overwrite): array
    {
        $prefix = explode('_', $key)[0] . '_';
        $lastPrefixIndex = -1;
        $lastReferenceIndex = -1;
        $assignment = null;

        $stringValue = (string) $value;
        $shouldQuote = preg_match('/^[a-zA-Z0-9]+$/', $stringValue) === 0;
        $resolvesReferences = is_string($value) && str_contains($stringValue, '${') && ! str_contains($stringValue, '"');

        $lineToAdd = $key . '=' . ($shouldQuote && is_string($value) ? self::prepareQuotedValue($value) : $value);

        if ($value === '') {
            $lineToAdd = $key . '=';
        }

        foreach (self::parseEnvEntries($envLines) as $entry) {
            $name = $entry['entry']->getName();

            if (str_starts_with($name, $prefix)) {
                $lastPrefixIndex = $entry['end'];
            }

            if ($resolvesReferences && str_contains($stringValue, '${' . $name . '}')) {
                $lastReferenceIndex = $entry['end'];
            }

            // The loader uses the last assignment, so later duplicates replace earlier matches.
            if ($name === $key) {
                $assignment = $entry;
            }
        }

        if ($assignment !== null) {
            $currentValue = $assignment['entry']->getValue()->getOrElse(null);

            // A value that references other variables is never equal to a literal value.
            if ($currentValue !== null && $currentValue->getVars() === [] && $currentValue->getChars() === $stringValue) {
                return $envLines;
            }

            if ($currentValue !== null && $currentValue->getChars() !== '' && ! $overwrite) {
                return $envLines;
            }

            $export = preg_match('/^\s*export\s/', $envLines[$assignment['start']]) === 1 ? 'export ' : '';
            $lineToAdd = $export . $lineToAdd;
            $span = $assignment['end'] - $assignment['start'] + 1;

            if ($lastReferenceIndex > $assignment['end']) {
                // Dotenv resolves ${VAR} top-to-bottom, so move rewritten assignments past later definitions they reference.
                array_splice($envLines, $lastReferenceIndex + 1, 0, [$lineToAdd]);
                array_splice($envLines, $assignment['start'], $span);

                return $envLines;
            }

            array_splice($envLines, $assignment['start'], $span, [$lineToAdd]);

            return $envLines;
        }

        if ($lastPrefixIndex === -1 || $lastPrefixIndex < $lastReferenceIndex) {
            if (count($envLines) && $envLines[count($envLines) - 1] !== '') {
                $envLines[] = '';
            }

            return array_merge($envLines, [$lineToAdd]);
        }

        return array_merge(
            array_slice($envLines, 0, $lastPrefixIndex + 1),
            [$lineToAdd],
            array_slice($envLines, $lastPrefixIndex + 1)
        );
    }

    /**
     * Parse the environment file lines into entries with the line span of each entry.
     *
     * Multiline values are grouped by the dotenv parser, so text inside a value is
     * never mistaken for an assignment. Entries the parser rejects are skipped.
     *
     * @param array<int, string> $envLines
     * @return list<array{start: int, end: int, entry: Entry}>
     */
    protected static function parseEnvEntries(array $envLines): array
    {
        $entries = [];
        $index = 0;

        foreach (Lines::process($envLines) as $rawEntry) {
            $rawLines = explode("\n", $rawEntry);

            // Only comments and blank lines are skipped, and an entry never starts with one.
            while ($envLines[$index] !== $rawLines[0]) {
                ++$index;
            }

            $end = $index + count($rawLines) - 1;
            $entry = EntryParser::parse($rawEntry)->success();

            if ($entry->isDefined()) {
                $entries[] = ['start' => $index, 'end' => $end, 'entry' => $entry->get()];
            }

            $index = $end + 1;
        }

        return $entries;
    }

    /**
     * Get the possible option for this environment variable.
     *
     * @return Option<mixed>
     */
    protected static function getOption(string $key): Option
    {
        return Option::fromValue(static::getRepository()->get($key))
            ->map(function ($value) {
                switch (strtolower($value)) {
                    case 'true':
                    case '(true)':
                        return true;
                    case 'false':
                    case '(false)':
                        return false;
                    case 'empty':
                    case '(empty)':
                        return '';
                    case 'null':
                    case '(null)':
                        return;
                }

                if (preg_match('/\A([\'"])(.*)\1\z/', $value, $matches)) {
                    return $matches[2];
                }

                return $value;
            });
    }

    /**
     * Wrap a string in quotes, choosing double or single quotes.
     */
    protected static function prepareQuotedValue(string $input): string
    {
        return str_contains($input, '"')
            ? "'" . self::addSlashesExceptFor($input, ['"']) . "'"
            : '"' . self::addSlashesExceptFor($input, ["'"]) . '"';
    }

    /**
     * Escape a string using addslashes, excluding the specified characters from being escaped.
     *
     * @param array<int, string> $except
     */
    protected static function addSlashesExceptFor(string $value, array $except = []): string
    {
        $escaped = addslashes($value);

        foreach ($except as $character) {
            $escaped = str_replace('\\' . $character, $character, $escaped);
        }

        return $escaped;
    }

    /**
     * Get the basic permission bits for an environment file.
     */
    protected static function fileMode(string $path): int
    {
        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new RuntimeException("Unable to read permissions for environment file [{$path}].");
        }

        return $mode & 0777;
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
