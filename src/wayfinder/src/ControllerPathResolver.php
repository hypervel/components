<?php

declare(strict_types=1);

namespace Hypervel\Wayfinder;

use Hypervel\Support\Composer;

use function basename;
use function dirname;
use function is_file;
use function is_link;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;

class ControllerPathResolver
{
    private readonly string $base;

    private ?string $realBase = null;

    /** @var null|array<string, string> */
    private ?array $packagePaths = null;

    /**
     * @param string $basePath the base path of the application whose controllers are resolved
     */
    public function __construct(string $basePath)
    {
        $this->base = rtrim($basePath, '/');
    }

    /**
     * Resolve a file path to an application-relative path when inside the app or a linked Composer package.
     */
    public function resolve(string $path): string
    {
        $base = $this->base;

        if (str_starts_with($path, $base . '/')) {
            return substr($path, strlen($base) + 1);
        }

        $realBase = $this->realBase ??= rtrim(realpath($base) ?: $base, '/');

        if ($realBase !== $base && str_starts_with($path, $realBase . '/')) {
            return substr($path, strlen($realBase) + 1);
        }

        $packagePaths = $this->packagePaths ??= $this->loadPackagePaths($base, $realBase);

        return $this->mappedPath($path, $packagePaths) ?? $path;
    }

    /**
     * Build a map of external Composer package directories to app-relative paths.
     *
     * @return array<string, string>
     */
    private function loadPackagePaths(string $base, string $realBase): array
    {
        $vendorPath = rtrim(Composer::vendorPath($base), '/');
        $installedFile = $vendorPath . '/composer/installed.php';

        if (! is_file($installedFile)) {
            return [];
        }

        /** @var array{root: array{name: string, install_path: string}, versions: array<string, array{install_path?: string}>} $installed */
        $installed = require $installedFile;
        $rootName = $installed['root']['name'];
        $packagePaths = [];

        $this->registerLink($vendorPath, $base, $realBase, $packagePaths);

        foreach ($installed['versions'] as $packageName => $package) {
            if ($packageName === $rootName || ! isset($package['install_path'])) {
                continue;
            }

            $this->registerLink(rtrim($package['install_path'], '/'), $base, $realBase, $packagePaths);
        }

        return $packagePaths;
    }

    /**
     * Map a symlink's external physical target to its app-relative visible location.
     *
     * @param array<string, string> $packagePaths
     */
    private function registerLink(string $link, string $base, string $realBase, array &$packagePaths): void
    {
        if (! is_link($link)) {
            return;
        }

        $target = realpath($link);
        $parent = realpath(dirname($link));

        if ($target === false || $parent === false) {
            return;
        }

        $target = rtrim($target, '/');

        if ($target === '' || $this->inBase($target, $base, $realBase) !== null) {
            return;
        }

        $location = rtrim($parent, '/') . '/' . basename($link);
        $relative = $this->inBase($location, $base, $realBase) ?? $this->mappedPath($location, $packagePaths);

        if ($relative !== null) {
            $packagePaths[$target] = $relative;
        }
    }

    /**
     * Strip the logical or physical application base prefix when the path lies inside the app.
     */
    private function inBase(string $path, string $base, string $realBase): ?string
    {
        if (str_starts_with($path, $base . '/')) {
            return substr($path, strlen($base) + 1);
        }

        if ($realBase !== $base && str_starts_with($path, $realBase . '/')) {
            return substr($path, strlen($realBase) + 1);
        }

        return null;
    }

    /**
     * Resolve a path against the closest matching mapped ancestor directory.
     *
     * @param array<string, string> $packagePaths
     */
    private function mappedPath(string $path, array $packagePaths): ?string
    {
        if ($packagePaths === []) {
            return null;
        }

        $directory = dirname($path);

        while (true) {
            if (isset($packagePaths[$directory])) {
                return $packagePaths[$directory] . '/' . substr($path, strlen($directory) + 1);
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return null;
            }

            $directory = $parent;
        }
    }
}
