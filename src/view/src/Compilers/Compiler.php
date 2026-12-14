<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Str;
use InvalidArgumentException;

use function dirname;
use function hash;
use function rtrim;

abstract class Compiler implements CompilerInterface
{
    /**
     * Create a new compiler instance.
     */
    public function __construct(
        protected Filesystem $files,
        protected string $cachePath,
        protected string $basePath = '',
        protected bool $shouldCache = true,
        protected string $compiledExtension = 'php',
        protected bool $shouldCheckTimestamps = true,
    ) {
        if ($cachePath === '') {
            throw new InvalidArgumentException('Please provide a valid cache path.');
        }
    }

    /**
     * Get the path to the compiled version of a view.
     */
    public function getCompiledPath(string $path): string
    {
        // A null byte cannot occur in a real path, so relative in-app identities
        // cannot collide with external views, including relative file paths.
        $identity = $this->basePath === ''
            ? $path
            : Str::replaceStart(rtrim($this->basePath, '/') . DIRECTORY_SEPARATOR, "\0", $path);

        return $this->cachePath . '/' . hash('xxh128', 'v3' . $identity) . '.' . $this->compiledExtension;
    }

    /**
     * Determine if the view at the given path is expired.
     */
    public function isExpired(string $path): bool
    {
        if (! $this->shouldCache) {
            return true;
        }

        $compiled = $this->getCompiledPath($path);

        // If the compiled file doesn't exist we will indicate that the view is expired
        // so that it can be re-compiled. Else, we will verify the last modification
        // of the views is less than the modification times of the compiled views.
        if (! $this->files->exists($compiled)) {
            return true;
        }

        if (! $this->shouldCheckTimestamps) {
            return false;
        }

        $sourceModified = $this->files->lastModified($path);

        if ($sourceModified === false) {
            return true;
        }

        $compiledModified = $this->files->lastModified($compiled);

        return $compiledModified === false || $sourceModified >= $compiledModified;
    }

    /**
     * Create the compiled file directory if necessary.
     */
    protected function ensureCompiledDirectoryExists(string $path): void
    {
        if (! $this->files->exists(dirname($path))) {
            $this->files->makeDirectory(dirname($path), 0777, true, true);
        }
    }
}
