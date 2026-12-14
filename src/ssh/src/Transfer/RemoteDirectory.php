<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\FileAttributes;
use Hypervel\Ssh\Sftp\Sftp;

use function array_keys;
use function dirname;
use function rtrim;

class RemoteDirectory
{
    public function __construct(
        protected Sftp $sftp,
        protected string $root,
    ) {
        if ($root === '') {
            throw new SftpException('A remote directory path is required.');
        }
    }

    /**
     * Check child directories without following links and create missing directories for a transfer.
     */
    public function prepare(LocalDirectory $source): void
    {
        $missing = $this->exists() ? $this->missingChildDirectories($source) : ['' => true] + $source->directories;
        $this->createDirectories(array_keys($missing));
    }

    /**
     * Create the missing directories in parent-first order.
     *
     * @param iterable<int|string> $relativePaths
     */
    public function createDirectories(iterable $relativePaths): void
    {
        foreach ($relativePaths as $relativePath) {
            $this->sftp->makeDirectory($this->path((string) $relativePath), recursive: $relativePath === '');
        }
    }

    /**
     * Find the source directories missing below an existing root.
     *
     * @return array<int|string, true>
     */
    public function missingChildDirectories(LocalDirectory $source): array
    {
        $missing = [];
        foreach ($source->directories as $relativePath => $_) {
            $path = $this->path((string) $relativePath);
            $attributes = isset($missing[dirname((string) $relativePath)]) ? null : $this->sftp->entryAttributes($path);

            if ($attributes === null) {
                $missing[$relativePath] = true;
            } else {
                $this->ensureChildDirectory($path, $attributes);
            }
        }

        return $missing;
    }

    /**
     * Determine whether the selected root exists and resolves to a directory.
     */
    public function exists(): bool
    {
        if ($this->root === '/') {
            return true;
        }
        $root = $this->sftp->entryAttributes($this->root);
        if ($root === null) {
            return false;
        }
        if (! ($root->isLink() ? $this->sftp->attributes($this->root) : $root)->isDirectory()) {
            throw new SftpException("The remote transfer path [{$this->root}] is not a directory.");
        }

        return true;
    }

    /**
     * Verify that a child directory can be used without following a symbolic link.
     */
    public function ensureChildDirectory(string $path, FileAttributes $attributes): void
    {
        if ($attributes->isLink()) {
            throw new SftpException("The remote transfer path [{$path}] is a symbolic link.");
        }
        if (! $attributes->isDirectory()) {
            throw new SftpException("The remote transfer path [{$path}] is not a directory.");
        }
    }

    /**
     * Join a path below the selected root.
     */
    public function path(string $relativePath): string
    {
        return $relativePath === '' ? $this->root : rtrim($this->root, '/') . '/' . $relativePath;
    }
}
