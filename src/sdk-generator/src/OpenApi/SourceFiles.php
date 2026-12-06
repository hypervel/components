<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use InvalidArgumentException;

use function array_pop;
use function explode;
use function implode;
use function is_dir;
use function is_file;
use function is_link;
use function realpath;
use function str_starts_with;

readonly class SourceFiles
{
    public string $root;

    /**
     * Confine source paths to the component containing the SDK definition.
     */
    public function __construct(string $root)
    {
        $resolved = realpath($root);

        if ($resolved === false || ! is_dir($resolved)) {
            throw new InvalidArgumentException("The SDK component directory [{$root}] does not exist.");
        }

        $this->root = $resolved;
    }

    /**
     * Resolve an existing regular file without following source symlinks.
     */
    public function file(string $path): string
    {
        $resolved = $this->path($path);

        if (! is_file($resolved)) {
            throw new InvalidArgumentException("The source file [{$path}] does not exist or is not a regular file.");
        }

        return $resolved;
    }

    /**
     * Resolve an existing source directory inside the SDK component.
     */
    public function directory(string $path): string
    {
        $resolved = $this->path($path);

        if (! is_dir($resolved)) {
            throw new InvalidArgumentException("The source directory [{$path}] does not exist.");
        }

        return $resolved;
    }

    /**
     * Normalize an authorized source path without requiring its target to exist.
     */
    public function path(string $path): string
    {
        if (! str_starts_with($path, '/')) {
            $path = $this->root . '/' . $path;
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;

            if (is_link('/' . implode('/', $parts))) {
                throw new InvalidArgumentException("Source paths must not contain symlinks: [{$path}].");
            }
        }

        $resolved = '/' . implode('/', $parts);

        if ($resolved !== $this->root && ! str_starts_with($resolved, $this->root . '/')) {
            throw new InvalidArgumentException("Source path [{$path}] is outside the SDK component [{$this->root}].");
        }

        return $resolved;
    }
}
