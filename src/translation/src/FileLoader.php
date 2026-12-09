<?php

declare(strict_types=1);

namespace Hypervel\Translation;

use Hypervel\Contracts\Translation\Loader;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use InvalidArgumentException;
use RuntimeException;

use function array_merge;
use function array_replace;
use function array_replace_recursive;
use function is_array;
use function is_null;
use function is_string;
use function json_decode;

class FileLoader implements Loader
{
    /**
     * The default paths for the loader.
     *
     * @var array<int, string>
     */
    protected array $paths = [];

    /**
     * All of the registered paths to JSON translation files.
     *
     * @var list<string>
     */
    protected array $jsonPaths = [];

    /**
     * All of the namespace hints.
     *
     * @var array<string, string>
     */
    protected array $hints = [];

    /**
     * Create a new file loader instance.
     *
     * @param array<int, string>|string $path
     */
    public function __construct(
        protected Filesystem $files,
        array|string $path
    ) {
        $this->paths = is_string($path) ? [$path] : $path;
    }

    /**
     * Load the messages for the given locale.
     */
    public function load(string $locale, string $group, ?string $namespace = null): array
    {
        // Mirrors Translator::ensureValidLocale(); keep both predicates identical.
        if (Str::contains($locale, ['/', '\\', '..', "\0"]) || $locale === '.') {
            throw new InvalidArgumentException('Invalid characters present in locale.');
        }

        // An empty locale has no locale directory, and groups come from translation keys,
        // so either one being unusable means there are no lines. Groups may name
        // subdirectories but must stay inside the locale directory.
        if ($locale === '' || ($group !== '*' && ($group === '' || Str::contains($group, ['..', '\\', "\0"])))) {
            return [];
        }

        if ($group === '*' && $namespace === '*') {
            return $this->loadJsonPaths($locale);
        }

        if (is_null($namespace) || $namespace === '*') {
            return $this->loadPaths($this->paths, $locale, $group);
        }

        return $this->loadNamespaced($locale, $group, $namespace);
    }

    /**
     * Load a namespaced translation group.
     *
     * @return array<array-key, mixed>
     */
    protected function loadNamespaced(string $locale, string $group, string $namespace): array
    {
        if (isset($this->hints[$namespace])) {
            $lines = $this->loadPaths([$this->hints[$namespace]], $locale, $group);

            return $this->loadNamespaceOverrides($lines, $locale, $group, $namespace);
        }

        return [];
    }

    /**
     * Load a local namespaced translation group for overrides.
     *
     * @param array<array-key, mixed> $lines
     * @return array<array-key, mixed>
     */
    protected function loadNamespaceOverrides(array $lines, string $locale, string $group, string $namespace): array
    {
        foreach ($this->paths as $path) {
            $file = "{$path}/vendor/{$namespace}/{$locale}/{$group}.php";

            if ($this->files->exists($file)) {
                $lines = array_replace_recursive($lines, $this->files->getRequire($file));
            }
        }

        return $lines;
    }

    /**
     * Load a locale from a given path.
     *
     * @param array<int, string> $paths
     * @return array<array-key, mixed>
     */
    protected function loadPaths(array $paths, string $locale, string $group): array
    {
        $output = [];

        foreach ($paths as $path) {
            if ($this->files->exists($full = "{$path}/{$locale}/{$group}.php")) {
                $output = array_replace_recursive($output, $this->files->getRequire($full));
            }
        }

        return $output;
    }

    /**
     * Load a locale from the given JSON file path.
     *
     * @return array<array-key, mixed>
     * @throws RuntimeException
     */
    protected function loadJsonPaths(string $locale): array
    {
        $output = [];

        foreach (array_merge($this->jsonPaths, $this->paths) as $path) {
            if ($this->files->exists($full = "{$path}/{$locale}.json")) {
                $decoded = json_decode($this->files->get($full), true);

                if (! is_array($decoded)) {
                    throw new RuntimeException("Translation file [{$full}] contains an invalid JSON structure.");
                }

                foreach ($decoded as $key => $value) {
                    if ($value !== null && ! is_string($value) && ! is_array($value)) {
                        throw new RuntimeException(
                            "Translation file [{$full}] contains an invalid value for key [{$key}]. Translation values must be strings or arrays."
                        );
                    }
                }

                $output = array_replace($output, $decoded);
            }
        }

        return $output;
    }

    /**
     * Add a new namespace to the loader.
     *
     * On the shared loader, the namespace affects every subsequent translation
     * lookup in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function addNamespace(string $namespace, string $hint): void
    {
        $this->hints[$namespace] = $hint;
    }

    /**
     * Get an array of all the registered namespaces.
     */
    public function namespaces(): array
    {
        return $this->hints;
    }

    /**
     * Add a new path to the loader.
     *
     * On the shared loader, the path affects every subsequent translation lookup
     * in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function addPath(string $path): void
    {
        $this->paths[] = $path;
    }

    /**
     * Add a new JSON path to the loader.
     *
     * On the shared loader, the path affects every subsequent translation lookup
     * in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function addJsonPath(string $path): void
    {
        $this->jsonPaths[] = $path;
    }

    /**
     * Get an array of all the registered paths to translation files.
     *
     * @return array<int, string>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * Get an array of all the registered paths to JSON translation files.
     *
     * @return list<string>
     */
    public function jsonPaths(): array
    {
        return $this->jsonPaths;
    }
}
