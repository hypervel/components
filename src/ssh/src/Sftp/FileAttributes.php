<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Sftp;

use function is_int;

class FileAttributes
{
    /**
     * @param array<int|string, mixed> $attributes
     */
    public function __construct(
        protected array $attributes,
    ) {
    }

    /**
     * Get the file size in bytes.
     */
    public function size(): ?int
    {
        return isset($this->attributes['size']) && is_int($this->attributes['size'])
            ? $this->attributes['size']
            : null;
    }

    /**
     * Get the last modified timestamp.
     */
    public function lastModified(): ?int
    {
        return isset($this->attributes['mtime']) && is_int($this->attributes['mtime'])
            ? $this->attributes['mtime']
            : null;
    }

    /**
     * Get the Unix mode.
     */
    public function mode(): ?int
    {
        return isset($this->attributes['mode']) && is_int($this->attributes['mode'])
            ? $this->attributes['mode']
            : null;
    }

    /**
     * Determine whether the entry is a symbolic link.
     */
    public function isLink(): bool
    {
        return (($this->mode() ?? 0) & 0170000) === 0120000;
    }

    /**
     * Determine whether the entry is a directory.
     */
    public function isDirectory(): bool
    {
        return (($this->mode() ?? 0) & 0170000) === 0040000;
    }

    /**
     * Determine whether the entry is a regular file.
     */
    public function isFile(): bool
    {
        return (($this->mode() ?? 0) & 0170000) === 0100000;
    }

    /**
     * Convert the attributes to an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(): array
    {
        return $this->attributes;
    }
}
