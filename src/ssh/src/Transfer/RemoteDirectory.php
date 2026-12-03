<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;

class RemoteDirectory
{
    /** @var array<string, true> */
    protected array $directories = [];

    public function __construct(
        protected Sftp $sftp,
        protected string $root,
    ) {
        if ($root === '') {
            throw new SftpException('A remote directory path is required.');
        }
    }

    /**
     * Resolve a local entry below the selected remote root without following child links.
     */
    public function file(string $relativePath, bool $createDirectories = false): string
    {
        $directory = $this->root;

        if ($createDirectories && ! isset($this->directories[$directory])) {
            if (! $this->sftp->exists($directory)) {
                $this->sftp->makeDirectory($directory, recursive: true);
            }

            $this->directories[$directory] = true;
        }

        $parts = explode('/', $relativePath);
        $filename = array_pop($parts);

        foreach ($parts as $part) {
            $directory = rtrim($directory, '/') . '/' . $part;
            if (isset($this->directories[$directory])) {
                continue;
            }

            $attributes = $this->sftp->entryAttributes($directory);
            if ($attributes?->isLink()) {
                throw new SftpException("The remote transfer path [{$directory}] is a symbolic link.");
            }
            if ($attributes !== null && ! $attributes->isDirectory()) {
                throw new SftpException("The remote transfer path [{$directory}] is not a directory.");
            }
            if ($createDirectories && $attributes === null) {
                $this->sftp->makeDirectory($directory);
            }

            $this->directories[$directory] = true;
        }

        return rtrim($directory, '/') . '/' . $filename;
    }
}
