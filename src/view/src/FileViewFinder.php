<?php

declare(strict_types=1);

namespace Hypervel\View;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

use function array_first;
use function array_map;
use function array_merge;
use function array_search;
use function array_unshift;
use function count;
use function explode;
use function realpath;
use function str_replace;
use function strlen;
use function strpos;
use function trim;

class FileViewFinder implements ViewFinderInterface
{
    /**
     * The array of active view paths.
     *
     * @var array<int, string>
     */
    protected array $paths;

    /**
     * The array of views that have been located.
     *
     * @var array<string, string>
     */
    protected array $views = [];

    /**
     * The namespace to file path hints.
     *
     * @var array<string, array<int, string>>
     */
    protected array $hints = [];

    /**
     * Register a view extension with the finder.
     *
     * @var array<int, string>
     */
    protected array $extensions = ['blade.php', 'php', 'css', 'html'];

    /**
     * Create a new file view loader instance.
     *
     * @param array<int, string> $paths
     * @param null|array<int, string> $extensions
     */
    public function __construct(
        protected Filesystem $files,
        array $paths,
        ?array $extensions = null
    ) {
        $this->paths = array_map($this->resolvePath(...), $paths);

        if (isset($extensions)) {
            $this->extensions = $extensions;
        }
    }

    /**
     * Get the fully-qualified location of the view.
     */
    public function find(string $view): string
    {
        if (isset($this->views[$view])) {
            return $this->views[$view];
        }

        if ($this->hasHintInformation($view = trim($view))) {
            return $this->views[$view] = $this->findNamespacedView($view);
        }

        return $this->views[$view] = $this->findInPaths($view, $this->paths);
    }

    /**
     * Get the path to a template with a named path.
     */
    protected function findNamespacedView(string $name): string
    {
        [$namespace, $view] = $this->parseNamespaceSegments($name);

        return $this->findInPaths($view, $this->hints[$namespace]);
    }

    /**
     * Get the segments of a template with a named path.
     *
     * @return array{string, string}
     *
     * @throws InvalidArgumentException
     */
    protected function parseNamespaceSegments(string $name): array
    {
        $segments = explode(static::HINT_PATH_DELIMITER, $name);

        if (count($segments) !== 2) {
            throw new InvalidArgumentException("View [{$name}] has an invalid name.");
        }

        if (! isset($this->hints[$segments[0]])) {
            throw new InvalidArgumentException("No hint path defined for [{$segments[0]}].");
        }

        return $segments;
    }

    /**
     * Find the given view in the list of paths.
     *
     * @param array<int, string> $paths
     *
     * @throws InvalidArgumentException
     */
    protected function findInPaths(string $name, array $paths): string
    {
        $files = $this->getPossibleViewFiles($name);
        foreach ($paths as $path) {
            foreach ($files as $file) {
                $viewPath = $path . '/' . $file;

                if (strlen($viewPath) < (PHP_MAXPATHLEN - 1) && $this->files->exists($viewPath)) {
                    return $viewPath;
                }
            }
        }

        throw new InvalidArgumentException("View [{$name}] not found.");
    }

    /**
     * Get an array of possible view files.
     *
     * @return array<int, string>
     */
    protected function getPossibleViewFiles(string $name): array
    {
        $prefix = str_replace('.', '/', $name) . '.';

        return array_map(static fn (string $extension): string => $prefix . $extension, $this->extensions);
    }

    /**
     * Add a location to the finder.
     *
     * On the shared factory's finder, request-time use changes view paths while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function addLocation(string $location): void
    {
        $this->paths[] = $this->resolvePath($location);
    }

    /**
     * Prepend a location to the finder.
     *
     * On the shared factory's finder, request-time use changes view paths while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function prependLocation(string $location): void
    {
        array_unshift($this->paths, $this->resolvePath($location));
        $this->flush();
    }

    /**
     * Resolve the path.
     */
    protected function resolvePath(string $path): string
    {
        return realpath($path) ?: $path;
    }

    /**
     * Add a namespace hint to the finder.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function addNamespace(string $namespace, string|array $hints): void
    {
        $hints = array_map($this->resolvePath(...), (array) $hints);

        if (isset($this->hints[$namespace])) {
            $hints = array_merge($this->hints[$namespace], $hints);
        }

        $this->hints[$namespace] = $hints;
    }

    /**
     * Prepend a namespace hint to the finder.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function prependNamespace(string $namespace, string|array $hints): void
    {
        $hints = array_map($this->resolvePath(...), (array) $hints);

        if (isset($this->hints[$namespace])) {
            if ($hints === []) {
                return;
            }

            $hints = array_merge($hints, $this->hints[$namespace]);
            $this->flush();
        }

        $this->hints[$namespace] = $hints;
    }

    /**
     * Replace the namespace hints for the given namespace.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function replaceNamespace(string $namespace, string|array $hints): void
    {
        $hints = array_map($this->resolvePath(...), (array) $hints);

        if (isset($this->hints[$namespace]) && $this->hints[$namespace] !== $hints) {
            $this->flush();
        }

        $this->hints[$namespace] = $hints;
    }

    /**
     * Register an extension with the view finder.
     *
     * On the shared factory's finder, request-time use changes view extensions
     * while concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function addExtension(string $extension): void
    {
        if (array_first($this->extensions) === $extension) {
            return;
        }

        if (($index = array_search($extension, $this->extensions, true)) !== false) {
            unset($this->extensions[$index]);
        }

        array_unshift($this->extensions, $extension);
        $this->flush();
    }

    /**
     * Returns whether or not the view name has any hint information.
     */
    public function hasHintInformation(string $name): bool
    {
        return strpos($name, static::HINT_PATH_DELIMITER) > 0;
    }

    /**
     * Flush the cache of located views.
     */
    public function flush(): void
    {
        $this->views = [];
    }

    /**
     * Get the filesystem instance.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->files;
    }

    /**
     * Set the active view paths.
     *
     * On the shared factory's finder, request-time use changes view paths while
     * concurrent coroutines may still be resolving views.
     *
     * @param array<int, string> $paths
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setPaths(array $paths): static
    {
        if ($this->paths !== $paths) {
            $this->paths = $paths;
            $this->flush();
        }

        return $this;
    }

    /**
     * Get the active view paths.
     */
    public function getPaths(): array
    {
        return $this->paths;
    }

    /**
     * Get the views that have been located.
     *
     * @return array<string, string>
     */
    public function getViews(): array
    {
        return $this->views;
    }

    /**
     * Get the namespace to file path hints.
     */
    public function getHints(): array
    {
        return $this->hints;
    }

    /**
     * Get registered extensions.
     *
     * @return array<int, string>
     */
    public function getExtensions(): array
    {
        return $this->extensions;
    }
}
