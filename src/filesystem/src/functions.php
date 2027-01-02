<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use RuntimeException;

use function addcslashes;
use function basename;
use function dirname;
use function glob;
use function implode;
use function ltrim;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Join the given paths together.
 *
 * @param null|string $basePath
 * @param string ...$paths
 */
function join_paths($basePath, ...$paths): string
{
    foreach ($paths as $index => $path) {
        if (empty($path) && $path !== '0') {
            unset($paths[$index]);
        } else {
            $paths[$index] = DIRECTORY_SEPARATOR . ltrim((string) $path, DIRECTORY_SEPARATOR);
        }
    }

    return $basePath . implode('', $paths);
}

/**
 * Resolve symlinks in the existing part of a path, preserving any missing suffix.
 *
 * @internal
 */
function realpath_allow_missing(string $path): string
{
    $suffix = '';
    while (($root = realpath($path)) === false) {
        $parent = dirname($path);
        if ($path === $parent) {
            throw new RuntimeException("Cannot resolve [{$path}{$suffix}].");
        }
        $suffix = '/' . basename($path) . $suffix;
        $path = $parent;
    }

    return $suffix === '' ? $root : rtrim($root, '/') . $suffix;
}

/**
 * @internal
 * @return list<string>
 */
function glob_paths(string $pattern, int $flags = 0): array
{
    $paths = @glob($pattern, $flags);
    if ($paths === false) {
        throw new RuntimeException("Unable to read paths matching [{$pattern}].");
    }

    return $paths;
}

/**
 * Quote a literal path or filename for use in a glob pattern.
 */
function glob_quote(string $path): string
{
    return addcslashes($path, '\*?[{');
}

/**
 * Quote the first matching directory prefix, leaving the caller's pattern intact.
 */
function glob_quote_prefix(string $pattern, string ...$directories): string
{
    foreach ($directories as $directory) {
        $directory = rtrim($directory, '/');

        if ($pattern === $directory || str_starts_with($pattern, $directory . '/')) {
            return glob_quote($directory) . substr($pattern, strlen($directory));
        }
    }

    return $pattern;
}
