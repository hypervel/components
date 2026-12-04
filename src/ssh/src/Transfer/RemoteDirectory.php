<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;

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
        if ($this->root !== '/') {
            $root = $this->sftp->entryAttributes($this->root);
            if ($root === null) {
                $this->sftp->makeDirectory($this->root, recursive: true);
            } elseif (! ($root->isLink() ? $this->sftp->attributes($this->root) : $root)->isDirectory()) {
                throw new SftpException("The remote transfer path [{$this->root}] is not a directory.");
            }
        }

        foreach ($source->directories as $relativePath => $_) {
            $path = $this->path((string) $relativePath);
            $attributes = $this->sftp->entryAttributes($path);

            if ($attributes?->isLink()) {
                throw new SftpException("The remote transfer path [{$path}] is a symbolic link.");
            }
            if ($attributes !== null && ! $attributes->isDirectory()) {
                throw new SftpException("The remote transfer path [{$path}] is not a directory.");
            }
            if ($attributes === null) {
                $this->sftp->makeDirectory($path);
            }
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
